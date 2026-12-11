package app.taallam.support.internal

import app.taallam.curriculum.CurriculumApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.persistence.Versioning
import org.springframework.dao.OptimisticLockingFailureException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.RowMapper
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class LessonAnswerDto(val id: UUID, val authorId: UUID, val authorName: String?, val body: String, val at: Instant)

/** Contract schema LessonQuestion. */
data class LessonQuestionDto(
    val id: UUID,
    val lessonId: UUID,
    val subjectId: UUID,
    val classSectionId: UUID,
    val studentId: UUID,
    val askedByName: String?,
    val mine: Boolean,
    val body: String,
    val status: String,
    val createdAt: Instant,
    val answers: List<LessonAnswerDto>,
    val lessonTitle: LocalizedText? = null,
)

data class TextDto(val body: String)

/** A stored question with the account that asked it (not shown to classmates). */
internal data class QuestionRow(val q: LessonQuestionDto, val askedBy: UUID)

/**
 * Per-lesson Q&A (R10.2). A student asks about a lesson; the question belongs to their class, whose students read the
 * thread (without the names of classmates: minors' data, Law 151/2020). The teachers of that subject and class answer,
 * and are told of each new question; the student is told of each answer. Parents read their children's questions.
 */
@Service
class LessonQaService(
    private val jdbc: JdbcTemplate,
    private val access: SupportAccess,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val identity: IdentityApi,
    private val audit: AuditTrail,
) {
    @Transactional(readOnly = true)
    fun list(lessonId: UUID): List<LessonQuestionDto> {
        val lesson = curriculum.lessons(listOf(lessonId))[lessonId] ?: throw NotFoundException("Lesson", lessonId)
        val rows = jdbc.query(
            "select * from support.lesson_question where lesson_id = ? order by created_at", rowMapper(), lessonId,
        )
        val visible = rows.filter { canSee(it.q.studentId, it.q.classSectionId, lesson.subjectId) }
        return withAnswers(visible)
    }

    @Transactional
    fun ask(lessonId: UUID, t: TextDto): LessonQuestionDto {
        val lesson = curriculum.lessons(listOf(lessonId))[lessonId] ?: throw NotFoundException("Lesson", lessonId)
        val student = (access.scope() as? app.taallam.platform.context.AccessScope.Self)?.personId
            ?: throw ForbiddenException("students-only", "Students ask questions about their lessons")
        val body = t.body.trim().ifEmpty { throw DomainException("body-required", "Write the question") }
        if (body.length > 4000) throw DomainException("body-too-long", "At most 4000 characters")
        val cls = people.currentClasses(listOf(student))[student] ?: throw DomainException("no-class", "You are not in a class this year")
        val now = Timestamp.from(access.now())
        val id = Ids.newId()
        jdbc.update(
            """insert into support.lesson_question (id, tenant_id, lesson_id, subject_id, class_section_id, student_id, asked_by, body, created_at, updated_at)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            id, access.tenant(), lessonId, lesson.subjectId, cls, student, access.me(), body, now, now,
        )
        val teachers = teachersOf(cls, lesson.subjectId)
        access.notify(
            identity.usersOfPersons(teachers).values.flatten(), "support.lesson-question",
            mapOf("lesson.title" to lesson.title.ar), "lesson-question:$id", "/lessons/$lessonId/questions",
        )
        return withAnswers(jdbc.query("select * from support.lesson_question where id = ?", rowMapper(), id)).single()
    }

    @Transactional
    fun answer(questionId: UUID, t: TextDto): LessonQuestionDto {
        val q = jdbc.query("select * from support.lesson_question where id = ?", rowMapper(), questionId).firstOrNull()?.q
            ?: throw NotFoundException("LessonQuestion", questionId)
        val teaches = access.callerStaffId()?.let { it in teachersOf(q.classSectionId, q.subjectId) } == true
        val office = access.isOffice() && access.officeSees(people.studentBranches(listOf(q.studentId))[q.studentId])
        if (!teaches && !office) throw NotFoundException("LessonQuestion", questionId)
        if (q.status == "CLOSED") throw DomainException("question-closed", "The question is closed")
        val body = t.body.trim().ifEmpty { throw DomainException("body-required", "Write the answer") }
        if (body.length > 4000) throw DomainException("body-too-long", "At most 4000 characters")
        val now = Timestamp.from(access.now())
        val aid = Ids.newId()
        jdbc.update(
            "insert into support.lesson_answer (id, tenant_id, question_id, author_id, body, created_at) values (?, ?, ?, ?, ?, ?)",
            aid, access.tenant(), questionId, access.me(), body, now,
        )
        jdbc.update("update support.lesson_question set status = 'ANSWERED', updated_at = ? where id = ?", now, questionId)
        audit.record("support.lesson-question.answer", "LessonQuestion", questionId, null, mapOf("answerId" to aid))
        val lesson = curriculum.lessons(listOf(q.lessonId))[q.lessonId]
        access.notify(
            access.studentAndGuardians(q.studentId), "support.lesson-answered",
            mapOf("lesson.title" to (lesson?.title?.ar ?: "")), "lesson-answer:$aid", "/lessons/${q.lessonId}/questions",
        )
        return withAnswers(jdbc.query("select * from support.lesson_question where id = ?", rowMapper(), questionId)).single()
    }

    private fun teachersOf(classId: UUID, subjectId: UUID): Set<UUID> =
        curriculum.activeAssignments(access.today()).filter { it.classSectionId == classId && it.subjectId == subjectId }.map { it.teacherId }.toSet()

    private fun canSee(student: UUID, cls: UUID, subject: UUID): Boolean {
        access.callerStudents()?.let { mine ->
            if (student in mine) return true
            // Classmates read the thread of their class.
            val scope = access.scope()
            return scope is app.taallam.platform.context.AccessScope.Self && people.currentClasses(mine)[scope.personId] == cls
        }
        access.callerStaffId()?.let { if (it in teachersOf(cls, subject)) return true }
        return access.isOffice() && access.officeSees(people.studentBranches(listOf(student))[student])
    }

    private fun rowMapper() = RowMapper { rs, _ ->
        QuestionRow(
            LessonQuestionDto(
                rs.uuid("id"), rs.uuid("lesson_id"), rs.uuid("subject_id"), rs.uuid("class_section_id"), rs.uuid("student_id"), null,
                false, rs.getString("body"), rs.getString("status"), rs.getTimestamp("created_at").toInstant(), emptyList(),
            ),
            rs.uuid("asked_by"),
        )
    }

    /** Adds answers and names. Students see their own name only; staff and parents see who asked. */
    private fun withAnswers(rows: List<QuestionRow>): List<LessonQuestionDto> {
        if (rows.isEmpty()) return emptyList()
        val answers = jdbc.query(
            "select * from support.lesson_answer where question_id in (${rows.joinToString(",") { "?" }}) order by created_at", { rs, _ ->
                rs.uuid("question_id") to LessonAnswerDto(rs.uuid("id"), rs.uuid("author_id"), null, rs.getString("body"), rs.getTimestamp("created_at").toInstant())
            }, *rows.map { it.q.id }.toTypedArray(),
        ).groupBy({ it.first }, { it.second })
        val askers = rows.map { it.askedBy }
        val names = access.names(askers + answers.values.flatten().map { it.authorId })
        val me = access.me()
        val mine = access.callerStudents()
        val lessons = curriculum.lessons(rows.map { it.q.lessonId }.distinct())
        val studentCaller = access.scope() is app.taallam.platform.context.AccessScope.Self
        return rows.map { (q, asker) ->
            val own = asker == me || (mine != null && q.studentId in mine)
            q.copy(
                askedByName = if (!studentCaller || own) names[asker] else null,
                mine = own,
                lessonTitle = lessons[q.lessonId]?.title,
                answers = answers[q.id].orEmpty().map { it.copy(authorName = names[it.authorId]) },
            )
        }
    }
}

data class FollowUpDto(val dueOn: LocalDate, val doneOn: LocalDate? = null, val note: String? = null)

data class GoalDto(
    val id: UUID? = null,
    val subjectId: UUID? = null,
    val description: LocalizedText,
    val measure: String? = null,
    val status: String = "OPEN",
    val followUps: List<FollowUpDto> = emptyList(),
)

/** Contract schema ImprovementPlan. */
data class ImprovementPlanDto(
    val id: UUID? = null,
    val studentId: UUID,
    val studentName: String? = null,
    val ownerId: UUID? = null,
    val ownerName: String? = null,
    val status: String = "ACTIVE",
    val startsOn: LocalDate,
    val reviewsOn: LocalDate,
    val parentVisible: Boolean = false,
    val goals: List<GoalDto> = emptyList(),
    val version: Long = 0,
    val updatedAt: Instant? = null,
)

/**
 * Individual improvement plans (R10.4): goals per subject with a measure, follow-up dates and a status; an owner who
 * reviews the plan on its review date (reminded by [SupportSweeps]); parents and the student see a plan only when it
 * is marked visible to them, and are told when such a plan is created or changes.
 */
@Service
class ImprovementPlanService(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val access: SupportAccess,
    private val people: PeopleApi,
    private val identity: IdentityApi,
    private val audit: AuditTrail,
) {
    @Transactional(readOnly = true)
    fun list(studentId: UUID?): List<ImprovementPlanDto> {
        val rows = if (studentId != null) {
            jdbc.query("select * from support.improvement_plan where student_id = ? order by starts_on desc", mapper(), studentId)
        } else {
            jdbc.query("select * from support.improvement_plan order by updated_at desc limit 500", mapper())
        }
        return named(rows.filter { canSee(it) })
    }

    @Transactional
    fun create(p: ImprovementPlanDto): ImprovementPlanDto {
        if (access.callerStudents() != null) throw ForbiddenException("staff-only", "Plans are written by staff")
        val branch = people.studentBranches(listOf(p.studentId))[p.studentId] ?: throw NotFoundException("Student", p.studentId)
        if (!coversStudent(p.studentId, branch)) throw NotFoundException("Student", p.studentId)
        val owner = p.ownerId ?: access.me()
        checkOwner(owner)
        val goals = validate(p)
        val id = Ids.newId()
        val now = Timestamp.from(access.now())
        jdbc.update(
            """insert into support.improvement_plan (id, tenant_id, branch_id, student_id, owner_id, status, starts_on, reviews_on, parent_visible, goals, created_at, created_by, updated_at, updated_by)
               values (?, ?, ?, ?, ?, 'ACTIVE', ?, ?, ?, ?::jsonb, ?, ?, ?, ?)""",
            id, access.tenant(), branch, p.studentId, owner, p.startsOn, p.reviewsOn, p.parentVisible, json.writeValueAsString(goals), now, access.me(), now, access.me(),
        )
        audit.record("support.plan.create", "ImprovementPlan", id, null, mapOf("studentId" to p.studentId, "goals" to goals.size, "parentVisible" to p.parentVisible))
        if (p.parentVisible) access.notify(access.studentAndGuardians(p.studentId), "support.plan-updated", emptyMap(), "plan:$id:0", "/support/plans/$id")
        if (owner != access.me()) access.notify(listOf(owner), "support.plan-assigned", emptyMap(), "plan-owner:$id:$owner", "/support/plans/$id")
        return get(id)
    }

    @Transactional
    fun update(id: UUID, p: ImprovementPlanDto, ifMatch: String?): ImprovementPlanDto {
        val current = jdbc.query("select * from support.improvement_plan where id = ?", mapper(), id).firstOrNull()?.takeIf { canSee(it) }
            ?: throw NotFoundException("ImprovementPlan", id)
        Versioning.parse(ifMatch)?.let { if (it != current.version) throw OptimisticLockingFailureException("Plan $id version $it is stale") }
        val branch = people.studentBranches(listOf(current.studentId))[current.studentId]
        if (current.ownerId != access.me() && !access.officeSees(branch)) throw ForbiddenException("not-plan-owner", "Only the plan's owner or the office changes it")
        if (p.studentId != current.studentId) throw DomainException("student-fixed", "A plan stays with its student")
        if (p.status !in setOf("ACTIVE", "COMPLETED", "CANCELLED")) throw DomainException("invalid-status", "Unknown status")
        val owner = p.ownerId ?: current.ownerId!!
        if (owner != current.ownerId) checkOwner(owner)
        val goals = validate(p)
        jdbc.update(
            """update support.improvement_plan set owner_id = ?, status = ?, starts_on = ?, reviews_on = ?, parent_visible = ?, goals = ?::jsonb,
               review_notified_on = case when reviews_on <> ? then null else review_notified_on end,
               version = version + 1, updated_at = ?, updated_by = ? where id = ?""",
            owner, p.status, p.startsOn, p.reviewsOn, p.parentVisible, json.writeValueAsString(goals), p.reviewsOn, Timestamp.from(access.now()), access.me(), id,
        )
        audit.record(
            "support.plan.update", "ImprovementPlan", id,
            mapOf("status" to current.status, "goals" to current.goals.size, "parentVisible" to current.parentVisible),
            mapOf("status" to p.status, "goals" to goals.size, "parentVisible" to p.parentVisible),
        )
        if (p.parentVisible) access.notify(access.studentAndGuardians(current.studentId), "support.plan-updated", emptyMap(), "plan:$id:${current.version + 1}", "/support/plans/$id")
        if (owner != current.ownerId) access.notify(listOf(owner), "support.plan-assigned", emptyMap(), "plan-owner:$id:$owner", "/support/plans/$id")
        return get(id)
    }

    private fun get(id: UUID): ImprovementPlanDto = named(jdbc.query("select * from support.improvement_plan where id = ?", mapper(), id)).single()

    private fun validate(p: ImprovementPlanDto): List<GoalDto> {
        if (p.reviewsOn.isBefore(p.startsOn)) throw DomainException("invalid-dates", "The review date comes after the start")
        if (p.goals.isEmpty()) throw DomainException("goals-required", "Add at least one goal")
        if (p.goals.size > 20) throw DomainException("too-many-goals", "At most 20 goals")
        return p.goals.mapIndexed { i, g ->
            if (g.description.ar.isBlank()) throw DomainException("goal-description-required", "Describe goal ${i + 1}", mapOf("goal" to i))
            if (g.status !in setOf("OPEN", "MET", "NOT_MET")) throw DomainException("invalid-goal-status", "Unknown goal status", mapOf("goal" to i))
            if (g.followUps.size > 50) throw DomainException("too-many-follow-ups", "At most 50 follow-ups per goal", mapOf("goal" to i))
            g.copy(id = g.id ?: Ids.newId(), measure = g.measure?.trim()?.take(500), followUps = g.followUps.map { it.copy(note = it.note?.trim()?.take(1000)) }.sortedBy { it.dueOn })
        }
    }

    private fun checkOwner(owner: UUID) {
        val who = identity.chatIdentities(listOf(owner))[owner] ?: throw NotFoundException("User", owner)
        if (who.roleKeys.none { it in TicketService.STAFF_ROLES }) throw DomainException("owner-not-staff", "The owner must be a staff member")
    }

    /** May a staff caller see or plan for this student? The office by branch, teachers for students they teach. */
    private fun coversStudent(student: UUID, branch: UUID?): Boolean =
        access.officeSees(branch) || access.callerStaffId()?.let { student in access.teacherStudents(it) } == true

    private fun canSee(p: ImprovementPlanDto): Boolean {
        access.callerStudents()?.let { return p.studentId in it && p.parentVisible }
        if (p.ownerId == access.me()) return true
        return coversStudent(p.studentId, people.studentBranches(listOf(p.studentId))[p.studentId])
    }

    private fun mapper() = RowMapper { rs, _ ->
        ImprovementPlanDto(
            rs.uuid("id"), rs.uuid("student_id"), null, rs.uuid("owner_id"), null, rs.getString("status"),
            rs.getObject("starts_on", LocalDate::class.java), rs.getObject("reviews_on", LocalDate::class.java), rs.getBoolean("parent_visible"),
            json.readValue<List<GoalDto>>(rs.getString("goals")), rs.getLong("version"), rs.getTimestamp("updated_at").toInstant(),
        )
    }

    private fun named(rows: List<ImprovementPlanDto>): List<ImprovementPlanDto> {
        val owners = access.names(rows.mapNotNull { it.ownerId })
        val students = people.studentSummaries(rows.map { it.studentId }.distinct()).associateBy { it.id }
        return rows.map { it.copy(ownerName = it.ownerId?.let(owners::get), studentName = students[it.studentId]?.fullName?.ar) }
    }
}
