package app.taallam.content.internal

import app.taallam.kernel.RichDocs
import app.taallam.academic.AcademicApi
import app.taallam.curriculum.AssignmentInfo
import app.taallam.curriculum.CurriculumApi
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainEvent
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.JsonMapConverter
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.UuidListConverter
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.web.Page
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.math.RoundingMode
import java.time.Duration
import java.time.Instant
import java.util.UUID

// ───────────────────────── model ─────────────────────────

enum class LatePolicy { ACCEPT, ACCEPT_WITH_PENALTY, REJECT }
enum class SubmissionStatus { SUBMITTED, GRADED, RETURNED }
enum class HomeworkStatus { OPEN, DUE_SOON, OVERDUE, CLOSED }
enum class MySubmissionStatus { NOT_SUBMITTED, SUBMITTED, LATE, GRADED, RETURNED }

@Entity
@Table(name = "homework", schema = "content")
class Homework(
    @Column(name = "teaching_assignment_id", nullable = false, updatable = false) val teachingAssignmentId: UUID,
    @Column(name = "teacher_id", nullable = false, updatable = false) val teacherId: UUID,
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Column(name = "class_section_id", updatable = false) val classSectionId: UUID?,
    @Column(name = "elective_group_id", updatable = false) val electiveGroupId: UUID?,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(columnDefinition = "jsonb")
    var body: Map<String, Any?>?,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "file_ids", nullable = false, columnDefinition = "jsonb")
    var fileIds: List<UUID>,
    @Column(name = "due_at", nullable = false) var dueAt: Instant,
    @Column(name = "max_marks", nullable = false) var maxMarks: BigDecimal,
    @Enumerated(EnumType.STRING) @Column(name = "late_policy", nullable = false) var latePolicy: LatePolicy,
    @Column(name = "late_penalty_pct_per_day", nullable = false) var latePenaltyPctPerDay: BigDecimal,
    @Column(name = "allow_resubmit", nullable = false) var allowResubmit: Boolean,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "target_student_ids", columnDefinition = "jsonb")
    var targetStudentIds: List<UUID>?,
) : TenantEntity()

@Entity
@Table(name = "submission", schema = "content")
class Submission(
    @Column(name = "homework_id", nullable = false, updatable = false) val homeworkId: UUID,
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column var text: String?,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "file_ids", nullable = false, columnDefinition = "jsonb")
    var fileIds: List<UUID>,
    @Column(name = "submitted_at", nullable = false) var submittedAt: Instant,
    @Column(name = "submitted_by") var submittedBy: UUID?,
    @Column(nullable = false) var late: Boolean,
) : TenantEntity() {
    @Column(nullable = false) var attempt: Int = 1
    @Column(name = "raw_marks") var rawMarks: BigDecimal? = null
    @Column var marks: BigDecimal? = null
    @Column(name = "penalty_applied") var penaltyApplied: BigDecimal? = null

    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(columnDefinition = "jsonb")
    var feedback: Map<String, Any?>? = null

    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: SubmissionStatus = SubmissionStatus.SUBMITTED
    @Column(name = "graded_at") var gradedAt: Instant? = null
    @Column(name = "graded_by") var gradedBy: UUID? = null
}

interface HomeworkRepository : JpaRepository<Homework, UUID> {
    fun findAllByDueAtGreaterThanEqualAndDueAtLessThanAndDeletedAtIsNullOrderByDueAt(from: Instant, to: Instant): List<Homework>
    fun findAllByDeletedAtIsNull(): List<Homework>
    fun findAllByTeacherIdAndDeletedAtIsNull(teacherId: UUID): List<Homework>
    fun findAllByClassSectionIdInAndDeletedAtIsNull(classIds: Collection<UUID>): List<Homework>
    fun findAllByElectiveGroupIdInAndDeletedAtIsNull(groupIds: Collection<UUID>): List<Homework>
}

interface SubmissionRepository : JpaRepository<Submission, UUID> {
    fun findAllByHomeworkIdAndDeletedAtIsNull(homeworkId: UUID): List<Submission>
    fun findAllByHomeworkIdInAndDeletedAtIsNull(homeworkIds: Collection<UUID>): List<Submission>
    fun findAllByHomeworkIdInAndStudentIdInAndDeletedAtIsNull(homeworkIds: Collection<UUID>, studentIds: Collection<UUID>): List<Submission>
    fun findByHomeworkIdAndStudentIdAndDeletedAtIsNull(homeworkId: UUID, studentId: UUID): Submission?
}

// ───────────────────────── DTOs ─────────────────────────

data class HomeworkWriteDto(
    val teachingAssignmentId: UUID,
    val title: LocalizedText,
    val body: Map<String, Any?>? = null,
    val fileIds: List<UUID> = emptyList(),
    val dueAt: Instant,
    val maxMarks: BigDecimal? = null,
    val latePolicy: LatePolicy? = null,
    val latePenaltyPctPerDay: BigDecimal? = null,
    val allowResubmit: Boolean? = null,
    val targetClassIds: List<UUID>? = null,
    val targetStudentIds: List<UUID>? = null,
)

data class HomeworkDto(
    val id: UUID,
    val teachingAssignmentId: UUID,
    val subjectId: UUID,
    val teacherId: UUID,
    val title: LocalizedText,
    val body: Map<String, Any?>?,
    val fileIds: List<UUID>,
    val attachments: List<AttachmentDto>?,
    val dueAt: Instant,
    val maxMarks: BigDecimal,
    val latePolicy: LatePolicy,
    val latePenaltyPctPerDay: BigDecimal,
    val allowResubmit: Boolean,
    val targetClassIds: List<UUID>,
    val targetStudentIds: List<UUID>?,
    val status: HomeworkStatus,
    val mySubmissionStatus: MySubmissionStatus?,
    val submittedCount: Int?,
    val version: Long,
)

data class SubmissionWriteDto(val text: String? = null, val fileIds: List<UUID> = emptyList(), val studentId: UUID? = null)

data class SubmissionDto(
    val id: UUID,
    val homeworkId: UUID,
    val studentId: UUID,
    val studentName: LocalizedText?,
    val text: String?,
    val fileIds: List<UUID>,
    val attachments: List<AttachmentDto>,
    val submittedAt: Instant,
    val late: Boolean,
    val attempt: Int,
    val rawMarks: BigDecimal?,
    val marks: BigDecimal?,
    val penaltyApplied: BigDecimal?,
    val feedback: Map<String, Any?>?,
    val status: SubmissionStatus,
    val version: Long,
)

data class GradeDto(val marks: BigDecimal? = null, val feedback: Map<String, Any?>? = null, val returnForRevision: Boolean = false)

data class HomeworkAssigned(
    override val tenantId: UUID,
    val homeworkId: UUID,
    val title: LocalizedText,
    val dueAt: Instant,
    val studentIds: List<UUID>,
    val subjectId: UUID? = null,
    val teacherId: UUID? = null,
    val teachingAssignmentId: UUID? = null,
    val classSectionId: UUID? = null,
    val maxMarks: BigDecimal? = null,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Homework"
    override val aggregateId = homeworkId
    override val eventType = "homework.assigned"
}

/** A student handed in (or handed in again) a homework; for engagement analytics (ADR-0020). */
data class HomeworkSubmitted(
    override val tenantId: UUID,
    val homeworkId: UUID,
    val submissionId: UUID,
    val studentId: UUID,
    val subjectId: UUID,
    val dueAt: Instant,
    val submittedAt: Instant,
    val late: Boolean,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Homework"
    override val aggregateId = homeworkId
    override val eventType = "homework.submitted"
}

/** R7.3: the grading module (M16) records it under the "homework" category. */
data class HomeworkGraded(
    override val tenantId: UUID,
    val homeworkId: UUID,
    val submissionId: UUID,
    val studentId: UUID,
    val subjectId: UUID,
    val teachingAssignmentId: UUID,
    val marks: BigDecimal,
    val maxMarks: BigDecimal,
    val gradedAt: Instant,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Homework"
    override val aggregateId = homeworkId
    override val eventType = "homework.graded"

    companion object {
        const val CATEGORY = "homework"
    }
}

// ───────────────────────── service ─────────────────────────

/** R7.1–R7.3: homework for a teaching assignment's roster (or chosen students), submissions with files, late policy and grading. */
@Service
@Transactional
class HomeworkService(
    private val homework: HomeworkRepository,
    private val submissions: SubmissionRepository,
    private val access: ContentAccess,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val files: FilesApi,
    private val outbox: OutboxWriter,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
) {
    private fun branchOf(a: AssignmentInfo): UUID =
        a.classSectionId?.let { academic.classInfo(it)?.branchId } ?: academic.year(a.academicYearId)?.branchId ?: throw NotFoundException("TeachingAssignment", a.id)

    /** The students [h] is for today: the assignment's roster, narrowed to the chosen students. */
    private fun targets(h: Homework): List<UUID> {
        val roster = curriculum.roster(h.teachingAssignmentId, access.today())
        return h.targetStudentIds ?: roster
    }

    /** Learners' homework: their class or elective groups, where the homework targets everyone or them. */
    private fun forStudents(studentIds: Set<UUID>): Map<UUID, Set<UUID>> {
        if (studentIds.isEmpty()) return emptyMap()
        val classes = people.currentClasses(studentIds)
        val groups = curriculum.electiveGroupsOfStudents(studentIds, access.today())
        val list = homework.findAllByClassSectionIdInAndDeletedAtIsNull(classes.values.toSet()) +
            homework.findAllByElectiveGroupIdInAndDeletedAtIsNull(groups.values.flatten().toSet())
        return list.distinctBy { it.id }.associate { h ->
            h.id to studentIds.filter { s ->
                val inGroup = (h.classSectionId != null && classes[s] == h.classSectionId) || (h.electiveGroupId != null && h.electiveGroupId in (groups[s] ?: emptySet()))
                inGroup && (h.targetStudentIds == null || s in h.targetStudentIds!!)
            }.toSet()
        }.filterValues { it.isNotEmpty() }
    }

    private fun canManage(h: Homework): Boolean {
        val me = access.callerTeacherId()
        if (me != null && me == h.teacherId) return true
        if (access.isOffice() && access.officeSees(h.branchId, h.subjectId)) return true
        // A teacher who now holds the assignment (after a reassignment) manages its homework.
        return me != null && curriculum.assignment(h.teachingAssignmentId)?.teacherId == me
    }

    private fun load(id: UUID): Homework = homework.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Homework", id)

    /** Returns the caller's students the homework is for (empty for staff who manage it); throws 404 when not visible. */
    private fun requireVisible(h: Homework): Set<UUID> {
        val students = access.callerStudents()
        if (students != null) return forStudents(students)[h.id] ?: throw NotFoundException("Homework", h.id)
        if (canManage(h)) return emptySet()
        throw NotFoundException("Homework", h.id)
    }

    private fun status(h: Homework, now: Instant): HomeworkStatus = when {
        h.dueAt.isAfter(now.plus(Duration.ofHours(48))) -> HomeworkStatus.OPEN
        h.dueAt.isAfter(now) -> HomeworkStatus.DUE_SOON
        h.latePolicy == LatePolicy.REJECT -> HomeworkStatus.CLOSED
        else -> HomeworkStatus.OVERDUE
    }

    @Transactional(readOnly = true)
    fun list(classId: UUID?, studentId: UUID?, status: HomeworkStatus?, cursor: String?, limit: Int?): Page<HomeworkDto> {
        val size = (limit ?: 50).coerceIn(1, 200)
        val after = cursor?.let { runCatching { UUID.fromString(it) }.getOrElse { throw DomainException("invalid-cursor", "Malformed cursor") } }
        val now = access.now()
        val students = access.callerStudents()
        val forWhom: Map<UUID, Set<UUID>>
        val candidates: List<Homework>
        if (students != null) {
            val chosen = studentId?.let { if (it !in students) throw NotFoundException("Student", it) else setOf(it) } ?: students
            forWhom = forStudents(chosen)
            candidates = homework.findAllById(forWhom.keys).filter { !it.isDeleted }
        } else {
            forWhom = emptyMap()
            val me = access.callerTeacherId()
            val base = when {
                classId != null -> homework.findAllByClassSectionIdInAndDeletedAtIsNull(listOf(classId))
                !access.isOffice() && me != null -> homework.findAllByTeacherIdAndDeletedAtIsNull(me) +
                    curriculum.activeAssignments(access.today(), me).map { it.id }.toSet().let { mine -> homework.findAllByDeletedAtIsNull().filter { it.teachingAssignmentId in mine } }
                else -> homework.findAllByDeletedAtIsNull()
            }
            candidates = base.distinctBy { it.id }.filter { canManage(it) }.filter { studentId == null || studentId in targets(it) }
        }
        val list = candidates
            .filter { classId == null || it.classSectionId == classId }
            .filter { status == null || status(it, now) == status }
            .sortedWith(compareByDescending<Homework> { it.dueAt }.thenBy { it.id })
        val start = after?.let { a -> list.indexOfFirst { it.id == a } + 1 } ?: 0
        val page = list.drop(start).take(size + 1)
        val shown = page.take(size)
        val mine = if (students != null) {
            submissions.findAllByHomeworkIdInAndStudentIdInAndDeletedAtIsNull(shown.map { it.id }, forWhom.values.flatten().toSet()).groupBy { it.homeworkId }
        } else {
            emptyMap()
        }
        val counts = if (students == null) submittedCounts(shown.map { it.id }) else emptyMap()
        return Page(
            shown.map { h -> dto(h, now, false, mySubmission(students, forWhom[h.id], mine[h.id]), counts[h.id]) },
            if (page.size > size) shown.last().id.toString() else null,
        )
    }

    private fun submittedCounts(ids: List<UUID>): Map<UUID, Int> {
        if (ids.isEmpty()) return emptyMap()
        val out = HashMap<UUID, Int>()
        jdbc.query(
            "select homework_id, count(*) from content.submission where deleted_at is null and homework_id = any(?) group by homework_id",
            { rs -> out[rs.getObject(1, UUID::class.java)] = rs.getInt(2) },
            ids.toTypedArray(),
        )
        return out
    }

    /** For a learner context with one student the homework is for, that student's status. */
    private fun mySubmission(students: Set<UUID>?, applies: Set<UUID>?, subs: List<Submission>?): MySubmissionStatus? {
        if (students == null || applies == null || applies.size != 1) return null
        val s = subs?.firstOrNull { it.studentId == applies.single() } ?: return MySubmissionStatus.NOT_SUBMITTED
        return when (s.status) {
            SubmissionStatus.GRADED -> MySubmissionStatus.GRADED
            SubmissionStatus.RETURNED -> MySubmissionStatus.RETURNED
            SubmissionStatus.SUBMITTED -> if (s.late) MySubmissionStatus.LATE else MySubmissionStatus.SUBMITTED
        }
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): HomeworkDto {
        val h = load(id)
        val applies = requireVisible(h)
        val students = access.callerStudents()
        val subs = if (students != null) submissions.findAllByHomeworkIdInAndStudentIdInAndDeletedAtIsNull(listOf(h.id), applies) else null
        return dto(h, access.now(), true, mySubmission(students, applies.takeIf { students != null }, subs), if (students == null) submittedCounts(listOf(h.id))[h.id] ?: 0 else null)
    }

    fun create(b: HomeworkWriteDto): HomeworkDto {
        val a = curriculum.assignment(b.teachingAssignmentId) ?: throw NotFoundException("TeachingAssignment", b.teachingAssignmentId)
        val branch = branchOf(a)
        val me = access.callerTeacherId()
        val today = access.today()
        if (access.isOffice()) {
            if (!access.officeSees(branch, a.subjectId)) throw NotFoundException("TeachingAssignment", a.id)
        } else if (me != a.teacherId) {
            throw NotFoundException("TeachingAssignment", a.id)
        }
        if (a.validFrom.isAfter(today) || (a.validTo != null && a.validTo!!.isBefore(today))) throw DomainException("assignment-inactive", "The teaching assignment is not active")
        val fields = validate(b, emptySet())
        b.targetClassIds?.takeIf { it.isNotEmpty() }?.let { ids ->
            if (a.classSectionId == null || ids.toSet() != setOf(a.classSectionId)) throw DomainException("target-class-mismatch", "Homework targets the assignment's class")
        }
        val roster = curriculum.roster(a.id, today).toSet()
        val chosen = b.targetStudentIds?.distinct()?.takeIf { it.isNotEmpty() }
        chosen?.forEach { if (it !in roster) throw DomainException("student-not-in-class", "A chosen student is not taught by this assignment", mapOf("studentId" to it)) }
        val h = homework.save(
            Homework(
                a.id, a.teacherId, a.subjectId, a.classSectionId, a.electiveGroupId, branch, b.title, b.body, b.fileIds.distinct(), b.dueAt,
                fields.maxMarks, fields.policy, fields.penalty, b.allowResubmit ?: false, chosen,
            ),
        )
        outbox.append(
            HomeworkAssigned(
                TaallamContext.require().requireTenant(), h.id, h.title, h.dueAt, chosen ?: roster.toList(),
                subjectId = h.subjectId, teacherId = h.teacherId, teachingAssignmentId = h.teachingAssignmentId, classSectionId = h.classSectionId, maxMarks = h.maxMarks,
            ),
        )
        audit.record("homework.create", "Homework", h.id)
        return dto(h, access.now(), true, null, 0)
    }

    fun update(id: UUID, b: HomeworkWriteDto, ifMatch: String?): HomeworkDto {
        val h = load(id)
        if (!canManage(h)) throw NotFoundException("Homework", id)
        Versioning.check(h, ifMatch)
        if (b.teachingAssignmentId != h.teachingAssignmentId) throw DomainException("assignment-immutable", "Homework cannot move to another assignment")
        val fields = validate(b, h.fileIds.toSet() + RichDocs.fileIds(h.body), allowPastDue = true)
        val roster = curriculum.roster(h.teachingAssignmentId, access.today()).toSet()
        val chosen = b.targetStudentIds?.distinct()?.takeIf { it.isNotEmpty() }
        chosen?.forEach { if (it !in roster && it !in (h.targetStudentIds ?: emptyList())) throw DomainException("student-not-in-class", "A chosen student is not taught by this assignment", mapOf("studentId" to it)) }
        h.title = b.title; h.body = b.body; h.fileIds = b.fileIds.distinct(); h.dueAt = b.dueAt
        h.maxMarks = fields.maxMarks; h.latePolicy = fields.policy; h.latePenaltyPctPerDay = fields.penalty
        h.allowResubmit = b.allowResubmit ?: h.allowResubmit; h.targetStudentIds = chosen
        homework.saveAndFlush(h)
        audit.record("homework.update", "Homework", h.id)
        return dto(h, access.now(), true, null, submittedCounts(listOf(h.id))[h.id] ?: 0)
    }

    fun delete(id: UUID) {
        val h = load(id)
        if (!canManage(h)) throw NotFoundException("Homework", id)
        if (submissions.findAllByHomeworkIdAndDeletedAtIsNull(h.id).any { it.status == SubmissionStatus.GRADED }) {
            throw ConflictException("homework-graded", "Graded homework cannot be deleted")
        }
        submissions.findAllByHomeworkIdAndDeletedAtIsNull(h.id).forEach { it.softDelete() }
        h.softDelete()
        audit.record("homework.delete", "Homework", h.id)
    }

    private data class Fields(val maxMarks: BigDecimal, val policy: LatePolicy, val penalty: BigDecimal)

    private fun validate(b: HomeworkWriteDto, knownFiles: Set<UUID>, allowPastDue: Boolean = false): Fields {
        if (b.title.ar.isBlank()) throw DomainException("title-required", "The Arabic title is required")
        if (b.title.ar.length > 200 || (b.title.en?.length ?: 0) > 200) throw DomainException("title-too-long", "Titles are at most 200 characters")
        if (!allowPastDue && !b.dueAt.isAfter(access.now())) throw DomainException("due-in-past", "The due time must be in the future")
        val max = (b.maxMarks ?: BigDecimal.TEN).setScale(2, RoundingMode.HALF_UP)
        if (max <= BigDecimal.ZERO || max > BigDecimal(1000)) throw DomainException("invalid-max-marks", "Maximum marks must be between 0 and 1000")
        val policy = b.latePolicy ?: LatePolicy.ACCEPT
        val penalty = (b.latePenaltyPctPerDay ?: BigDecimal.ZERO).setScale(2, RoundingMode.HALF_UP)
        if (policy == LatePolicy.ACCEPT_WITH_PENALTY && (penalty <= BigDecimal.ZERO || penalty > BigDecimal(100))) {
            throw DomainException("invalid-penalty", "The daily late penalty must be between 0 and 100 percent")
        }
        RichDocs.validate(b.body)
        if (b.fileIds.size > 20) throw DomainException("too-many-files", "At most 20 attachments")
        ((b.fileIds + RichDocs.fileIds(b.body)).toSet() - knownFiles).forEach { files.requireOwnReadyFile(it, FilePurpose.CONTENT) }
        return Fields(max, policy, if (policy == LatePolicy.ACCEPT_WITH_PENALTY) penalty else BigDecimal.ZERO.setScale(2))
    }

    /** R7.2: a student (or their parent) hands in text and/or files; late rules and resubmission apply. */
    fun submit(id: UUID, b: SubmissionWriteDto): SubmissionDto {
        val h = load(id)
        val students = access.callerStudents() ?: throw DomainException("learner-only", "Only a student or their parent can submit homework")
        val student = when {
            b.studentId != null -> b.studentId.takeIf { it in students } ?: throw NotFoundException("Student", b.studentId)
            students.size == 1 -> students.single()
            else -> throw DomainException("student-required", "Choose which child is submitting")
        }
        if (student !in (forStudents(setOf(student))[h.id] ?: emptySet())) throw NotFoundException("Homework", id)
        val text = b.text?.trim()?.ifEmpty { null }
        if (text == null && b.fileIds.isEmpty()) throw DomainException("submission-empty", "Write an answer or attach a file")
        if ((text?.length ?: 0) > 20_000) throw DomainException("text-too-long", "The answer is too long")
        if (b.fileIds.size > 10) throw DomainException("too-many-files", "At most 10 files")
        val now = access.now()
        val late = now.isAfter(h.dueAt)
        val existing = submissions.findByHomeworkIdAndStudentIdAndDeletedAtIsNull(h.id, student)
        val known = existing?.fileIds?.toSet() ?: emptySet()
        (b.fileIds.toSet() - known).forEach { files.requireOwnReadyFile(it, FilePurpose.SUBMISSION) }
        val returned = existing?.status == SubmissionStatus.RETURNED
        if (late && h.latePolicy == LatePolicy.REJECT && !returned) throw DomainException("submission-closed", "The due time has passed and late work is not accepted")
        val s = if (existing == null) {
            submissions.save(Submission(h.id, student, text, b.fileIds.distinct(), now, TaallamContext.require().userId, late))
        } else {
            when {
                existing.status == SubmissionStatus.GRADED -> throw ConflictException("already-graded", "This homework is already graded")
                returned -> Unit
                !h.allowResubmit -> throw ConflictException("already-submitted", "This homework was already submitted")
                late -> throw ConflictException("resubmit-closed", "Resubmission closes at the due time")
            }
            existing.apply {
                this.text = text; fileIds = b.fileIds.distinct(); submittedAt = now; submittedBy = TaallamContext.require().userId
                this.late = late; attempt += 1; status = SubmissionStatus.SUBMITTED; rawMarks = null; marks = null; penaltyApplied = null
            }.also { submissions.saveAndFlush(it) }
        }
        audit.record("homework.submit", "Submission", s.id)
        outbox.append(HomeworkSubmitted(TaallamContext.require().requireTenant(), h.id, s.id, student, h.subjectId, h.dueAt, now, late))
        return subDto(s, null)
    }

    @Transactional(readOnly = true)
    fun submissionsOf(id: UUID): List<SubmissionDto> {
        val h = load(id)
        val applies = requireVisible(h)
        val list = if (access.callerStudents() != null) {
            submissions.findAllByHomeworkIdInAndStudentIdInAndDeletedAtIsNull(listOf(h.id), applies)
        } else {
            submissions.findAllByHomeworkIdAndDeletedAtIsNull(h.id)
        }
        val names = people.studentSummaries(list.map { it.studentId }).associate { it.id to it.fullName }
        return list.sortedBy { it.submittedAt }.map { subDto(it, names[it.studentId]) }
    }

    /** A student a homework was set for, with what they handed in. */
    data class Target(val homework: Homework, val studentId: UUID, val submission: Submission?)

    /** Every target of the homework due in [from, to) that the caller may see, for reports; stops after [max]. */
    @Transactional(readOnly = true)
    fun targetsForReport(from: Instant, to: Instant, max: Int): List<Target> {
        val due = homework.findAllByDueAtGreaterThanEqualAndDueAtLessThanAndDeletedAtIsNullOrderByDueAt(from, to)
        val mine = access.callerStudents()?.let(::forStudents)
        val visible = due.filter { h -> if (mine != null) h.id in mine else canManage(h) }
        val handedIn = submissions.findAllByHomeworkIdInAndDeletedAtIsNull(visible.map { it.id }).groupBy { it.homeworkId }
        return visible.asSequence().flatMap { h ->
            val bySubmitter = handedIn[h.id].orEmpty().associateBy { it.studentId }
            // A student who handed in and has since left the class still counts.
            val who = mine?.getValue(h.id) ?: (targets(h) + bySubmitter.keys).distinct()
            who.asSequence().map { Target(h, it, bySubmitter[it]) }
        }.take(max).toList()
    }

    /** R7.3: marks within the maximum, the late penalty applied on the raw marks, or a return for revision. */
    fun grade(submissionId: UUID, b: GradeDto): SubmissionDto {
        val s = submissions.findById(submissionId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Submission", submissionId)
        val h = load(s.homeworkId)
        if (!canManage(h)) throw NotFoundException("Submission", submissionId)
        RichDocs.validate(b.feedback)
        s.feedback = b.feedback
        s.gradedAt = access.now()
        s.gradedBy = TaallamContext.require().userId
        if (b.returnForRevision) {
            s.status = SubmissionStatus.RETURNED
            s.rawMarks = null; s.marks = null; s.penaltyApplied = null
        } else {
            val raw = (b.marks ?: throw DomainException("marks-required", "Enter the marks")).setScale(2, RoundingMode.HALF_UP)
            if (raw < BigDecimal.ZERO || raw > h.maxMarks) throw DomainException("marks-out-of-range", "Marks must be between 0 and ${h.maxMarks.stripTrailingZeros().toPlainString()}")
            val pct = if (s.late && h.latePolicy == LatePolicy.ACCEPT_WITH_PENALTY) {
                val days = (Duration.between(h.dueAt, s.submittedAt).toSeconds() + 86_399) / 86_400
                (h.latePenaltyPctPerDay * BigDecimal(days)).min(BigDecimal(100))
            } else {
                BigDecimal.ZERO
            }
            val final = raw.multiply(BigDecimal(100) - pct).divide(BigDecimal(100), 2, RoundingMode.HALF_UP)
            s.rawMarks = raw; s.marks = final; s.penaltyApplied = raw - final
            s.status = SubmissionStatus.GRADED
            outbox.append(HomeworkGraded(TaallamContext.require().requireTenant(), h.id, s.id, s.studentId, h.subjectId, h.teachingAssignmentId, final, h.maxMarks, s.gradedAt!!))
        }
        submissions.saveAndFlush(s)
        audit.record("homework.grade", "Submission", s.id, after = mapOf("marks" to s.marks, "status" to s.status))
        return subDto(s, people.studentSummaries(listOf(s.studentId)).firstOrNull()?.fullName)
    }

    /** Files of homework the caller may see, or of submissions they handed in or manage. Null when no homework uses the file. */
    @Transactional(readOnly = true)
    fun canReadFile(fileId: UUID): Boolean? {
        val id = fileId.toString()
        val hw = jdbc.queryForList(
            "select id from content.homework where deleted_at is null and (file_ids @> jsonb_build_array(?::text) or body::text like ?)",
            UUID::class.java, id, "%$id%",
        ).filterNotNull()
        val subs = jdbc.queryForList(
            "select id from content.submission where deleted_at is null and file_ids @> jsonb_build_array(?::text)",
            UUID::class.java, id,
        ).filterNotNull()
        if (hw.isEmpty() && subs.isEmpty()) return null
        if (hw.any { hid -> runCatching { requireVisible(load(hid)) }.isSuccess }) return true
        val students = access.callerStudents()
        return submissions.findAllById(subs).any { s ->
            if (students != null) s.studentId in students else runCatching { canManage(load(s.homeworkId)) }.getOrDefault(false)
        }
    }

    private fun attachments(ids: List<UUID>): List<AttachmentDto> {
        val infos = files.infos(ids)
        return ids.mapNotNull { fid -> infos[fid]?.let { AttachmentDto(fid, it.fileName, it.mime, it.size, files.signedUrl(fid)) } }
    }

    private fun dto(h: Homework, now: Instant, withBody: Boolean, mine: MySubmissionStatus?, submitted: Int?) = HomeworkDto(
        h.id, h.teachingAssignmentId, h.subjectId, h.teacherId, h.title, if (withBody) h.body else null, h.fileIds,
        if (withBody) attachments((h.fileIds + RichDocs.fileIds(h.body)).distinct()) else null,
        h.dueAt, h.maxMarks, h.latePolicy, h.latePenaltyPctPerDay, h.allowResubmit, listOfNotNull(h.classSectionId),
        if (access.callerStudents() == null) h.targetStudentIds else null, status(h, now), mine, submitted, h.version,
    )

    private fun subDto(s: Submission, name: LocalizedText?) = SubmissionDto(
        s.id, s.homeworkId, s.studentId, name, s.text, s.fileIds, attachments(s.fileIds), s.submittedAt, s.late, s.attempt,
        s.rawMarks, s.marks, s.penaltyApplied, s.feedback, s.status, s.version,
    )
}
