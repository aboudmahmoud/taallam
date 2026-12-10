package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.assessment.AttemptGraded
import app.taallam.curriculum.CurriculumApi
import app.taallam.grading.GradeAmended
import app.taallam.grading.GradesPublished
import app.taallam.grading.PublishedMark
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.people.StudentSummary
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.imports.ImportChecks
import app.taallam.platform.imports.ImportColumn
import app.taallam.platform.imports.ImportCommitted
import app.taallam.platform.imports.ImportError
import app.taallam.platform.imports.ImportHandler
import app.taallam.platform.imports.ImportRow
import app.taallam.platform.imports.ImportRowOutcome
import app.taallam.platform.imports.ImportSession
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.persistence.Versioning
import jakarta.persistence.EntityManager
import jakarta.persistence.LockModeType
import org.slf4j.LoggerFactory
import org.springframework.context.event.EventListener
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.math.RoundingMode
import java.sql.Timestamp
import java.time.LocalDate
import java.util.UUID

// ───────────────────────── DTOs ─────────────────────────

data class AssessmentDto(
    val id: UUID? = null,
    val teachingAssignmentId: UUID,
    val categoryKey: CategoryKey,
    val gradingPeriodId: UUID,
    val title: LocalizedText,
    val heldOn: LocalDate? = null,
    val maxMarks: BigDecimal,
    val examId: UUID? = null,
    val sittingId: UUID? = null,
    val source: AssessmentSource? = null,
    val batchStatus: BatchStatus? = null,
    val subjectId: UUID? = null,
    val classSectionId: UUID? = null,
    val electiveGroupId: UUID? = null,
    val releaseOn: LocalDate? = null,
    val reviewNote: String? = null,
    val version: Long? = null,
)

data class MarkRowDto(
    val markId: UUID?,
    val student: StudentSummary,
    val value: BigDecimal?,
    val special: SpecialMark?,
    val comment: String?,
    val version: Long?,
    val source: AssessmentSource?,
)

data class SheetStats(val average: BigDecimal?, val min: BigDecimal?, val max: BigDecimal?, val passRate: BigDecimal?)

data class MarkSheetDto(val assessment: AssessmentDto, val status: BatchStatus, val etag: String, val rows: List<MarkRowDto>, val stats: SheetStats)

data class MarkWriteDto(val studentId: UUID, val value: BigDecimal? = null, val special: SpecialMark? = null, val comment: String? = null, val baseVersion: Long? = null)

enum class BatchAction { SUBMIT, APPROVE, RETURN, PUBLISH }

data class BatchTransitionDto(val action: BatchAction, val comment: String? = null, val releaseOn: LocalDate? = null)

data class AmendRequestDto(val newValue: BigDecimal? = null, val special: SpecialMark? = null, val reason: String)

data class AmendmentDto(
    val id: UUID, val markId: UUID, val oldValue: BigDecimal?, val oldSpecial: SpecialMark?, val newValue: BigDecimal?, val newSpecial: SpecialMark?,
    val reason: String, val appealId: UUID?, val actorId: UUID, val approvedBy: UUID?, val status: AmendmentStatus, val at: java.time.Instant,
)

data class AmendmentDecisionDto(val approve: Boolean, val comment: String? = null)

data class BatchEventDto(val action: String, val from: BatchStatus, val to: BatchStatus, val actorId: UUID, val comment: String?, val at: java.time.Instant)

// ───────────────────────── service ─────────────────────────

/**
 * Grade entry (M15): assessments per teaching assignment, the mark grid with per-row optimistic versions, the batch
 * workflow DRAFT → SUBMITTED → APPROVED → PUBLISHED with four-eyes review, and amendments of published marks, which
 * are the only way a published mark changes (enforced by a database trigger, AT-7.4).
 */
@Service
class MarkService(
    private val assessments: GradedAssessmentRepository,
    private val marks: MarkRepository,
    private val amendments: MarkAmendmentRepository,
    private val results: ResultService,
    private val access: GradingAccess,
    private val curriculum: CurriculumApi,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val audit: AuditTrail,
    private val outbox: OutboxWriter,
    private val jdbc: JdbcTemplate,
    private val em: EntityManager,
) {
    // ─────────────── assessments ───────────────

    @Transactional
    fun create(w: AssessmentDto): AssessmentDto {
        val ta = curriculum.assignment(w.teachingAssignmentId) ?: throw NotFoundException("TeachingAssignment", w.teachingAssignmentId)
        val classInfo = ta.classSectionId?.let { academic.classInfo(it) }
        val branch = classInfo?.branchId ?: academic.year(ta.academicYearId)?.branchId ?: throw NotFoundException("AcademicYear", ta.academicYearId)
        val mine = access.staffId() == ta.teacherId
        if (!mine && (access.isTeacher() || !access.officeSees(branch, ta.subjectId))) throw NotFoundException("TeachingAssignment", w.teachingAssignmentId)
        val period = academic.gradingPeriod(w.gradingPeriodId)?.takeIf { it.academicYearId == ta.academicYearId }
            ?: throw DomainException("period-not-in-year", "The grading period is not in the assignment's year")
        if (w.maxMarks.signum() <= 0 || w.maxMarks > BigDecimal(1000)) throw DomainException("invalid-max-marks", "Maximum marks are between 0 and 1000")
        if (w.title.ar.isBlank() && w.title.en.isNullOrBlank()) throw DomainException("title-required", "Give the assessment a title")
        w.heldOn?.let { if (it.isBefore(period.startsOn) || it.isAfter(period.endsOn)) throw DomainException("date-outside-period", "The date is outside the grading period") }
        val a = assessments.save(
            GradedAssessment(
                ta.id, ta.academicYearId, branch, ta.subjectId, ta.classSectionId, ta.electiveGroupId, classInfo?.gradeNodeId, w.categoryKey,
                period.id, w.title, w.heldOn, w.maxMarks.setScale(2, RoundingMode.HALF_UP), w.examId,
                if (w.sittingId != null) AssessmentSource.ONLINE else AssessmentSource.MANUAL,
            ).also { it.sittingId = w.sittingId },
        )
        audit.record("grading.assessment.create", "Assessment", a.id, null, mapOf("title" to a.title.ar, "maxMarks" to a.maxMarks, "category" to a.category.name))
        return dto(a)
    }

    @Transactional(readOnly = true)
    fun list(teachingAssignmentId: UUID?, gradingPeriodId: UUID?, status: BatchStatus?): List<AssessmentDto> {
        val where = StringBuilder("deleted_at is null")
        val args = ArrayList<Any>()
        teachingAssignmentId?.let { where.append(" and teaching_assignment_id = ?"); args += it }
        gradingPeriodId?.let { where.append(" and grading_period_id = ?"); args += it }
        status?.let { where.append(" and batch_status = ?"); args += it.name }
        val ids = jdbc.queryForList("select id from grading.assessment where $where order by held_on nulls last, created_at limit 500", UUID::class.java, *args.toTypedArray())
        return assessments.findAllById(ids.filterNotNull()).filter { access.seesAssessment(it) }
            .sortedWith(compareBy<GradedAssessment, LocalDate?>(nullsLast<LocalDate>()) { it.heldOn }.thenBy { it.createdAt }).map { dto(it) }
    }

    // ─────────────── mark sheet ───────────────

    @Transactional(readOnly = true)
    fun sheet(id: UUID): MarkSheetDto = sheetOf(load(id))

    @Transactional
    fun save(id: UUID, rows: List<MarkWriteDto>, ifMatch: String?): MarkSheetDto {
        val a = load(id)
        if (!a.editable) throw ConflictException("batch-locked", "These marks are ${a.status.name.lowercase()} and cannot be edited")
        if (!canEnter(a)) throw NotFoundException("Assessment", id)
        Versioning.check(a, ifMatch)
        if (rows.size > 500) throw DomainException("too-many-rows", "At most 500 rows")
        val roster = roster(a).toSet()
        val existing = marks.findAllByAssessmentIdAndDeletedAtIsNull(a.id).associateBy { it.studentId }
        val errors = ArrayList<Map<String, Any?>>()
        rows.forEach { r ->
            val problem = when {
                r.studentId !in roster && r.studentId !in existing -> "student-not-in-class"
                r.value != null && r.special != null -> "value-and-special"
                r.value != null && (r.value.signum() < 0 || r.value > a.maxMarks) -> "out-of-range"
                r.value != null && r.value.stripTrailingZeros().scale() > 2 -> "too-many-decimals"
                (r.comment?.length ?: 0) > 500 -> "comment-too-long"
                else -> null
            }
            if (problem != null) errors += mapOf("studentId" to r.studentId, "code" to problem, "max" to a.maxMarks)
        }
        if (errors.isNotEmpty()) throw DomainException("invalid-marks", "Some marks are not valid", mapOf("errors" to errors))
        rows.forEach { r ->
            val m = existing[r.studentId]
            if (m != null && r.baseVersion != null && r.baseVersion != m.version) {
                throw ConflictException("mark-conflict", "Someone else changed this mark", mapOf("studentId" to r.studentId, "markId" to m.id, "version" to m.version))
            }
            val target = m ?: Mark(a.id, r.studentId, null, null, null, AssessmentSource.MANUAL)
            if (m != null && m.value == r.value && m.special == r.special && m.comment == r.comment?.trim()?.ifEmpty { null }) return@forEach
            target.value = r.value?.setScale(2, RoundingMode.HALF_UP)
            target.special = r.special
            target.comment = r.comment?.trim()?.ifEmpty { null }
            if (m != null && m.source == AssessmentSource.ONLINE) target.source = AssessmentSource.MANUAL
            marks.save(target)
        }
        em.lock(a, LockModeType.OPTIMISTIC_FORCE_INCREMENT)
        audit.record("grading.marks.save", "Assessment", a.id, null, mapOf("rows" to rows.size))
        em.flush()
        return sheetOf(a)
    }

    // ─────────────── workflow (R15.2) ───────────────

    @Transactional
    fun transition(id: UUID, t: BatchTransitionDto): MarkSheetDto {
        val a = load(id)
        val me = access.userId()
        val from = a.status
        when (t.action) {
            BatchAction.SUBMIT -> {
                if (!a.editable) throw ConflictException("invalid-transition", "Only draft or returned marks can be submitted")
                if (!canEnter(a)) throw NotFoundException("Assessment", id)
                val missing = roster(a).toSet() - marks.findAllByAssessmentIdAndDeletedAtIsNull(a.id).filter { it.value != null || it.special != null }.map { it.studentId }.toSet()
                if (missing.isNotEmpty()) throw DomainException("marks-incomplete", "Enter a mark or ABS/EXC for every student", mapOf("missing" to missing.size))
                a.status = BatchStatus.SUBMITTED
                a.submittedBy = me
                a.submittedAt = access.now()
            }
            BatchAction.APPROVE, BatchAction.RETURN -> {
                if (!access.isReviewer()) throw DomainException("reviewer-only", "A supervisor reviews submitted marks")
                val allowed = if (t.action == BatchAction.APPROVE) setOf(BatchStatus.SUBMITTED) else setOf(BatchStatus.SUBMITTED, BatchStatus.APPROVED)
                if (from !in allowed) throw ConflictException("invalid-transition", "The marks are ${from.name.lowercase()}")
                if (a.submittedBy == me) throw DomainException("four-eyes", "Marks are reviewed by someone other than who submitted them")
                if (t.action == BatchAction.RETURN) {
                    if (t.comment.isNullOrBlank()) throw DomainException("comment-required", "Say what needs to change")
                    a.status = BatchStatus.RETURNED
                    a.reviewNote = t.comment.trim()
                } else {
                    a.status = BatchStatus.APPROVED
                    a.approvedBy = me
                    a.approvedAt = access.now()
                    a.reviewNote = t.comment?.trim()?.ifEmpty { null }
                }
            }
            BatchAction.PUBLISH -> {
                if (!access.isPublisher()) throw DomainException("publisher-only", "School administration publishes marks")
                if (from != BatchStatus.APPROVED) throw ConflictException("invalid-transition", "Only approved marks can be published")
                if (a.submittedBy == me) throw DomainException("four-eyes", "Marks are published by someone other than who submitted them")
                val release = t.releaseOn ?: access.today()
                a.status = BatchStatus.PUBLISHED
                a.publishedBy = me
                a.publishedAt = access.now()
                a.releaseOn = release
                jdbc.update("update grading.mark set published = true, updated_at = now(), updated_by = ? where assessment_id = ? and deleted_at is null", me, a.id)
            }
        }
        assessments.save(a)
        jdbc.update(
            "insert into grading.batch_event (id, tenant_id, assessment_id, action, from_status, to_status, actor_id, comment, at) values (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            Ids.newId(), a.tenantId, a.id, t.action.name, from.name, a.status.name, me, t.comment?.trim()?.ifEmpty { null }, Timestamp.from(access.now()),
        )
        audit.record("grading.batch.${t.action.name.lowercase()}", "Assessment", a.id, mapOf("status" to from.name), mapOf("status" to a.status.name, "comment" to t.comment))
        em.flush()
        if (a.status == BatchStatus.PUBLISHED) {
            results.recomputeFor(a)
            val published = jdbc.query(
                "select student_id, value, special from grading.mark where assessment_id = ? and deleted_at is null",
                { rs, _ -> PublishedMark(rs.getObject(1, UUID::class.java), rs.getBigDecimal(2), rs.getString(3)) }, a.id,
            )
            outbox.append(
                GradesPublished(
                    a.tenantId!!, a.id, a.subjectId, a.classSectionId ?: a.electiveGroupId!!, a.gradingPeriodId, a.releaseOn!!,
                    teachingAssignmentId = a.teachingAssignmentId, branchId = a.branchId, academicYearId = a.academicYearId,
                    classSectionId = a.classSectionId, electiveGroupId = a.electiveGroupId, category = a.category.name, heldOn = a.heldOn,
                    maxMarks = a.maxMarks, examId = a.examId, submittedAt = a.submittedAt, publishedAt = a.publishedAt, marks = published,
                ),
            )
        }
        return sheetOf(a)
    }

    @Transactional(readOnly = true)
    fun events(id: UUID): List<BatchEventDto> {
        load(id)
        return jdbc.query(
            "select action, from_status, to_status, actor_id, comment, at from grading.batch_event where assessment_id = ? order by at",
            { rs, _ -> BatchEventDto(rs.getString(1), BatchStatus.valueOf(rs.getString(2)), BatchStatus.valueOf(rs.getString(3)), rs.getObject(4, UUID::class.java), rs.getString(5), rs.getTimestamp(6).toInstant()) },
            id,
        )
    }

    // ─────────────── amendments ───────────────

    /**
     * Changes a published mark. Office staff and supervisors apply it at once; a teacher's request waits for a
     * reviewer. The old and new values, the reason and who approved are kept (R15.2).
     */
    @Transactional
    fun amend(markId: UUID, r: AmendRequestDto): AmendmentDto {
        val m = marks.findById(markId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Mark", markId)
        val a = load(m.assessmentId)
        if (!m.published) throw ConflictException("mark-not-published", "Edit the mark sheet instead: these marks are not published")
        checkAmendment(a, r)
        val me = access.userId()
        val am = amendments.save(MarkAmendment(m.id, m.value, m.special, r.newValue?.setScale(2, RoundingMode.HALF_UP), r.special, r.reason.trim(), null, me))
        audit.record("grading.mark.amend-request", "Mark", m.id, mapOf("value" to m.value, "special" to m.special?.name), mapOf("value" to r.newValue, "special" to r.special?.name, "reason" to r.reason))
        if (!access.isTeacher()) apply(am, m, a, me)
        return dto(am)
    }

    @Transactional
    fun decideAmendment(amendmentId: UUID, d: AmendmentDecisionDto): AmendmentDto {
        val am = amendments.findById(amendmentId).orElse(null) ?: throw NotFoundException("Amendment", amendmentId)
        val m = marks.findById(am.markId).orElseThrow()
        val a = load(m.assessmentId)
        if (!access.isReviewer()) throw DomainException("reviewer-only", "A supervisor decides amendment requests")
        if (am.status != AmendmentStatus.PENDING) throw ConflictException("invalid-transition", "This request is already decided")
        val me = access.userId()
        if (am.actorId == me) throw DomainException("four-eyes", "A request is decided by someone other than who made it")
        if (d.approve) {
            if (m.value != am.oldValue || m.special != am.oldSpecial) throw ConflictException("mark-conflict", "The mark changed since the request was made")
            apply(am, m, a, me)
        } else {
            am.status = AmendmentStatus.REJECTED
            am.approvedBy = me
            am.decidedAt = access.now()
            amendments.save(am)
            audit.record("grading.mark.amend-reject", "Mark", m.id, null, mapOf("amendmentId" to am.id, "comment" to d.comment))
        }
        return dto(am)
    }

    /** Applies an amendment decided on behalf of an appeal (R18.3). */
    @Transactional
    fun amendForAppeal(markId: UUID, newValue: BigDecimal, reason: String, appealId: UUID): MarkAmendment {
        val m = marks.findById(markId).orElseThrow()
        val a = load(m.assessmentId)
        val me = access.userId()
        val am = amendments.save(MarkAmendment(m.id, m.value, m.special, newValue.setScale(2, RoundingMode.HALF_UP), null, reason, appealId, me))
        apply(am, m, a, me)
        return am
    }

    @Transactional(readOnly = true)
    fun history(markId: UUID): List<AmendmentDto> {
        val m = marks.findById(markId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Mark", markId)
        load(m.assessmentId)
        return amendments.findAllByMarkIdOrderByCreatedAt(m.id).map { dto(it) }
    }

    @Transactional(readOnly = true)
    fun pendingAmendments(): List<AmendmentDto> {
        if (!access.isReviewer()) return emptyList()
        val ids = jdbc.queryForList("select id from grading.mark_amendment where status = 'PENDING' order by created_at limit 200", UUID::class.java).filterNotNull()
        return amendments.findAllById(ids).filter { am ->
            marks.findById(am.markId).orElse(null)?.let { m -> assessments.findById(m.assessmentId).orElse(null)?.let { access.seesAssessment(it) } } == true
        }.map { dto(it) }
    }

    private fun checkAmendment(a: GradedAssessment, r: AmendRequestDto) {
        if (r.reason.trim().length < 5) throw DomainException("reason-required", "Give a reason of at least 5 characters")
        if (r.newValue != null && r.special != null) throw DomainException("value-and-special", "Give a value or a special mark, not both")
        if (r.newValue == null && r.special == null) throw DomainException("value-required", "Give the new value or a special mark")
        if (r.newValue != null && (r.newValue.signum() < 0 || r.newValue > a.maxMarks)) throw DomainException("out-of-range", "The value is between 0 and ${a.maxMarks}", mapOf("max" to a.maxMarks))
    }

    private fun apply(am: MarkAmendment, m: Mark, a: GradedAssessment, approver: UUID) {
        val old = m.value
        // The published-mark trigger lets this transaction through only while the flag is on (AT-7.4).
        jdbc.queryForObject("select set_config('taallam.mark_amendment', 'on', true)", String::class.java)
        m.value = am.newValue
        m.special = am.newSpecial
        marks.save(m)
        em.flush()
        jdbc.queryForObject("select set_config('taallam.mark_amendment', 'off', true)", String::class.java)
        am.status = AmendmentStatus.APPLIED
        am.approvedBy = approver
        am.decidedAt = access.now()
        amendments.save(am)
        audit.record("grading.mark.amend", "Mark", m.id, mapOf("value" to old, "special" to am.oldSpecial?.name),
            mapOf("value" to m.value, "special" to m.special?.name, "reason" to am.reason, "appealId" to am.appealId, "approvedBy" to approver))
        results.recomputeFor(a)
        outbox.append(GradeAmended(a.tenantId!!, m.id, a.id, m.studentId, old, m.value, am.appealId, m.special?.name))
    }

    // ─────────────── online exams ───────────────

    /** Writes an online attempt's score (scaled to the assessment's maximum) while the batch is still open. */
    @Transactional
    fun recordOnline(e: AttemptGraded): Boolean {
        val a = e.assessmentId?.let { assessments.findById(it).orElse(null) }?.takeIf { !it.isDeleted } ?: return false
        if (!a.editable) return false
        val value = if (e.maxScore.signum() == 0) BigDecimal.ZERO
        else e.score.multiply(a.maxMarks).divide(e.maxScore, 2, RoundingMode.HALF_UP).min(a.maxMarks)
        val m = marks.findByAssessmentIdAndStudentIdAndDeletedAtIsNull(a.id, e.studentId)
        if (m != null && m.source != AssessmentSource.ONLINE && (m.value != null || m.special != null)) return false // a teacher's entry wins
        val target = m ?: Mark(a.id, e.studentId, null, null, null, AssessmentSource.ONLINE)
        target.value = value
        target.special = null
        target.source = AssessmentSource.ONLINE
        marks.save(target)
        return true
    }

    // ─────────────── helpers ───────────────

    internal fun load(id: UUID): GradedAssessment {
        val a = assessments.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Assessment", id)
        if (!access.seesAssessment(a)) throw NotFoundException("Assessment", id)
        return a
    }

    private fun canEnter(a: GradedAssessment): Boolean =
        curriculum.assignment(a.teachingAssignmentId)?.teacherId == access.staffId() || (!access.isTeacher() && access.officeSees(a.branchId, a.subjectId))

    internal fun roster(a: GradedAssessment): List<UUID> = curriculum.roster(a.teachingAssignmentId, a.heldOn ?: access.today())

    private fun sheetOf(a: GradedAssessment): MarkSheetDto {
        val ms = marks.findAllByAssessmentIdAndDeletedAtIsNull(a.id).associateBy { it.studentId }
        val students = (roster(a) + ms.keys).distinct()
        val summaries = people.studentSummaries(students).sortedBy { it.fullName.ar }
        val rows = summaries.map { s ->
            val m = ms[s.id]
            MarkRowDto(m?.id, s, m?.value, m?.special, m?.comment, m?.version, m?.source)
        }
        val values = ms.values.mapNotNull { it.value }
        val half = a.maxMarks.divide(BigDecimal(2))
        val stats = if (values.isEmpty()) SheetStats(null, null, null, null) else SheetStats(
            values.fold(BigDecimal.ZERO, BigDecimal::add).divide(BigDecimal(values.size), 2, RoundingMode.HALF_UP),
            values.min(), values.max(),
            BigDecimal(values.count { it >= half } * 100).divide(BigDecimal(values.size), 1, RoundingMode.HALF_UP),
        )
        return MarkSheetDto(dto(a), a.status, "\"${a.version}\"", rows, stats)
    }

    internal fun dto(a: GradedAssessment) = AssessmentDto(
        a.id, a.teachingAssignmentId, a.category, a.gradingPeriodId, a.title, a.heldOn, a.maxMarks, a.examId, a.sittingId, a.source, a.status,
        a.subjectId, a.classSectionId, a.electiveGroupId, a.releaseOn, a.reviewNote, a.version,
    )

    private fun dto(am: MarkAmendment) = AmendmentDto(
        am.id, am.markId, am.oldValue, am.oldSpecial, am.newValue, am.newSpecial, am.reason, am.appealId, am.actorId, am.approvedBy, am.status, am.createdAt,
    )
}

/** Turns graded online attempts into marks (assessment → grading, ADR-0018). */
@Component
class OnlineMarksListener(
    private val service: MarkService,
    private val consumed: ConsumedEvents,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @EventListener(condition = "#message.eventType == 'assessment.attempt-graded'")
    fun on(message: OutboxMessage) {
        val e = json.readValue(message.payload, AttemptGraded::class.java)
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("grading.online-marks", message.eventId)) return@asSystem
            if (!service.recordOnline(e)) log.info("Attempt {} not recorded: no open assessment {}", e.attemptId, e.assessmentId)
        }
    }
}

/** Excel/CSV import of one assessment's marks (entity MARKS, option `assessmentId`): student code, mark or ABS/EXC/CHEAT, comment. */
@Component
class MarksImportHandler(
    private val assessments: GradedAssessmentRepository,
    private val marks: MarkRepository,
    private val service: MarkService,
    private val people: PeopleApi,
) : ImportHandler {
    override val entity = "MARKS"
    override val columns = listOf(
        ImportColumn("studentCode", LocalizedText("كود الطالب", "Student code"), true, "S-0001"),
        ImportColumn("mark", LocalizedText("الدرجة أو غ/ع (غياب، عذر)", "Mark or ABS/EXC/CHEAT"), true, "17.5"),
        ImportColumn("comment", LocalizedText("ملاحظة", "Comment"), false, ""),
    )

    override fun open(options: Map<String, Any?>): ImportSession {
        val id = (options["assessmentId"] as? String)?.let { runCatching { UUID.fromString(it) }.getOrNull() }
            ?: throw DomainException("assessment-required", "Choose the assessment to import into")
        val a = service.load(id)
        if (!a.editable) throw ConflictException("batch-locked", "These marks cannot be edited")
        val roster = service.roster(a).toSet()
        return object : ImportSession {
            private val seen = HashSet<UUID>()

            override fun validate(row: ImportRow): List<ImportError> {
                val errors = ArrayList(ImportChecks.required(row, listOf("studentCode", "mark")))
                val student = row["studentCode"]?.let { people.studentIdByCode(it.trim()) }
                if (row["studentCode"] != null && (student == null || student !in roster)) errors += ImportError("studentCode", "not-in-class", "The student is not in this class")
                if (student != null && !seen.add(student)) errors += ImportError("studentCode", "duplicate", "The student appears twice")
                row["mark"]?.let { raw -> if (parse(raw, a.maxMarks) == null) errors += ImportError("mark", "invalid", "A number from 0 to ${a.maxMarks}, or ABS / EXC / CHEAT") }
                if ((row["comment"]?.length ?: 0) > 500) errors += ImportError("comment", "too-long", "At most 500 characters")
                return errors
            }

            override fun commit(row: ImportRow): ImportCommitted {
                val student = people.studentIdByCode(row["studentCode"]!!.trim())!!
                val (value, special) = parse(row["mark"]!!, a.maxMarks)!!
                val m = marks.findByAssessmentIdAndStudentIdAndDeletedAtIsNull(a.id, student)
                val target = m ?: Mark(a.id, student, null, null, null, AssessmentSource.IMPORT)
                target.value = value
                target.special = special
                target.comment = row["comment"]?.trim()?.ifEmpty { null } ?: target.comment
                target.source = AssessmentSource.IMPORT
                val saved = marks.save(target)
                return ImportCommitted(if (m == null) ImportRowOutcome.CREATED else ImportRowOutcome.UPDATED, saved.id)
            }
        }
    }

    /** A mark in the sheet: a number (Arabic digits and comma decimals allowed) or a special mark in English or Arabic. */
    internal fun parse(raw: String, max: BigDecimal): Pair<BigDecimal?, SpecialMark?>? {
        val t = ImportChecks.latinDigits(raw).trim().replace('٫', '.').replace(',', '.')
        when (t.uppercase()) {
            "ABS", "غ", "غائب", "غياب" -> return null to SpecialMark.ABS
            "EXC", "ع", "عذر", "معذور" -> return null to SpecialMark.EXC
            "CHEAT", "غش" -> return null to SpecialMark.CHEAT
        }
        val v = t.toBigDecimalOrNull() ?: return null
        if (v.signum() < 0 || v > max || v.stripTrailingZeros().scale() > 2) return null
        return v.setScale(2, RoundingMode.HALF_UP) to null
    }
}
