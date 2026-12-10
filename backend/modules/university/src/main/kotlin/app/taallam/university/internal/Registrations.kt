package app.taallam.university.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.math.BigDecimal
import java.sql.Timestamp
import java.time.Clock
import java.util.UUID

data class RegisterBody(val sectionId: UUID, val studentId: UUID? = null)
data class GradeEntry(val studentId: UUID, val letter: String)

data class RegistrationDto(
    val id: UUID, val sectionId: UUID, val studentId: UUID, val status: String, val finalLetter: String?, val gpaPoints: BigDecimal?, val termId: UUID, val sectionCode: String,
    val courseCode: String, val courseTitle: LocalizedText, val creditHours: BigDecimal, val studentName: LocalizedText? = null, val studentCode: String? = null, val waitlistPosition: Int? = null,
)

data class StandingDto(
    val studentId: UUID, val termGpa: BigDecimal?, val cumulativeGpa: BigDecimal?, val creditsAttempted: BigDecimal, val creditsEarned: BigDecimal, val standing: String,
    val maxCredits: BigDecimal, val terms: List<TermGpa>,
)

/**
 * R32.1 registration, add/drop, letters and standing. A student's registrations are taken one at a time (credit limit,
 * clashes) and then the section's seats one at a time, always in that order. Waitlisted courses count towards credits and
 * clashes, so a promotion later can never break a rule.
 */
@Service
@Transactional
class RegistrationService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val catalog: CatalogService, private val academic: AcademicApi, private val people: PeopleApi,
    private val access: UniversityAccess, private val notifications: NotificationApi, private val audit: AuditTrail, private val clock: Clock,
) {
    @Transactional(readOnly = true)
    fun list(studentId: UUID?, termId: UUID?, sectionId: UUID?): List<RegistrationDto> {
        if (studentId != null && access.teacher() == null) access.requireStudent(studentId)
        val student = studentId ?: access.self()
        val children = (app.taallam.platform.context.TaallamContext.require().scope as? app.taallam.platform.context.AccessScope.Children)?.studentIds
        if (student == null && sectionId == null && children == null && access.teacher() == null) throw DomainException("filter-required", "Choose a student or a section")
        val rows = query(
            "(?::uuid is null or r.student_id = ?::uuid) and (?::uuid is null or r.term_id = ?::uuid) and (?::uuid is null or r.section_id = ?::uuid) and (?::uuid is null or s.instructor_id = ?::uuid)",
            student, student, termId, termId, sectionId, sectionId, access.teacher(), access.teacher(),
        )
        // A teacher sees their own sections (the query above); offices only students of their branches.
        val branches = if (access.teacher() == null) rows.map { it.studentId }.toSet().filter { access.sees(it) }.toSet() else null
        val visible = if (branches == null) rows else rows.filter { it.studentId in branches }
        val names = people.studentSummaries(visible.map { it.studentId }.distinct()).associateBy { it.id }
        return visible.map { it.copy(studentName = names[it.studentId]?.fullName, studentCode = names[it.studentId]?.studentCode) }
    }

    private fun query(where: String, vararg args: Any?): List<RegistrationDto> = jdbc.query(
        """select r.id, r.section_id, r.student_id, r.status, r.final_letter, r.gpa_points, r.term_id, s.code, c.code, c.title::text, c.credit_hours,
                  case when r.status = 'WAITLISTED' then (select count(*) from university.registration w where w.section_id = r.section_id and w.status = 'WAITLISTED' and (w.registered_at, w.id) <= (r.registered_at, r.id)) end
           from university.registration r join university.section s on s.id = r.section_id join university.course c on c.id = r.course_id where $where order by r.registered_at desc limit 2000""",
        { rs, _ ->
            RegistrationDto(
                rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getString(4), rs.getString(5), rs.getBigDecimal(6),
                rs.getObject(7, UUID::class.java), rs.getString(8), rs.getString(9), json.readValue(rs.getString(10)), rs.getBigDecimal(11), waitlistPosition = rs.getObject(12)?.let { (it as Number).toInt() },
            )
        },
        *args,
    )

    private fun lockStudent(id: UUID) { jdbc.query("select pg_advisory_xact_lock(hashtextextended(?, 0))", { _, _ -> 0 }, "university-student:$id") }

    private fun lockSection(id: UUID): Int =
        jdbc.queryForList("select capacity from university.section where id = ? for update", Int::class.java, id).firstOrNull() ?: throw NotFoundException("CourseSection", id)

    fun register(b: RegisterBody): RegistrationDto {
        val student = b.studentId ?: access.self() ?: throw DomainException("student-required", "Choose the student")
        access.requireStudent(student)
        val section = catalog.sections(null, null, listOf(b.sectionId)).firstOrNull() ?: throw NotFoundException("CourseSection", b.sectionId)
        val now = clock.instant()
        // The registrar can still add a student after the window closes; the student cannot.
        if (!access.isOffice()) {
            val w = catalog.window(section.termId)
            if (w == null || now.isBefore(w.opensAt) || now.isAfter(w.closesAt)) throw DomainException("registration-closed", "Registration for this term is not open")
        }
        lockStudent(student)
        val rules = catalog.rules()
        val mine = query("r.student_id = ?", student)
        if (mine.any { it.courseCode == section.courseCode && it.termId == section.termId && it.status in LIVE }) throw ConflictException("already-registered", "The student already has ${section.courseCode} this term")

        val best = mine.filter { it.status == "COMPLETED" }.groupBy { it.courseCode }.mapValues { (_, a) -> a.maxOf { it.gpaPoints!! } }
        val course = catalog.courseById(section.courseId)
        course.prerequisite?.let { Prerequisite.parse(it, rules) }?.let { p ->
            if (!p.satisfied(best::get)) throw DomainException("prerequisite-unmet", "Prerequisites not met: ${p.missing(best::get).joinToString("، ")}", mapOf("missing" to p.missing(best::get)))
        }

        val standing = standingOf(student, rules)
        if (standing.standing == "SUSPENDED" && !access.isOffice()) throw DomainException("suspended", "Academic standing is suspended. Contact student affairs")
        val term = mine.filter { it.termId == section.termId && it.status in setOf("REGISTERED", "WAITLISTED") }
        val credits = term.sumOf { it.creditHours } + course.creditHours
        val limit = limit(standing.standing, rules)
        if (credits > limit) throw DomainException("credit-limit", "That would be ${credits.stripTrailingZeros().toPlainString()} credit hours; the limit is ${limit.stripTrailingZeros().toPlainString()}", mapOf("limit" to limit))
        val clash = catalog.sections(null, null, term.map { it.sectionId }).firstOrNull { other ->
            other.meetings.any { a -> section.meetings.any { a.dayOfWeek == it.dayOfWeek && a.startsAt < it.endsAt && it.startsAt < a.endsAt } }
        }
        if (clash != null) throw DomainException("time-clash", "The time clashes with ${clash.courseCode}", mapOf("course" to clash.courseCode))

        val capacity = lockSection(section.id!!)
        val taken = jdbc.queryForObject("select count(*) from university.registration where section_id = ? and status in ('REGISTERED', 'COMPLETED')", Int::class.java, section.id)!!
        val status = if (taken < capacity) "REGISTERED" else "WAITLISTED"
        val id = Ids.newId()
        jdbc.update(
            "insert into university.registration (id, tenant_id, section_id, student_id, course_id, term_id, status, registered_at, registered_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            id, tenant(), section.id, student, section.courseId, section.termId, status, Timestamp.from(now), user(),
        )
        audit.record("university.registration.create", "CourseRegistration", id, after = mapOf("studentId" to student, "course" to section.courseCode, "status" to status))
        return query("r.id = ?", id).single()
    }

    /** Within the window the course disappears from the record; after it, until the withdrawal date, it stays as withdrawn. */
    fun drop(id: UUID): RegistrationDto {
        val r = query("r.id = ?", id).firstOrNull()?.takeIf { access.sees(it.studentId) } ?: throw NotFoundException("CourseRegistration", id)
        if (r.status !in setOf("REGISTERED", "WAITLISTED")) throw ConflictException("not-registered", "The course is ${r.status.lowercase()}")
        val now = clock.instant()
        val w = catalog.window(r.termId)
        val status = when {
            r.status == "WAITLISTED" || (w != null && !now.isAfter(w.closesAt)) -> "DROPPED"
            (w != null && !now.isAfter(w.withdrawUntil)) || access.isOffice() -> "WITHDRAWN"
            else -> throw DomainException("drop-closed", "The time to drop or withdraw has passed")
        }
        lockStudent(r.studentId)
        val capacity = lockSection(r.sectionId)
        if (jdbc.update("update university.registration set status = ?, ended_at = ? where id = ? and status in ('REGISTERED', 'WAITLISTED')", status, Timestamp.from(now), id) == 0) throw ConflictException("not-registered", "The registration has changed")
        audit.record("university.registration.drop", "CourseRegistration", id, before = mapOf("status" to r.status), after = mapOf("status" to status))
        promote(r.sectionId, capacity)
        return query("r.id = ?", id).single()
    }

    private fun promote(sectionId: UUID, capacity: Int) {
        val taken = jdbc.queryForObject("select count(*) from university.registration where section_id = ? and status in ('REGISTERED', 'COMPLETED')", Int::class.java, sectionId)!!
        if (taken >= capacity) return
        query("r.section_id = ? and r.status = 'WAITLISTED'", sectionId).reversed().sortedBy { it.waitlistPosition }.take(capacity - taken).forEach { next ->
            jdbc.update("update university.registration set status = 'REGISTERED' where id = ? and status = 'WAITLISTED'", next.id)
            audit.record("university.registration.promote", "CourseRegistration", next.id, after = mapOf("studentId" to next.studentId, "course" to next.courseCode))
            notifications.notify(
                NotificationRequest(
                    listOfNotNull(people.studentUsers(listOf(next.studentId))[next.studentId]), "university.seat-available", NotificationCategory.SCHEDULE,
                    mapOf("course" to next.courseTitle.ar), "university-seat:${next.id}", deepLink = "/university", payload = mapOf("registrationId" to next.id),
                ),
            )
        }
    }

    /** Final letters for a section, by its instructor or the office. Entering one again corrects it; both values stay in the audit log. */
    fun grade(sectionId: UUID, entries: List<GradeEntry>): List<RegistrationDto> {
        val section = catalog.sections(null, null, listOf(sectionId)).firstOrNull() ?: throw NotFoundException("CourseSection", sectionId)
        val teacher = access.teacher()
        if (teacher != null && section.instructorId != teacher) throw NotFoundException("CourseSection", sectionId)
        if (teacher == null) {
            if (!access.isOffice()) throw ForbiddenException("forbidden", "Only the instructor or the office enters grades")
            access.requireBranch(access.departmentBranch(catalog.courseById(section.courseId).departmentNodeId))
        }
        val rules = catalog.rules()
        lockSection(sectionId)
        val roster = query("r.section_id = ? and r.status in ('REGISTERED', 'COMPLETED')", sectionId).associateBy { it.studentId }
        entries.forEach { e ->
            val r = roster[e.studentId] ?: throw DomainException("not-registered", "A student in the list is not registered in this section")
            val points = rules.points(e.letter) ?: throw DomainException("invalid-letter", "Unknown grade ${e.letter}")
            if (r.finalLetter == e.letter) return@forEach
            jdbc.update(
                "update university.registration set status = 'COMPLETED', final_letter = ?, gpa_points = ?, graded_by = ?, graded_at = ? where id = ?", e.letter, points, user(), Timestamp.from(clock.instant()), r.id,
            )
            audit.record("university.grade.enter", "CourseRegistration", r.id, before = mapOf("letter" to r.finalLetter), after = mapOf("letter" to e.letter))
        }
        return list(null, null, sectionId)
    }

    private fun limit(standing: String, rules: UniversityRules) = if (standing in setOf("WARNING", "PROBATION", "SUSPENDED")) rules.probationMaxCredits else rules.maxCredits

    private fun standingOf(studentId: UUID, rules: UniversityRules): StandingResult {
        val done = jdbc.query(
            "select r.course_id, r.term_id, c.credit_hours, r.gpa_points from university.registration r join university.course c on c.id = r.course_id where r.student_id = ? and r.status = 'COMPLETED'",
            { rs, _ -> Attempt(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), 0, rs.getBigDecimal(3), rs.getBigDecimal(4)) }, studentId,
        )
        val order = done.map { it.termId }.distinct().mapNotNull { academic.term(it) }.sortedBy { it.startsOn }.withIndex().associate { it.value.id to it.index }
        return Gpa.standing(done.filter { it.termId in order }.map { it.copy(termIndex = order.getValue(it.termId)) }, rules)
    }

    @Transactional(readOnly = true)
    fun standing(studentId: UUID): StandingDto {
        val teacher = access.teacher()
        val teaches = teacher != null && jdbc.queryForObject(
            "select count(*) from university.registration r join university.section s on s.id = r.section_id where r.student_id = ? and s.instructor_id = ? and r.status in ('REGISTERED', 'COMPLETED')", Int::class.java, studentId, teacher,
        )!! > 0
        if (!teaches) access.requireStudent(studentId)
        val rules = catalog.rules()
        val s = standingOf(studentId, rules)
        return StandingDto(studentId, s.termGpa, s.cumulativeGpa, s.attempted, s.earned, s.standing, limit(s.standing, rules), s.terms)
    }

    companion object { private val LIVE = setOf("REGISTERED", "WAITLISTED", "COMPLETED") }
}
