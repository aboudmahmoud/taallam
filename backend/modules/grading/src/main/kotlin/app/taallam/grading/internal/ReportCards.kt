package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.documents.BuiltInPage
import app.taallam.documents.DocumentKind
import app.taallam.documents.DocumentTemplatesApi
import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.documents.TrustedHtml
import app.taallam.files.FileAccessResolver
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.grading.GradeAmended
import app.taallam.kernel.DomainException
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.apache.pdfbox.io.IOUtils
import org.apache.pdfbox.io.RandomAccessReadBuffer
import org.apache.pdfbox.multipdf.PDFMergerUtility
import org.slf4j.LoggerFactory
import org.springframework.context.event.EventListener
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.math.RoundingMode
import java.io.ByteArrayOutputStream
import java.time.Instant
import java.time.format.DateTimeFormatter
import java.util.UUID

data class ReportCardRequest(
    val gradingPeriodId: UUID,
    val classIds: List<UUID> = emptyList(),
    val studentIds: List<UUID> = emptyList(),
    val locale: String = "ar",
    val releaseAt: Instant? = null,
)

data class ReportCardDto(val id: UUID, val studentId: UUID, val gradingPeriodId: UUID, val revision: Int, val fileId: UUID, val releasedAt: Instant, val reason: String?)

/**
 * Report cards and transcripts (R17.2). A report card is a PDF of one student's results for a grading period, stored
 * as a numbered revision; amending a published mark (R18.3) issues the next revision of every report card that covers
 * it, so the history of what was sent home is kept. Learners see a revision from its release time.
 */
@Service
class ReportCardService(
    private val cards: ReportCardRepository,
    private val results: ResultService,
    private val access: GradingAccess,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val tenancy: TenancyApi,
    private val documents: DocumentsApi,
    private val templates: DocumentTemplatesApi,
    private val files: FilesApi,
    private val jobs: JobService,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    fun generate(r: ReportCardRequest): JobView {
        val students = tx.newTransaction {
            val period = academic.gradingPeriod(r.gradingPeriodId) ?: throw NotFoundException("GradingPeriod", r.gradingPeriodId)
            if (r.locale !in setOf("ar", "en")) throw DomainException("invalid-locale", "Report cards are in Arabic or English")
            if (r.classIds.isEmpty() && r.studentIds.isEmpty()) throw DomainException("students-required", "Choose classes or students")
            val infos = academic.classes(r.classIds)
            r.classIds.forEach { id ->
                val c = infos[id] ?: throw NotFoundException("Class", id)
                if (!officeSeesBranch(c.branchId)) throw NotFoundException("Class", id)
            }
            val fromClasses = people.rosters(r.classIds, minOf(period.endsOn, access.today())).values.flatten()
            val branches = people.studentBranches(r.studentIds)
            r.studentIds.forEach { if (branches[it]?.let(::officeSeesBranch) != true) throw NotFoundException("Student", it) }
            audit.record("grading.report-cards.generate", "GradingPeriod", period.id, null, mapOf("classes" to r.classIds, "students" to r.studentIds.size))
            (fromClasses + r.studentIds).distinct()
        }
        if (students.isEmpty()) throw DomainException("students-required", "The chosen classes have no students")
        return jobs.start("grading.report-cards") { progress ->
            var done = 0
            students.forEach { st ->
                tx.newTransaction { issue(st, r.gradingPeriodId, r.locale, r.releaseAt ?: Instant.now(), null) }
                done++
                progress.update(done * 100 / students.size)
            }
            JobOutcome(result = mapOf("issued" to done))
        }
    }

    @Transactional(readOnly = true)
    fun list(studentId: UUID?): List<ReportCardDto> {
        val learners = access.learnerStudents()
        val target = studentId ?: learners?.singleOrNull() ?: throw DomainException("student-required", "Choose a student")
        if (learners != null) {
            if (target !in learners) throw NotFoundException("Student", target)
        } else if (people.studentBranches(listOf(target))[target]?.let(::officeSeesBranch) != true && !teachesStudent(target)) {
            throw NotFoundException("Student", target)
        }
        val now = access.now()
        return cards.findAllByStudentIdAndDeletedAtIsNullOrderByGradingPeriodIdAscRevisionAsc(target)
            .filter { learners == null || !it.releaseAt.isAfter(now) }
            .map { ReportCardDto(it.id, it.studentId, it.gradingPeriodId, it.revision, it.fileId, it.releaseAt, it.reason) }
    }

    /**
     * The latest report card of every student of a class for a period, merged into one PDF in name order, so the office
     * prints a whole class in one job (Step 7.10). Students without a card yet are listed in the response header.
     */
    @Transactional // writes the audit record
    fun classPrint(periodId: UUID, classId: UUID): ClassPrint {
        val period = academic.gradingPeriod(periodId) ?: throw NotFoundException("GradingPeriod", periodId)
        val info = academic.classes(listOf(classId))[classId] ?: throw NotFoundException("Class", classId)
        val teaches = classId in access.teacherGroups().map { it.first }
        if (access.learnerStudents() != null || (!officeSeesBranch(info.branchId) && !teaches)) throw NotFoundException("Class", classId)
        val roster = people.rosters(listOf(classId), minOf(period.endsOn, access.today()))[classId].orEmpty()
        val names = people.studentSummaries(roster).associateBy { it.id }
        val ordered = roster.sortedBy { names[it]?.fullName?.ar.orEmpty() }
        val latest = ordered.associateWith { st -> cards.findAllByStudentIdAndGradingPeriodIdAndDeletedAtIsNullOrderByRevision(st, periodId).lastOrNull() }
        val printable = ordered.mapNotNull { latest[it]?.fileId }
        if (printable.isEmpty()) throw DomainException("no-report-cards", "No report cards have been issued for this class and period")
        val out = ByteArrayOutputStream()
        PDFMergerUtility().apply {
            printable.forEach { id -> addSource(RandomAccessReadBuffer(files.open(id).use { it.readAllBytes() })) }
            destinationStream = out
            mergeDocuments(IOUtils.createMemoryOnlyStreamCache())
        }
        audit.record("grading.report-cards.print", "ClassSection", classId, null, mapOf("gradingPeriodId" to periodId, "cards" to printable.size))
        return ClassPrint(out.toByteArray(), printable.size, ordered.filter { latest[it] == null })
    }

    data class ClassPrint(val pdf: ByteArray, val cards: Int, val missing: List<UUID>)

    /** All published period results of a student as a PDF, newest year first. */
    @Transactional(readOnly = true)
    fun transcript(studentId: UUID): ByteArray {
        list(studentId) // same visibility rules
        val rows = results.results(studentId, null, null, null, null, null, null).filter { it.periodKind == PeriodKind.YEAR || it.periodKind == PeriodKind.TERM }
        if (rows.isEmpty()) throw DomainException("no-results", "There are no published results yet")
        val student = people.studentSummaries(listOf(studentId)).firstOrNull() ?: throw NotFoundException("Student", studentId)
        val periods = rows.mapNotNull { it.periodRef }.toSet().associateWith { academic.gradingPeriod(it) }
        val subjects = academic.subjects(rows.map { it.subjectId }.toSet())
        val body = StringBuilder()
        body.append(header("السجل الأكاديمي", student.fullName.ar, student.studentCode))
        val byPeriod = rows.groupBy { it.periodRef }.entries.sortedByDescending { periods[it.key]?.startsOn }.map { (ref, list) -> periods[ref] to list }
        byPeriod.forEach { (p, list) ->
            body.append("<h3>").append(Html.esc(p?.name?.ar ?: "")).append("</h3>")
            body.append(table(list.map { subjects[it.subjectId]?.name?.ar.orEmpty() to it }))
        }
        val fields = mapOf(
            "studentName" to student.fullName.ar, "studentCode" to student.studentCode, "content" to TrustedHtml(body.toString()),
            "periods" to byPeriod.map { (p, list) -> mapOf("period" to p?.name?.ar, "results" to list.map { subjects[it.subjectId]?.name?.ar.orEmpty() to it }.sortedBy { it.first }.map { (name, r) -> cells(name, r, true) }) },
        )
        return documents.renderPdf(templates.page(DocumentKind.TRANSCRIPT, "السجل الأكاديمي - ${student.fullName.ar}", "ar", BuiltInPage(body.toString(), CSS), listOf(fields)))
    }

    /** Issues the next revision of every report card of [e]'s student whose period covers the amended assessment. */
    fun reissueAfterAmendment(e: GradeAmended) {
        val periodId = jdbc.queryForList("select grading_period_id from grading.assessment where id = ?", UUID::class.java, e.assessmentId).firstOrNull() ?: return
        val inner = academic.gradingPeriod(periodId) ?: return
        val latest = cards.findAllByStudentIdAndDeletedAtIsNullOrderByGradingPeriodIdAscRevisionAsc(e.studentId).groupBy { it.gradingPeriodId }.mapValues { it.value.last() }
        latest.values.forEach { card ->
            val outer = academic.gradingPeriod(card.gradingPeriodId) ?: return@forEach
            if (inner.startsOn.isBefore(outer.startsOn) || inner.endsOn.isAfter(outer.endsOn)) return@forEach
            val release = if (card.releaseAt.isAfter(Instant.now())) card.releaseAt else Instant.now()
            issue(e.studentId, card.gradingPeriodId, card.locale, release, if (e.appealId != null) "appeal" else "amendment")
        }
    }

    fun canRead(fileId: UUID): Boolean? {
        val card = cards.findByFileIdAndDeletedAtIsNull(fileId) ?: return null
        val learners = access.learnerStudents()
        if (learners != null) return card.studentId in learners && !card.releaseAt.isAfter(access.now())
        return people.studentBranches(listOf(card.studentId))[card.studentId]?.let(::officeSeesBranch) == true || teachesStudent(card.studentId)
    }

    private fun issue(studentId: UUID, periodId: UUID, locale: String, releaseAt: Instant, reason: String?): ReportCard {
        val period = academic.gradingPeriod(periodId) ?: throw NotFoundException("GradingPeriod", periodId)
        val student = people.studentSummaries(listOf(studentId)).firstOrNull() ?: throw NotFoundException("Student", studentId)
        val rows = results.results(studentId, null, null, null, periodId, null, null)
        val subjects = academic.subjects(rows.map { it.subjectId }.toSet())
        val ar = locale == "ar"
        val previous = cards.findAllByStudentIdAndGradingPeriodIdAndDeletedAtIsNullOrderByRevision(studentId, periodId)
        val revision = (previous.lastOrNull()?.revision ?: 0) + 1
        val tenantName = TaallamContext.tenantIdOrNull()?.let { tenancy.tenantInfo(it)?.name }
        val body = StringBuilder()
        body.append("<div class=\"school\">").append(Html.esc(if (ar) tenantName?.ar else tenantName?.en ?: tenantName?.ar)).append("</div>")
        body.append(header(if (ar) "الشهادة — ${period.name.ar}" else "Report card — ${period.name.en ?: period.name.ar}", if (ar) student.fullName.ar else student.fullName.en ?: student.fullName.ar, student.studentCode))
        val named = rows.map { (if (ar) subjects[it.subjectId]?.name?.ar else subjects[it.subjectId]?.name?.en ?: subjects[it.subjectId]?.name?.ar).orEmpty() to it }
        if (rows.isEmpty()) body.append("<p>").append(if (ar) "لا توجد نتائج منشورة لهذه الفترة." else "No published results for this period.").append("</p>")
        else body.append(table(named, ar))
        if (revision > 1) {
            body.append("<p class=\"rev\">").append(if (ar) "إصدار رقم $revision — يحل محل الإصدارات السابقة" else "Revision $revision — replaces earlier revisions").append("</p>")
        }
        body.append("<p class=\"date\">").append(DateTimeFormatter.ISO_LOCAL_DATE.format(access.today())).append("</p>")
        val fields = mapOf(
            "studentName" to if (ar) student.fullName.ar else student.fullName.en ?: student.fullName.ar, "studentCode" to student.studentCode, "period" to if (ar) period.name.ar else period.name.en ?: period.name.ar,
            "revision" to revision, "revised" to (revision > 1), "results" to named.sortedBy { it.first }.map { (name, r) -> cells(name, r, ar) }, "content" to TrustedHtml(body.toString()),
        )
        val pdf = documents.renderPdf(templates.page(DocumentKind.REPORT_CARD, "${student.fullName.ar} - ${period.name.ar}", locale, BuiltInPage(body.toString(), CSS), listOf(fields)))
        val stored = files.store("report-card-${student.studentCode}-${revision}.pdf", "application/pdf", FilePurpose.GENERATED, pdf)
        val card = cards.save(ReportCard(studentId, periodId, revision, stored.id, locale, releaseAt, reason))
        audit.record("grading.report-card.issue", "ReportCard", card.id, null, mapOf("studentId" to studentId, "gradingPeriodId" to periodId, "revision" to revision, "reason" to reason))
        return card
    }

    private fun header(title: String, name: String, code: String) =
        "<h1>${Html.esc(title)}</h1><p class=\"who\"><b>${Html.esc(name)}</b> <span dir=\"ltr\">${Html.esc(code)}</span></p>"

    private fun table(rows: List<Pair<String, ComputedResultDto>>, ar: Boolean = true): String {
        val sb = StringBuilder("<table><thead><tr>")
        val heads = if (ar) listOf("المادة", "النسبة", "التقدير", "الترتيب", "متوسط الفصل", "النتيجة") else listOf("Subject", "Percent", "Grade", "Rank", "Class average", "Result")
        heads.forEach { sb.append("<th>").append(it).append("</th>") }
        sb.append("</tr></thead><tbody>")
        rows.sortedBy { it.first }.forEach { (name, r) ->
            val c = cells(name, r, ar).mapValues { Html.esc(it.value) }
            sb.append("<tr><td>${c["subject"]}</td><td dir=\"ltr\">${c["percent"]}</td><td>${c["grade"]}</td><td dir=\"ltr\">${c["rank"]}</td><td dir=\"ltr\">${c["classAverage"]}</td><td>${c["verdict"]}</td></tr>")
        }
        return sb.append("</tbody></table>").toString()
    }

    /** One subject's line as text: the same values in the built-in table and in an institution's template. */
    private fun cells(subject: String, r: ComputedResultDto, ar: Boolean): Map<String, String> = mapOf(
        "subject" to subject, "percent" to (r.percent?.setScale(2, RoundingMode.HALF_UP)?.toPlainString() ?: "—"), "grade" to (r.letter ?: "—"),
        "rank" to (r.classRank?.let { "$it / ${r.classSize}" } ?: "—"), "classAverage" to (r.classAverage?.setScale(2, RoundingMode.HALF_UP)?.toPlainString() ?: "—"),
        "verdict" to when {
            r.status == ResultStatus.INCOMPLETE -> if (ar) "غير مكتمل" else "Incomplete"
            r.passed == true -> if (ar) "ناجح" else "Pass"
            r.passed == false -> if (ar) "راسب" else "Fail"
            else -> "—"
        },
    )

    private fun officeSeesBranch(branchId: UUID): Boolean = access.officeSees(branchId, NO_SUBJECT) || access.scope().let {
        it is app.taallam.platform.context.AccessScope.Department && branchId in it.branchIds
    }

    private fun teachesStudent(studentId: UUID): Boolean {
        val groups = access.teacherGroups().map { it.first }.toSet()
        if (groups.isEmpty()) return false
        val cls = people.currentClasses(listOf(studentId))[studentId]
        return cls != null && cls in groups
    }

    companion object {
        private val NO_SUBJECT = UUID(0, 0)
        private const val CSS = """
            body { font-size: 12pt; }
            .school { font-size: 13pt; font-weight: 600; margin-bottom: 4mm; }
            h1 { font-size: 18pt; margin: 0 0 3mm; }
            h3 { font-size: 13pt; margin: 6mm 0 2mm; }
            .who { margin: 0 0 6mm; }
            table { width: 100%; border-collapse: collapse; }
            th, td { border: 0.3mm solid #555; padding: 2mm 3mm; text-align: start; }
            th { background: #eee; }
            tr { break-inside: avoid; }
            .rev { margin-top: 6mm; font-weight: 600; }
            .date { margin-top: 8mm; color: #555; }
        """
    }
}

/** Reissues report cards when a published mark is amended (R18.3). */
@Component
class ReportCardReissuer(
    private val service: ReportCardService,
    private val documents: DocumentsApi,
    private val consumed: ConsumedEvents,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @EventListener(condition = "#message.eventType == 'grading.grade-amended'")
    fun on(message: OutboxMessage) {
        if (!documents.available) {
            log.warn("No PDF renderer: report cards are not reissued for event {}", message.eventId)
            return
        }
        val e = json.readValue(message.payload, GradeAmended::class.java)
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("grading.report-card-reissue", message.eventId)) return@asSystem
            service.reissueAfterAmendment(e)
        }
    }
}

/** Learners download their released report cards; staff in scope download any. */
@Component
class ReportCardFileAccess(private val service: ReportCardService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = service.canRead(fileId)
}

