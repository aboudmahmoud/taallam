package app.taallam.assessment.internal

import app.taallam.academic.AcademicApi
import app.taallam.assessment.AttemptGraded
import app.taallam.assessment.GradedItem
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.persistence.UuidListConverter
import app.taallam.platform.persistence.dbJson
import app.taallam.tenancy.TenancyApi
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import org.slf4j.LoggerFactory
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.module.kotlin.readValue
import java.math.BigDecimal
import java.security.MessageDigest
import java.security.SecureRandom
import java.sql.Timestamp
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

// ───────────────────────── model ─────────────────────────

enum class AttemptStatus { IN_PROGRESS, SUBMITTED, AUTO_SUBMITTED, GRADED }

enum class IntegrityKind { FOCUS_LOST, FOCUS_RETURNED, APP_BACKGROUNDED, NEW_DEVICE, PASTE, SCREENSHOT, NETWORK_LOST, NETWORK_RESTORED }

/** Events that count as an integrity flag on the monitor (the "returned" / "restored" ones only close an episode). */
private val FLAGGED = setOf(IntegrityKind.FOCUS_LOST, IntegrityKind.APP_BACKGROUNDED, IntegrityKind.NEW_DEVICE, IntegrityKind.PASTE, IntegrityKind.SCREENSHOT)

@Entity
@Table(name = "sitting", schema = "assessment")
class Sitting(
    @Column(name = "exam_id", nullable = false, updatable = false) val examId: UUID,
    @Column(name = "assessment_id") var assessmentId: UUID?,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "class_ids", nullable = false, columnDefinition = "jsonb")
    var classIds: List<UUID>,
    @Column(name = "window_start", nullable = false) var windowStart: Instant,
    @Column(name = "window_end", nullable = false) var windowEnd: Instant,
    @Column(name = "duration_min", nullable = false) var durationMin: Int,
    @Column(name = "shuffle_questions", nullable = false) var shuffleQuestions: Boolean,
    @Column(name = "shuffle_options", nullable = false) var shuffleOptions: Boolean,
    @Column(name = "max_attempts", nullable = false) var maxAttempts: Int,
    @Column(name = "offline_grace_seconds", nullable = false) var offlineGraceSeconds: Int,
    @Column(name = "show_results_at") var showResultsAt: Instant?,
    @Column(nullable = false, updatable = false) val seed: Long,
) : TenantEntity()

@Entity
@Table(name = "sitting_accommodation", schema = "assessment")
class Accommodation(
    @Column(name = "sitting_id", nullable = false, updatable = false) val sittingId: UUID,
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "extra_minutes", nullable = false) var extraMinutes: Int,
    @Column(name = "makeup_start") var makeupStart: Instant?,
    @Column(name = "makeup_end") var makeupEnd: Instant?,
) : TenantEntity()

@Entity
@Table(name = "attempt", schema = "assessment")
class Attempt(
    @Column(name = "sitting_id", nullable = false, updatable = false) val sittingId: UUID,
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(nullable = false, updatable = false) val number: Int,
    @Column(name = "variant_label", nullable = false, updatable = false) val variantLabel: String,
    @Column(name = "device_id") var deviceId: String?,
    @Column(name = "user_id", updatable = false) val userId: UUID?,
    @Column(name = "started_at", nullable = false, updatable = false) val startedAt: Instant,
    @Column(name = "deadline_at", nullable = false) var deadlineAt: Instant,
    @Column(name = "max_score", nullable = false, updatable = false) val maxScore: BigDecimal,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: AttemptStatus = AttemptStatus.IN_PROGRESS
    @Column(name = "submitted_at") var submittedAt: Instant? = null
    @Column(name = "last_seen_at", nullable = false) var lastSeenAt: Instant = startedAt
    @Column(name = "auto_score") var autoScore: BigDecimal? = null
    @Column var score: BigDecimal? = null
    @Column(name = "pending_manual", nullable = false) var pendingManual: Int = 0
    @Column(name = "integrity_flags", nullable = false) var integrityFlags: Int = 0

    val open: Boolean get() = status == AttemptStatus.IN_PROGRESS
}

interface SittingRepository : JpaRepository<Sitting, UUID> {
    fun findAllByExamIdAndDeletedAtIsNullOrderByWindowStart(examId: UUID): List<Sitting>
}

interface AccommodationRepository : JpaRepository<Accommodation, UUID> {
    fun findAllBySittingIdAndDeletedAtIsNull(sittingId: UUID): List<Accommodation>
    fun findBySittingIdAndStudentIdAndDeletedAtIsNull(sittingId: UUID, studentId: UUID): Accommodation?
}

interface AttemptRepository : JpaRepository<Attempt, UUID> {
    fun findAllBySittingIdAndDeletedAtIsNull(sittingId: UUID): List<Attempt>
    fun findAllBySittingIdAndStudentIdAndDeletedAtIsNullOrderByNumber(sittingId: UUID, studentId: UUID): List<Attempt>
}

// ───────────────────────── DTOs ─────────────────────────

data class SittingDto(
    val id: UUID?,
    val examId: UUID?,
    val assessmentId: UUID?,
    val title: LocalizedText?,
    val classIds: List<UUID> = emptyList(),
    val windowStart: Instant,
    val windowEnd: Instant,
    val durationMinutes: Int? = null,
    val shuffleQuestions: Boolean? = null,
    val shuffleOptions: Boolean? = null,
    val maxAttempts: Int? = null,
    val offlineGraceSeconds: Int? = null,
    val showResultsAt: Instant? = null,
    val myAttemptStatus: String? = null,
    val myAttemptId: UUID? = null,
    val subjectId: UUID? = null,
)

data class AnswerSaveDto(val examQuestionId: UUID, val clientSeq: Long, val clientSavedAt: Instant, val response: Map<String, Any?>)

data class IntegrityEventDto(val kind: IntegrityKind, val at: Instant, val detail: Map<String, Any?>? = null)

data class StartAttemptDto(val deviceId: String? = null, val clientTime: Instant? = null)

data class PaperOptionDto(val key: String, val body: Map<String, Any?>)

data class PaperQuestionDto(
    val examQuestionId: UUID,
    val number: Int,
    val type: QuestionType,
    val marks: BigDecimal,
    val stem: Map<String, Any?>,
    val options: List<PaperOptionDto> = emptyList(),
    val matchingRight: List<String> = emptyList(),
    val blanks: Int? = null,
    val savedResponse: Map<String, Any?>? = null,
    val savedSeq: Long? = null,
    /** After results are shown: the marks awarded and teacher feedback. */
    val awarded: BigDecimal? = null,
    val feedback: String? = null,
)

data class PaperSectionDto(val title: LocalizedText, val instructions: Map<String, Any?>?, val questions: List<PaperQuestionDto>)

data class AttemptPaperDto(
    val attemptId: UUID,
    val sittingId: UUID,
    val title: LocalizedText,
    val status: AttemptStatus,
    val variantLabel: String,
    val startedAt: Instant,
    val deadlineAt: Instant,
    val serverTime: Instant,
    val offlineGraceSeconds: Int,
    val sections: List<PaperSectionDto>,
    val score: BigDecimal? = null,
    val maxScore: BigDecimal,
)

data class SaveResultDto(val acknowledged: Map<UUID, Long>, val serverTime: Instant, val deadlineAt: Instant)

data class AttemptStatusRowDto(
    val attemptId: UUID?,
    val studentId: UUID,
    val studentName: LocalizedText? = null,
    val status: String,
    val answered: Int,
    val total: Int,
    val integrityFlags: Int,
    val lastSeenAt: Instant?,
    val score: BigDecimal?,
    val maxScore: BigDecimal? = null,
    val variantLabel: String? = null,
)

data class EssayItemDto(
    val attemptId: UUID,
    val examQuestionId: UUID,
    val sittingId: UUID,
    val number: Int,
    val anonymizedStudentLabel: String,
    val stem: Map<String, Any?>,
    val response: Map<String, Any?>,
    val rubric: Map<String, Any?>?,
    val maxMarks: BigDecimal,
    val marks: BigDecimal? = null,
)

data class EssayGradeDto(val examQuestionId: UUID, val marks: BigDecimal, val rubricScores: Map<String, BigDecimal>? = null, val feedback: String? = null)

data class AccommodationDto(val studentId: UUID, val extraMinutes: Int = 0, val makeUpWindowStart: Instant? = null, val makeUpWindowEnd: Instant? = null)

// ───────────────────────── service ─────────────────────────

/**
 * Online exams (M14, ADR-0018). The server owns the clock: an attempt's deadline is fixed when it starts (duration plus
 * any extra time, never past the window), answers saved by the client's journal are accepted while the clock plus the
 * offline grace allows, and a sweeper submits attempts nobody submitted. Answers are upserted by client sequence, so a
 * replayed or reordered journal never overwrites a newer answer with an older one.
 */
@Service
class OnlineExamService(
    private val sittings: SittingRepository,
    private val accommodations: AccommodationRepository,
    private val attempts: AttemptRepository,
    private val exams: ExamRepository,
    private val variants: ExamVariantRepository,
    private val examService: ExamService,
    private val access: AssessmentAccess,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val audit: AuditTrail,
    private val outbox: OutboxWriter,
    private val jdbc: JdbcTemplate,
) {
    private val random = SecureRandom()

    // ─────────────── sittings ───────────────

    @Transactional(readOnly = true)
    fun sittingsOf(examId: UUID): List<SittingDto> {
        val e = examService.loadVisible(examId)
        return sittings.findAllByExamIdAndDeletedAtIsNullOrderByWindowStart(e.id).map { dto(it, e) }
    }

    @Transactional
    fun schedule(examId: UUID, w: SittingDto): SittingDto {
        val e = examService.loadVisible(examId)
        if (e.status != ExamStatus.APPROVED) throw DomainException("exam-not-approved", "Only an approved exam can be scheduled")
        if (e.mode == ExamMode.PAPER) throw DomainException("exam-not-online", "This exam is set for paper only")
        if (!w.windowEnd.isAfter(w.windowStart)) throw DomainException("invalid-window", "The window must end after it starts")
        if (Duration.between(w.windowStart, w.windowEnd) > Duration.ofDays(14)) throw DomainException("invalid-window", "A window is at most 14 days")
        val classIds = checkClasses(e, w.classIds)
        val s = sittings.save(
            Sitting(
                e.id, w.assessmentId, w.title ?: e.title, classIds, w.windowStart, w.windowEnd, (w.durationMinutes ?: e.durationMin).coerceIn(1, 600),
                w.shuffleQuestions ?: e.shuffleQuestions, w.shuffleOptions ?: e.shuffleOptions, (w.maxAttempts ?: 1).coerceIn(1, 10),
                (w.offlineGraceSeconds ?: 120).coerceIn(0, 3600), w.showResultsAt, random.nextLong(),
            ),
        )
        audit.record("exams.sitting.schedule", "Sitting", s.id, null, mapOf("examId" to e.id, "classIds" to classIds, "windowStart" to s.windowStart, "windowEnd" to s.windowEnd))
        return dto(s, e)
    }

    @Transactional
    fun setAccommodations(sittingId: UUID, list: List<AccommodationDto>) {
        val s = loadSittingForStaff(sittingId)
        val roster = roster(s).toSet()
        list.forEach {
            if (it.studentId !in roster) throw DomainException("student-not-in-sitting", "A student is not in this sitting's classes", mapOf("studentId" to it.studentId))
            if (it.extraMinutes !in 0..600) throw DomainException("invalid-extra-time", "Extra time is 0 to 600 minutes")
            if ((it.makeUpWindowStart == null) != (it.makeUpWindowEnd == null) || (it.makeUpWindowEnd != null && !it.makeUpWindowEnd.isAfter(it.makeUpWindowStart)))
                throw DomainException("invalid-window", "A make-up window needs a start before its end")
        }
        val existing = accommodations.findAllBySittingIdAndDeletedAtIsNull(s.id).associateBy { it.studentId }
        val wanted = list.associateBy { it.studentId }
        existing.values.filter { it.studentId !in wanted }.forEach { it.softDelete(); accommodations.save(it) }
        wanted.values.forEach { w ->
            val a = existing[w.studentId] ?: Accommodation(s.id, w.studentId, 0, null, null)
            a.extraMinutes = w.extraMinutes
            a.makeupStart = w.makeUpWindowStart
            a.makeupEnd = w.makeUpWindowEnd
            accommodations.save(a)
        }
        audit.record("exams.sitting.accommodations", "Sitting", s.id, null, mapOf("students" to wanted.keys))
    }

    @Transactional(readOnly = true)
    fun monitor(sittingId: UUID): List<AttemptStatusRowDto> {
        val s = loadSittingForStaff(sittingId)
        val total = totalQuestions(s)
        val latest = attempts.findAllBySittingIdAndDeletedAtIsNull(s.id).groupBy { it.studentId }.mapValues { (_, l) -> l.maxBy { it.number } }
        val answered = answeredCounts(latest.values.map { it.id })
        val students = (roster(s) + latest.keys).distinct()
        val names = people.studentSummaries(students).associate { it.id to it.fullName }
        return students.map { st ->
            val a = latest[st]
            if (a == null) AttemptStatusRowDto(null, st, names[st], "NOT_STARTED", 0, total, 0, null, null)
            else AttemptStatusRowDto(a.id, st, names[st], a.status.name, answered[a.id] ?: 0, total, a.integrityFlags, a.lastSeenAt, a.score, a.maxScore, a.variantLabel)
        }.sortedBy { names[it.studentId]?.ar ?: "" }
    }

    /** Sittings the calling student can see: their class's, from a week before the window until a week after it closes. */
    @Transactional(readOnly = true)
    fun mine(): List<SittingDto> = visibleTo(callerStudent())

    /** The same list for a guardian about their child: when the exams are and whether they were handed in, not the attempts themselves. */
    @Transactional(readOnly = true)
    fun ofStudent(studentId: UUID): List<SittingDto> {
        val allowed = when (val scope = TaallamContext.require().scope) {
            is AccessScope.Children -> studentId in scope.studentIds
            is AccessScope.Self -> scope.personId == studentId
            else -> false
        }
        if (!allowed) throw NotFoundException("Student", studentId)
        return visibleTo(studentId).map { it.copy(myAttemptId = null) }
    }

    private fun visibleTo(student: UUID): List<SittingDto> {
        val classId = people.currentClasses(listOf(student))[student] ?: return emptyList()
        val now = access.now()
        val rows = jdbc.queryForList(
            """select s.id from assessment.sitting s where s.deleted_at is null and s.class_ids @> ?::jsonb
               and s.window_start < ? and (s.window_end > ? or exists (select 1 from assessment.sitting_accommodation a
                 where a.sitting_id = s.id and a.student_id = ? and a.deleted_at is null and a.makeup_end > ?))
               order by s.window_start""",
            UUID::class.java, dbJson.writeValueAsString(listOf(classId)), Timestamp.from(now.plus(Duration.ofDays(7))),
            Timestamp.from(now.minus(Duration.ofDays(7))), student, Timestamp.from(now),
        ).filterNotNull()
        val list = sittings.findAllById(rows).filter { !it.isDeleted }.sortedBy { it.windowStart }
        val examsById = exams.findAllById(list.map { it.examId }.toSet()).associateBy { it.id }
        return list.map { s ->
            val mine = attempts.findAllBySittingIdAndStudentIdAndDeletedAtIsNullOrderByNumber(s.id, student).lastOrNull()
            dto(s, examsById.getValue(s.examId)).copy(myAttemptStatus = mine?.status?.name ?: "NOT_STARTED", myAttemptId = mine?.id)
        }
    }

    // ─────────────── attempts ───────────────

    @Transactional
    fun start(sittingId: UUID, w: StartAttemptDto): AttemptPaperDto {
        val student = callerStudent()
        val s = sittings.findById(sittingId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Sitting", sittingId)
        val classId = people.currentClasses(listOf(student))[student]
        if (classId == null || classId !in s.classIds) throw NotFoundException("Sitting", sittingId)
        val now = access.now()
        val device = w.deviceId?.trim()?.take(120)?.ifEmpty { null }
        val previous = attempts.findAllBySittingIdAndStudentIdAndDeletedAtIsNullOrderByNumber(s.id, student)
        previous.firstOrNull { it.open }?.let { open ->
            if (closeIfOverdue(open, s, now)) return@let
            if (open.deviceId != null && device != null && open.deviceId != device) {
                // R14.4: one active session. A device silent for two minutes may be taken over (logged as NEW_DEVICE).
                if (Duration.between(open.lastSeenAt, now) < TAKEOVER_AFTER) throw ConflictException("attempt-active-elsewhere", "This exam is open on another device")
                logEvents(open, listOf(IntegrityEventDto(IntegrityKind.NEW_DEVICE, now, mapOf("previous" to hash(open.deviceId!!)))))
                open.deviceId = device
            }
            open.lastSeenAt = now
            attempts.save(open)
            return paper(open, s)
        }
        val acc = accommodations.findBySittingIdAndStudentIdAndDeletedAtIsNull(s.id, student)
        val inWindow = !now.isBefore(s.windowStart) && now.isBefore(s.windowEnd)
        val inMakeup = acc?.makeupStart != null && !now.isBefore(acc.makeupStart) && now.isBefore(acc.makeupEnd)
        if (!inWindow && !inMakeup) {
            throw DomainException(if (now.isBefore(s.windowStart)) "sitting-not-open" else "sitting-closed", "The exam is not open now", mapOf("windowStart" to s.windowStart, "windowEnd" to s.windowEnd))
        }
        if (previous.size >= s.maxAttempts) throw ConflictException("no-attempts-left", "No attempts are left for this exam")
        val windowEnd = if (inWindow) s.windowEnd else acc!!.makeupEnd!!
        val deadline = minOf(now.plus(Duration.ofMinutes((s.durationMin + (acc?.extraMinutes ?: 0)).toLong())), windowEnd)
        val e = exams.findById(s.examId).orElseThrow()
        val label = variantFor(s, e, student)
        val maxScore = e.totalMarks
        val a = attempts.save(Attempt(s.id, student, previous.size + 1, label, device, TaallamContext.require().userId, now, deadline, maxScore))
        audit.record("exams.attempt.start", "Attempt", a.id, null, mapOf("sittingId" to s.id, "studentId" to student, "variant" to label, "deadlineAt" to deadline))
        return paper(a, s)
    }

    @Transactional
    fun resume(attemptId: UUID): AttemptPaperDto {
        val a = loadOwnAttempt(attemptId)
        val s = sittings.findById(a.sittingId).orElseThrow()
        if (a.open && !closeIfOverdue(a, s, access.now())) {
            a.lastSeenAt = access.now()
            attempts.save(a)
        }
        return paper(a, s)
    }

    // A closed attempt answers 409 but keeps its auto-submission.
    @Transactional(noRollbackFor = [ConflictException::class])
    fun save(attemptId: UUID, items: List<AnswerSaveDto>, deviceId: String?): SaveResultDto {
        if (items.size > 100) throw DomainException("too-many-answers", "At most 100 answers per request")
        val a = loadOwnAttempt(attemptId)
        val s = sittings.findById(a.sittingId).orElseThrow()
        val now = access.now()
        checkDevice(a, deviceId)
        if (!a.open || closeIfOverdue(a, s, now)) throw ConflictException("attempt-closed", "This attempt is already submitted")
        val acked = upsert(a, s, items, now)
        a.lastSeenAt = now
        attempts.save(a)
        return SaveResultDto(acked, now, a.deadlineAt)
    }

    @Transactional
    fun logEvents(attemptId: UUID, events: List<IntegrityEventDto>, deviceId: String?) {
        if (events.size > 200) throw DomainException("too-many-events", "At most 200 events per request")
        val a = loadOwnAttempt(attemptId)
        checkDevice(a, deviceId)
        logEvents(a, events)
        attempts.save(a)
    }

    @Transactional
    fun submit(attemptId: UUID, items: List<AnswerSaveDto>, deviceId: String?): AttemptStatusRowDto {
        if (items.size > 500) throw DomainException("too-many-answers", "At most 500 answers")
        val a = loadOwnAttempt(attemptId)
        val s = sittings.findById(a.sittingId).orElseThrow()
        if (!a.open) return row(a, totalQuestions(s)) // idempotent: a repeated submit returns the stored result
        checkDevice(a, deviceId)
        val now = access.now()
        if (now.isAfter(a.deadlineAt.plusSeconds(s.offlineGraceSeconds.toLong()))) {
            finalize(a, s, AttemptStatus.AUTO_SUBMITTED, a.deadlineAt)
        } else {
            upsert(a, s, items, now)
            finalize(a, s, AttemptStatus.SUBMITTED, now)
        }
        return row(a, totalQuestions(s))
    }

    /** Submits every attempt of the current tenant whose deadline and grace have passed; returns how many. */
    @Transactional
    fun autoSubmitDue(now: Instant): Int {
        val due = jdbc.queryForList(
            """select a.id from assessment.attempt a join assessment.sitting s on s.id = a.sitting_id
               where a.status = 'IN_PROGRESS' and a.deadline_at + make_interval(secs => s.offline_grace_seconds) < ? limit 500""",
            UUID::class.java, Timestamp.from(now),
        ).filterNotNull()
        attempts.findAllById(due).forEach { a -> finalize(a, sittings.findById(a.sittingId).orElseThrow(), AttemptStatus.AUTO_SUBMITTED, a.deadlineAt) }
        return due.size
    }

    // ─────────────── essay grading ───────────────

    @Transactional(readOnly = true)
    fun gradingQueue(sittingId: UUID?): List<EssayItemDto> {
        val sittingIds = if (sittingId != null) listOf(loadSittingForStaff(sittingId).id) else visibleSittingIds()
        if (sittingIds.isEmpty()) return emptyList()
        val rows = jdbc.queryForList(
            """select a.id as attempt_id, a.sitting_id, a.variant_label, aa.exam_question_id, aa.response::text as response, aa.manual_marks
               from assessment.attempt_answer aa join assessment.attempt a on a.id = aa.attempt_id
               where aa.needs_manual and aa.manual_marks is null and a.status in ('SUBMITTED', 'AUTO_SUBMITTED')
               and a.sitting_id in (${sittingIds.joinToString(",") { "?" }}) order by a.submitted_at, aa.exam_question_id limit 500""",
            *sittingIds.toTypedArray(),
        )
        return essayItems(rows)
    }

    @Transactional
    fun gradeEssay(attemptId: UUID, g: EssayGradeDto) {
        val a = attempts.findById(attemptId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Attempt", attemptId)
        val s = loadSittingForStaff(a.sittingId)
        if (a.open) throw ConflictException("attempt-open", "The attempt is still in progress")
        val key = keyOf(s, a.variantLabel).firstOrNull { it.examQuestionId == g.examQuestionId } ?: throw NotFoundException("Question", g.examQuestionId)
        if (g.marks.signum() < 0 || g.marks > key.marks) throw DomainException("invalid-marks", "Marks are between 0 and ${key.marks}", mapOf("max" to key.marks))
        g.rubricScores?.values?.forEach { if (it.signum() < 0) throw DomainException("invalid-marks", "Rubric scores are zero or more") }
        if ((g.feedback?.length ?: 0) > 4000) throw DomainException("feedback-too-long", "Feedback is at most 4000 characters")
        val me = access.userId()
        val updated = jdbc.update(
            """update assessment.attempt_answer set manual_marks = ?, rubric_scores = ?::jsonb, feedback = ?, graded_by = ?, graded_at = ?, needs_manual = true
               where attempt_id = ? and exam_question_id = ?""",
            g.marks.setScale(2, java.math.RoundingMode.HALF_UP), g.rubricScores?.let { dbJson.writeValueAsString(it) }, g.feedback?.trim()?.ifEmpty { null }, me,
            Timestamp.from(access.now()), a.id, g.examQuestionId,
        )
        if (updated == 0) {
            // Nothing was answered: a teacher may still record marks (e.g. an answer handed in on paper).
            jdbc.update(
                """insert into assessment.attempt_answer (tenant_id, attempt_id, exam_question_id, response, client_seq, client_saved_at, saved_at, auto_marks, needs_manual, manual_marks, rubric_scores, feedback, graded_by, graded_at)
                   values (?, ?, ?, '{}'::jsonb, 0, ?, ?, null, true, ?, ?::jsonb, ?, ?, ?)""",
                a.tenantId, a.id, g.examQuestionId, Timestamp.from(a.startedAt), Timestamp.from(access.now()), g.marks, g.rubricScores?.let { dbJson.writeValueAsString(it) },
                g.feedback?.trim()?.ifEmpty { null }, me, Timestamp.from(access.now()),
            )
        }
        audit.record("exams.attempt.essay-grade", "Attempt", a.id, null, mapOf("examQuestionId" to g.examQuestionId, "marks" to g.marks))
        rescore(a, s)
    }

    // ─────────────── internals ───────────────

    private fun upsert(a: Attempt, s: Sitting, items: List<AnswerSaveDto>, now: Instant): Map<UUID, Long> {
        if (items.isEmpty()) return emptyMap()
        val known = keyOf(s, a.variantLabel).map { it.examQuestionId }.toSet()
        // The client's own clock may be off; a save stamped a little after the deadline (but sent within the grace) counts.
        val latestSave = a.deadlineAt.plusSeconds(30)
        val accepted = items.filter { it.examQuestionId in known && it.clientSeq >= 0 && !it.clientSavedAt.isAfter(latestSave) }
        accepted.forEach {
            val body = dbJson.writeValueAsString(it.response)
            if (body.length > 20_000) throw DomainException("answer-too-long", "An answer is too long", mapOf("examQuestionId" to it.examQuestionId))
        }
        // Highest sequence per question wins inside the batch as well.
        val best = accepted.groupBy { it.examQuestionId }.mapValues { (_, l) -> l.maxBy { it.clientSeq } }.values.toList()
        if (best.isNotEmpty()) {
            jdbc.batchUpdate(
                """insert into assessment.attempt_answer (tenant_id, attempt_id, exam_question_id, response, client_seq, client_saved_at, saved_at)
                   values (?, ?, ?, ?::jsonb, ?, ?, ?)
                   on conflict (attempt_id, exam_question_id) do update set response = excluded.response, client_seq = excluded.client_seq,
                     client_saved_at = excluded.client_saved_at, saved_at = excluded.saved_at
                   where assessment.attempt_answer.client_seq < excluded.client_seq""",
                best.map { arrayOf<Any?>(a.tenantId, a.id, it.examQuestionId, dbJson.writeValueAsString(it.response), it.clientSeq, Timestamp.from(it.clientSavedAt), Timestamp.from(now)) },
            )
        }
        val ids = items.map { it.examQuestionId }.distinct().filter { it in known }
        if (ids.isEmpty()) return emptyMap()
        return jdbc.query(
            "select exam_question_id, client_seq from assessment.attempt_answer where attempt_id = ? and exam_question_id in (${ids.joinToString(",") { "?" }})",
            { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getLong(2) }, a.id, *ids.toTypedArray(),
        ).toMap()
    }

    /** Ends an attempt: marks every answer of the variant and publishes the result when nothing needs a teacher. */
    private fun finalize(a: Attempt, s: Sitting, status: AttemptStatus, at: Instant) {
        val key = keyOf(s, a.variantLabel)
        val saved = answers(a.id)
        var auto = BigDecimal.ZERO
        var manual = 0
        key.forEach { k ->
            val r = saved[k.examQuestionId]
            val m = AutoGrader.grade(k, r?.response)
            if (m.manual) manual++ else auto = auto.add(m.marks!!)
            if (r != null) {
                jdbc.update(
                    "update assessment.attempt_answer set auto_marks = ?, needs_manual = ? where attempt_id = ? and exam_question_id = ?",
                    m.marks, m.manual, a.id, k.examQuestionId,
                )
            }
        }
        a.status = status
        a.submittedAt = at
        a.autoScore = auto
        a.pendingManual = manual
        attempts.save(a)
        audit.record(if (status == AttemptStatus.AUTO_SUBMITTED) "exams.attempt.auto-submit" else "exams.attempt.submit", "Attempt", a.id, null,
            mapOf("autoScore" to auto, "pendingManual" to manual))
        rescore(a, s)
    }

    /** Recomputes the score from auto and teacher marks; publishes [AttemptGraded] once nothing is left to mark. */
    private fun rescore(a: Attempt, s: Sitting) {
        val key = keyOf(s, a.variantLabel)
        val saved = answers(a.id)
        var total = BigDecimal.ZERO
        var pending = 0
        key.forEach { k ->
            val r = saved[k.examQuestionId]
            when {
                r == null -> Unit
                r.manualMarks != null -> total = total.add(r.manualMarks)
                r.needsManual -> pending++
                else -> total = total.add(r.autoMarks ?: BigDecimal.ZERO)
            }
        }
        a.pendingManual = pending
        if (pending == 0) {
            a.score = total
            a.status = AttemptStatus.GRADED
            val exam = exams.findById(s.examId).orElseThrow()
            outbox.append(AttemptGraded(a.tenantId!!, a.id, s.id, s.assessmentId, a.studentId, total, a.maxScore, exam.id, exam.subjectId, gradedItems(a, s, exam, key, saved)))
        }
        attempts.save(a)
    }

    private fun closeIfOverdue(a: Attempt, s: Sitting, now: Instant): Boolean {
        if (!now.isAfter(a.deadlineAt.plusSeconds(s.offlineGraceSeconds.toLong()))) return false
        finalize(a, s, AttemptStatus.AUTO_SUBMITTED, a.deadlineAt)
        return true
    }

    private fun logEvents(a: Attempt, events: List<IntegrityEventDto>) {
        if (events.isEmpty()) return
        val now = access.now()
        jdbc.batchUpdate(
            "insert into assessment.attempt_event (id, tenant_id, attempt_id, kind, at, detail, received_at) values (?, ?, ?, ?, ?, ?::jsonb, ?)",
            events.map { arrayOf<Any?>(Ids.newId(), a.tenantId, a.id, it.kind.name, Timestamp.from(it.at), it.detail?.let { d -> dbJson.writeValueAsString(d).take(4000) }, Timestamp.from(now)) },
        )
        a.integrityFlags += events.count { it.kind in FLAGGED }
    }

    private fun checkDevice(a: Attempt, deviceId: String?) {
        val d = deviceId?.trim()?.ifEmpty { null } ?: return
        if (a.deviceId != null && a.deviceId != d && a.open) throw ConflictException("session-superseded", "The exam was opened on another device")
    }

    /**
     * The variant a student sits: spread evenly by a hash of the sitting seed and the student, so neighbours rarely
     * share one, and the same student always gets the same variant on a later attempt. Variant A only when the sitting
     * turns shuffling off.
     */
    private fun variantFor(s: Sitting, e: Exam, student: UUID): String {
        val labels = variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(e.id).map { it.label }
        if (labels.isEmpty()) throw DomainException("exam-not-approved", "The exam has no frozen variants")
        if (!s.shuffleQuestions && !s.shuffleOptions) return labels.first()
        val rng = SplitMix64(s.seed xor student.mostSignificantBits xor (student.leastSignificantBits * 31))
        return labels[rng.nextInt(labels.size)]
    }

    /** Each question's marks and choices, with where it sits in the syllabus, for [AttemptGraded]. */
    private fun gradedItems(a: Attempt, s: Sitting, exam: Exam, key: List<KeyEntry>, saved: Map<UUID, SavedAnswer>): List<GradedItem> {
        val content = examService.content(exam)
        val questionOf = content.questions.associate { q -> q.id to content.versions[q.questionVersionId]?.questionId }
        val ids = questionOf.values.filterNotNull().distinct()
        val syllabus = if (ids.isEmpty()) emptyMap() else jdbc.query(
            "select id, unit_id, lesson_id, objective_id from assessment.question where id in (${ids.joinToString(",") { "?" }})",
            { rs, _ -> rs.getObject(1, UUID::class.java) to Triple(rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getObject(4, UUID::class.java)) },
            *ids.toTypedArray(),
        ).toMap()
        val printed = variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(s.examId).firstOrNull { it.label == a.variantLabel }
            ?.questions?.associateBy { it.examQuestionId }.orEmpty()
        return key.mapNotNull { k ->
            val questionId = questionOf[k.examQuestionId] ?: return@mapNotNull null
            val r = saved[k.examQuestionId]
            val earned = r?.manualMarks ?: r?.autoMarks ?: java.math.BigDecimal.ZERO
            val options = printed[k.examQuestionId]?.options.orEmpty()
            val chosen = (r?.response?.get("keys") as? List<*>)?.mapNotNull { it?.toString()?.toIntOrNull() }
                ?.map { p -> options.getOrNull(p) ?: p }.orEmpty()
            val (unit, lesson, objective) = syllabus[questionId] ?: Triple(null, null, null)
            GradedItem(k.examQuestionId, questionId, unit, lesson, objective, earned, k.marks, r != null && r.response.isNotEmpty(), chosen.sorted())
        }
    }

    private fun keyOf(s: Sitting, label: String): List<KeyEntry> =
        variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(s.examId).firstOrNull { it.label == label }?.answerKey
            ?: throw DomainException("exam-not-approved", "The exam's variants are missing")

    private fun paper(a: Attempt, s: Sitting): AttemptPaperDto {
        val e = exams.findById(s.examId).orElseThrow()
        val content = examService.content(e)
        val variant = variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(e.id).first { it.label == a.variantLabel }
        val eqs = content.questions.associateBy { it.id }
        val saved = answers(a.id)
        val showMarks = !a.open && a.status == AttemptStatus.GRADED && s.showResultsAt != null && !access.now().isBefore(s.showResultsAt)
        val bySection = variant.questions.groupBy { eqs[it.examQuestionId]?.sectionId }
        val sections = content.sections.mapNotNull { sec ->
            val qs = bySection[sec.id] ?: return@mapNotNull null
            PaperSectionDto(sec.title, sec.instructions, qs.sortedBy { it.number }.map { vq ->
                val eq = eqs.getValue(vq.examQuestionId)
                val v = content.versions.getValue(eq.questionVersionId)
                val spec = v.answerSpec.orEmpty()
                val r = saved[vq.examQuestionId]
                val base = PaperQuestionDto(vq.examQuestionId, vq.number, v.type, eq.marks, v.stem, savedResponse = r?.response, savedSeq = r?.clientSeq,
                    awarded = if (showMarks) r?.let { it.manualMarks ?: it.autoMarks } ?: BigDecimal.ZERO else null, feedback = if (showMarks) r?.feedback else null)
                when (v.type) {
                    QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE ->
                        base.copy(options = vq.options.mapIndexed { printed, original -> PaperOptionDto(printed.toString(), v.options[original].body) })
                    QuestionType.MATCHING -> {
                        val pairs = (spec["pairs"] as? List<*>).orEmpty().map { it as Map<*, *> }
                        base.copy(
                            options = pairs.mapIndexed { i, p -> PaperOptionDto(i.toString(), ImportText.doc(p["left"] as String)) },
                            matchingRight = vq.items.map { pairs[it]["right"] as String },
                        )
                    }
                    QuestionType.ORDERING -> {
                        val items = (spec["items"] as? List<*>).orEmpty().map { it as String }
                        base.copy(options = vq.items.mapIndexed { printed, original -> PaperOptionDto(printed.toString(), ImportText.doc(items[original])) })
                    }
                    QuestionType.FILL_BLANK -> base.copy(blanks = (spec["blanks"] as? List<*>)?.size)
                    else -> base
                }
            })
        }
        return AttemptPaperDto(
            a.id, s.id, s.title, a.status, a.variantLabel, a.startedAt, a.deadlineAt, access.now(), s.offlineGraceSeconds, sections,
            if (showMarks) a.score else null, a.maxScore,
        )
    }

    private data class SavedAnswer(
        val response: Map<String, Any?>, val clientSeq: Long, val autoMarks: BigDecimal?, val needsManual: Boolean, val manualMarks: BigDecimal?, val feedback: String?,
    )

    private fun answers(attemptId: UUID): Map<UUID, SavedAnswer> = jdbc.query(
        "select exam_question_id, response::text, client_seq, auto_marks, needs_manual, manual_marks, feedback from assessment.attempt_answer where attempt_id = ?",
        { rs, _ ->
            rs.getObject(1, UUID::class.java) to SavedAnswer(
                dbJson.readValue<Map<String, Any?>>(rs.getString(2)), rs.getLong(3), rs.getBigDecimal(4), rs.getBoolean(5), rs.getBigDecimal(6), rs.getString(7),
            )
        },
        attemptId,
    ).toMap()

    private fun answeredCounts(attemptIds: List<UUID>): Map<UUID, Int> = if (attemptIds.isEmpty()) emptyMap() else jdbc.query(
        "select attempt_id, count(*) from assessment.attempt_answer where response <> '{}'::jsonb and attempt_id in (${attemptIds.joinToString(",") { "?" }}) group by attempt_id",
        { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getInt(2) }, *attemptIds.toTypedArray(),
    ).toMap()

    private fun essayItems(rows: List<Map<String, Any?>>): List<EssayItemDto> {
        if (rows.isEmpty()) return emptyList()
        val sittingById = sittings.findAllById(rows.map { it["sitting_id"] as UUID }.toSet()).associateBy { it.id }
        val keys = HashMap<Pair<UUID, String>, Map<UUID, KeyEntry>>()
        val contents = HashMap<UUID, ExamContent>()
        return rows.map { r ->
            val s = sittingById.getValue(r["sitting_id"] as UUID)
            val label = r["variant_label"] as String
            val key = keys.getOrPut(s.id to label) { keyOf(s, label).associateBy { it.examQuestionId } }
            val content = contents.getOrPut(s.examId) { examService.content(exams.findById(s.examId).orElseThrow()) }
            val qid = r["exam_question_id"] as UUID
            val eq = content.questions.first { it.id == qid }
            val v = content.versions.getValue(eq.questionVersionId)
            val k = key.getValue(qid)
            EssayItemDto(
                r["attempt_id"] as UUID, qid, s.id, k.number, anonymous(r["attempt_id"] as UUID), v.stem, dbJson.readValue(r["response"] as String), v.rubric, k.marks,
                r["manual_marks"] as BigDecimal?,
            )
        }
    }

    /** A stable label that hides who wrote the answer (blind marking). */
    private fun anonymous(attemptId: UUID): String = "#" + hash(attemptId.toString()).take(6).uppercase()

    private fun hash(s: String): String = MessageDigest.getInstance("SHA-256").digest(s.toByteArray()).joinToString("") { "%02x".format(it) }

    private fun row(a: Attempt, total: Int) = AttemptStatusRowDto(
        a.id, a.studentId, null, a.status.name, answeredCounts(listOf(a.id))[a.id] ?: 0, total, a.integrityFlags, a.lastSeenAt, a.score, a.maxScore, a.variantLabel,
    )

    private fun totalQuestions(s: Sitting): Int =
        variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(s.examId).firstOrNull()?.questions?.size ?: 0

    private fun roster(s: Sitting): List<UUID> {
        val day = LocalDate.ofInstant(s.windowStart, access.zone())
        return people.rosters(s.classIds, day).values.flatten().distinct()
    }

    private fun checkClasses(e: Exam, classIds: List<UUID>): List<UUID> {
        if (classIds.isEmpty()) throw DomainException("classes-required", "Choose at least one class")
        val infos = academic.classes(classIds)
        classIds.forEach { id ->
            val c = infos[id] ?: throw NotFoundException("Class", id)
            if (c.gradeNodeId != e.gradeNodeId) throw DomainException("class-not-in-grade", "A class is not in the exam's grade", mapOf("classId" to id))
        }
        return classIds.distinct()
    }

    private fun visibleSittingIds(): List<UUID> {
        val all = jdbc.queryForList(
            "select s.id, s.exam_id from assessment.sitting s where s.deleted_at is null and exists (select 1 from assessment.attempt a where a.sitting_id = s.id and a.pending_manual > 0)",
        )
        return all.filter { r -> runCatching { examService.loadVisible(r["exam_id"] as UUID) }.isSuccess }.map { it["id"] as UUID }
    }

    private fun loadSittingForStaff(id: UUID): Sitting {
        val s = sittings.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Sitting", id)
        examService.loadVisible(s.examId)
        return s
    }

    private fun loadOwnAttempt(id: UUID): Attempt {
        val a = attempts.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Attempt", id)
        if (a.studentId != callerStudent()) throw NotFoundException("Attempt", id)
        return a
    }

    /** Only students sit online exams (parents can see results, not answer for their children). */
    private fun callerStudent(): UUID = when (val s = access.scope()) {
        is AccessScope.Self -> s.personId ?: throw DomainException("student-only", "Only a student can take an online exam")
        else -> throw DomainException("student-only", "Only a student can take an online exam")
    }

    private fun dto(s: Sitting, e: Exam) = SittingDto(
        s.id, s.examId, s.assessmentId, s.title, s.classIds, s.windowStart, s.windowEnd, s.durationMin, s.shuffleQuestions, s.shuffleOptions,
        s.maxAttempts, s.offlineGraceSeconds, s.showResultsAt, subjectId = e.subjectId,
    )

    companion object {
        val TAKEOVER_AFTER: Duration = Duration.ofMinutes(2)
    }
}

/** Submits attempts left open past their deadline and grace, in every tenant (R14.1). */
@Component
class AttemptSweeper(
    private val online: OnlineExamService,
    private val tenancy: TenancyApi,
    private val tx: TenantTransactions,
    private val clock: java.time.Clock,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.exams.auto-submit-interval-ms:30000}")
    fun sweep() {
        val now = clock.instant()
        for (tenant in tenancy.activeTenantIds()) {
            try {
                tx.asSystem(tenant) { online.autoSubmitDue(now) }
            } catch (e: Exception) {
                log.error("Auto-submit failed for tenant {}", tenant, e)
            }
        }
    }
}
