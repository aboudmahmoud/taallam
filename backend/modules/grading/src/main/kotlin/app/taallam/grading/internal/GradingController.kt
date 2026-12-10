package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.grading.GradesPublished
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.RequiresPermission
import org.springframework.context.event.EventListener
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.json.JsonMapper
import java.math.RoundingMode
import java.time.LocalDate
import java.util.UUID

@RestController
@RequestMapping("/api/v1")
class GradingController(
    private val marks: MarkService,
    private val results: ResultService,
    private val cards: ReportCardService,
    private val appeals: AppealService,
    private val papers: ResultPapers,
) {
    // ─────────────── M15 grade entry ───────────────

    @GetMapping("/assessments")
    @RequiresPermission("grading:assessment:view")
    fun assessments(
        @RequestParam(required = false) teachingAssignmentId: UUID?,
        @RequestParam(required = false) gradingPeriodId: UUID?,
        @RequestParam(required = false) status: BatchStatus?,
    ) = marks.list(teachingAssignmentId, gradingPeriodId, status)

    @PostMapping("/assessments")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("grading:assessment:create")
    fun createAssessment(@RequestBody b: AssessmentDto) = marks.create(b)

    @GetMapping("/assessments/{id}/marks")
    @RequiresPermission("grading:mark:view")
    fun sheet(@PathVariable id: UUID): ResponseEntity<MarkSheetDto> = marks.sheet(id).let { ResponseEntity.ok().eTag(it.etag).body(it) }

    @PutMapping("/assessments/{id}/marks")
    @RequiresPermission("grading:mark:enter")
    fun saveMarks(@PathVariable id: UUID, @RequestBody b: List<MarkWriteDto>, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ResponseEntity<MarkSheetDto> =
        marks.save(id, b, ifMatch).let { ResponseEntity.ok().eTag(it.etag).body(it) }

    @PostMapping("/assessments/{id}/workflow")
    @RequiresPermission("grading:mark:workflow")
    fun workflow(@PathVariable id: UUID, @RequestBody b: BatchTransitionDto) = marks.transition(id, b)

    @GetMapping("/assessments/{id}/workflow")
    @RequiresPermission("grading:mark:view")
    fun workflowHistory(@PathVariable id: UUID) = marks.events(id)

    @PostMapping("/marks/{id}/amendments")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("grading:mark:amend")
    fun amend(@PathVariable id: UUID, @RequestBody b: AmendRequestDto) = marks.amend(id, b)

    @GetMapping("/marks/{id}/history")
    @RequiresPermission("grading:mark:view")
    fun history(@PathVariable id: UUID) = marks.history(id)

    @GetMapping("/mark-amendments")
    @RequiresPermission("grading:mark:workflow")
    fun pendingAmendments() = marks.pendingAmendments()

    @PostMapping("/mark-amendments/{id}/decision")
    @RequiresPermission("grading:mark:workflow")
    fun decideAmendment(@PathVariable id: UUID, @RequestBody b: AmendmentDecisionDto) = marks.decideAmendment(id, b)

    // ─────────────── M16 schemes and results ───────────────

    @GetMapping("/grading-schemes")
    @RequiresPermission("grading:scheme:view")
    fun schemes(@RequestParam academicYearId: UUID, @RequestParam(required = false) gradeNodeId: UUID?, @RequestParam(required = false) subjectId: UUID?) =
        results.listSchemes(academicYearId, gradeNodeId, subjectId)

    @PostMapping("/grading-schemes")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("grading:scheme:create")
    fun createScheme(@RequestBody b: SchemeDto) = results.createScheme(b)

    @PutMapping("/grading-schemes/{id}")
    @RequiresPermission("grading:scheme:update")
    fun updateScheme(@PathVariable id: UUID, @RequestBody b: SchemeDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?) =
        results.updateScheme(id, b, ifMatch)

    @PostMapping("/grading-schemes/{id}/preview")
    @RequiresPermission("grading:scheme:view")
    fun preview(@PathVariable id: UUID, @RequestBody b: PeriodFilterDto) = results.preview(id, b)

    @GetMapping("/results")
    @RequiresPermission("grading:result:view")
    fun results(
        @RequestParam(required = false) studentId: UUID?,
        @RequestParam(required = false) classId: UUID?,
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) periodKind: PeriodKind?,
        @RequestParam(required = false) periodRef: UUID?,
        @RequestParam(required = false) from: LocalDate?,
        @RequestParam(required = false) to: LocalDate?,
    ) = results.results(studentId, classId, subjectId, periodKind, periodRef, from, to)

    @GetMapping("/results/exams/{assessmentId}/students/{studentId}/paper")
    @RequiresPermission("grading:result:view")
    fun paper(@PathVariable assessmentId: UUID, @RequestParam(required = false) lang: String?, @PathVariable studentId: UUID): ResponseEntity<ByteArray> =
        pdf(papers.examResult(assessmentId, studentId, lang ?: "ar"), "result-$assessmentId.pdf")

    // ─────────────── M17 report cards ───────────────

    @PostMapping("/report-cards")
    @RequiresPermission("grading:report-card:generate")
    fun generateCards(@RequestBody b: ReportCardRequest) = ResponseEntity.accepted().body(cards.generate(b))

    @GetMapping("/report-cards")
    @RequiresPermission("grading:report-card:view")
    fun reportCards(@RequestParam(required = false) studentId: UUID?) = cards.list(studentId)

    @GetMapping("/report-cards/print")
    @RequiresPermission("grading:report-card:view")
    fun printClass(@RequestParam gradingPeriodId: UUID, @RequestParam classId: UUID): ResponseEntity<ByteArray> {
        val print = cards.classPrint(gradingPeriodId, classId)
        return ResponseEntity.ok()
            .header(HttpHeaders.CONTENT_DISPOSITION, "inline; filename=\"report-cards-$classId.pdf\"")
            .header("X-Report-Cards", print.cards.toString())
            .header("X-Missing-Students", print.missing.joinToString(","))
            .contentType(MediaType.APPLICATION_PDF)
            .body(print.pdf)
    }

    @GetMapping("/transcripts/{studentId}")
    @RequiresPermission("grading:report-card:view")
    fun transcript(@PathVariable studentId: UUID): ResponseEntity<ByteArray> = pdf(cards.transcript(studentId), "transcript.pdf")

    // ─────────────── M18 appeals ───────────────

    @GetMapping("/appeals")
    @RequiresPermission("grading:appeal:view")
    fun appeals(@RequestParam(required = false) status: AppealStatus?, @RequestParam(required = false) cursor: String?, @RequestParam(required = false) limit: Int?) =
        appeals.list(status, cursor, limit)

    @PostMapping("/appeals")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("grading:appeal:create")
    fun fileAppeal(@RequestBody b: FileAppealDto) = appeals.file(b)

    /** Reviewer actions need grading:appeal:process; a re-marker submits, and the filer withdraws, with view access. */
    @PostMapping("/appeals/{id}/transition")
    @RequiresPermission("grading:appeal:view")
    fun transitionAppeal(@PathVariable id: UUID, @RequestBody b: AppealTransitionDto) = appeals.transition(id, b)

    @GetMapping("/grading/settings")
    @RequiresPermission("grading:scheme:view")
    fun settings() = appeals.settings()

    @PutMapping("/grading/settings")
    @RequiresPermission("grading:scheme:update")
    fun saveSettings(@RequestBody b: GradingSettingsDto) = appeals.saveSettings(b)

    private fun pdf(bytes: ByteArray, name: String) = ResponseEntity.ok()
        .contentType(MediaType.APPLICATION_PDF)
        .header(HttpHeaders.CONTENT_DISPOSITION, "attachment; filename=\"$name\"")
        .body(bytes)
}

/** One student's result for one exam as a printable page (R17.1). */
@Component
class ResultPapers(
    private val results: ResultService,
    private val assessments: GradedAssessmentRepository,
    private val marks: MarkRepository,
    private val people: PeopleApi,
    private val academic: AcademicApi,
    private val documents: DocumentsApi,
) {
    @Transactional(readOnly = true)
    fun examResult(assessmentId: UUID, studentId: UUID, lang: String): ByteArray {
        val r = results.results(studentId, null, null, PeriodKind.EXAM, assessmentId, null, null).firstOrNull() ?: throw NotFoundException("Result", assessmentId)
        val a = assessments.findById(assessmentId).orElseThrow()
        val m = marks.findByAssessmentIdAndStudentIdAndDeletedAtIsNull(assessmentId, studentId)
        val s = people.studentSummaries(listOf(studentId)).first()
        val subject = academic.subject(a.subjectId)
        val ar = lang != "en"
        val value = when {
            m?.special == SpecialMark.ABS -> if (ar) "غائب" else "Absent"
            m?.special == SpecialMark.EXC -> if (ar) "معذور" else "Excused"
            m?.special == SpecialMark.CHEAT -> if (ar) "غش" else "Cheating"
            else -> "${m?.value?.stripTrailingZeros()?.toPlainString() ?: "—"} / ${a.maxMarks.stripTrailingZeros().toPlainString()}"
        }
        val rows = listOf(
            (if (ar) "الطالب" else "Student") to "${if (ar) s.fullName.ar else s.fullName.en ?: s.fullName.ar} (${s.studentCode})",
            (if (ar) "المادة" else "Subject") to ((if (ar) subject?.name?.ar else subject?.name?.en ?: subject?.name?.ar) ?: ""),
            (if (ar) "الدرجة" else "Mark") to value,
            (if (ar) "النسبة" else "Percent") to (r.percent?.setScale(2, RoundingMode.HALF_UP)?.toPlainString()?.plus("%") ?: "—"),
            (if (ar) "الترتيب" else "Rank") to (r.classRank?.let { "$it / ${r.classSize}" } ?: "—"),
            (if (ar) "متوسط الفصل" else "Class average") to (r.classAverage?.setScale(2, RoundingMode.HALF_UP)?.toPlainString()?.plus("%") ?: "—"),
        )
        val body = StringBuilder("<h1>").append(Html.esc(if (ar) a.title.ar else a.title.en ?: a.title.ar)).append("</h1><table>")
        rows.forEach { (k, v) -> body.append("<tr><th>").append(Html.esc(k)).append("</th><td>").append(Html.esc(v)).append("</td></tr>") }
        body.append("</table>")
        m?.comment?.let { body.append("<p>").append(Html.esc(it)).append("</p>") }
        val css = "h1{font-size:18pt} table{border-collapse:collapse;width:100%} th,td{border:0.3mm solid #555;padding:2mm 3mm;text-align:start} th{background:#eee;width:35%}"
        return documents.renderPdf(documents.page(a.title.ar, if (ar) "ar" else "en", body.toString(), css, pageNumbers = false))
    }
}

/** Tells students and guardians that results are out, when they are released at once (R17.1). */
@Component
class ResultsPublishedNotifier(
    private val assessments: GradedAssessmentRepository,
    private val marks: MarkRepository,
    private val people: PeopleApi,
    private val academic: AcademicApi,
    private val notifications: NotificationApi,
    private val access: GradingAccess,
    private val consumed: ConsumedEvents,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
) {
    @EventListener(condition = "#message.eventType == 'grading.grades-published'")
    fun on(message: OutboxMessage) {
        val e = json.readValue(message.payload, GradesPublished::class.java)
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("grading.results-notifier", message.eventId)) return@asSystem
            if (e.releaseOn.isAfter(access.today())) return@asSystem // released later: the student sees it in the app on the day
            val a = assessments.findById(e.assessmentId).orElse(null) ?: return@asSystem
            val students = marks.findAllByAssessmentIdAndDeletedAtIsNull(a.id).map { it.studentId }
            val guardians = people.guardianUsers(students)
            val selves = people.studentUsers(students)
            val names = people.studentSummaries(students).associate { it.id to it.fullName.ar }
            val subject = academic.subject(a.subjectId)?.name?.ar.orEmpty()
            students.forEach { st ->
                val users = guardians[st].orEmpty() + listOfNotNull(selves[st])
                if (users.isEmpty()) return@forEach
                notifications.notify(
                    NotificationRequest(
                        users.distinct(), "grading.results-published", NotificationCategory.GRADES,
                        mapOf("student.name" to names[st].orEmpty(), "assessment.title" to a.title.ar, "subject.name" to subject),
                        dedupKey = "results:${a.id}:$st", deepLink = "taallam://results?assessmentId=${a.id}",
                        payload = mapOf("assessmentId" to a.id.toString(), "studentId" to st.toString()),
                    ),
                )
            }
        }
    }
}
