package app.taallam.university.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.tenancy.InstitutionSeeder
import org.springframework.dao.DuplicateKeyException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.math.BigDecimal
import java.sql.ResultSet
import java.sql.Time
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.time.LocalTime
import java.time.format.DateTimeFormatter
import java.util.UUID

data class CourseDto(
    val id: UUID? = null, val departmentNodeId: UUID, val code: String, val title: LocalizedText, val creditHours: BigDecimal, val prerequisite: JsonNode? = null,
)

data class MeetingDto(val dayOfWeek: Int, val startsAt: String, val endsAt: String)

data class SectionDto(
    val id: UUID? = null, val courseId: UUID, val termId: UUID, val code: String, val instructorId: UUID? = null, val capacity: Int, val enrolled: Int? = null, val waitlisted: Int? = null,
    val roomId: UUID? = null, val meetings: List<MeetingDto> = emptyList(), val courseCode: String? = null, val courseTitle: LocalizedText? = null, val creditHours: BigDecimal? = null,
    val instructorName: LocalizedText? = null, val roomName: LocalizedText? = null,
)

data class WindowDto(val termId: UUID? = null, val opensAt: Instant, val closesAt: Instant, val withdrawUntil: Instant)

internal fun tenant(): UUID = TaallamContext.require().requireTenant()
internal fun user(): UUID = TaallamContext.require().requireUser()
internal fun marks(n: Int) = List(n) { "?" }.joinToString(",")
internal val HM: DateTimeFormatter = DateTimeFormatter.ofPattern("HH:mm")

@Component
class UniversityAccess(private val people: PeopleApi, private val academic: AcademicApi) {
    /** Offices work inside their branches; everyone else may not change the catalogue. */
    fun requireBranch(branchId: UUID) {
        val ok = when (val s = TaallamContext.require().scope) {
            AccessScope.Tenant, AccessScope.Platform -> true
            is AccessScope.Branches -> branchId in s.branchIds
            is AccessScope.Department -> branchId in s.branchIds
            else -> false
        }
        if (!ok) throw NotFoundException("Branch", branchId)
    }

    fun isOffice(): Boolean = when (TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches, is AccessScope.Department -> true
        else -> false
    }

    fun self(): UUID? = (TaallamContext.require().scope as? AccessScope.Self)?.personId
    fun teacher(): UUID? = (TaallamContext.require().scope as? AccessScope.Assignments)?.teacherId

    fun sees(studentId: UUID): Boolean = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> people.studentBranches(listOf(studentId)).isNotEmpty()
        is AccessScope.Branches -> people.studentBranches(listOf(studentId))[studentId] in s.branchIds
        is AccessScope.Department -> people.studentBranches(listOf(studentId))[studentId] in s.branchIds
        is AccessScope.Children -> studentId in s.studentIds
        is AccessScope.Self -> studentId == s.personId
        else -> false
    }

    fun requireStudent(studentId: UUID) { if (!sees(studentId)) throw NotFoundException("Student", studentId) }
    fun departmentBranch(nodeId: UUID): UUID = academic.gradeNode(nodeId)?.branchId ?: throw NotFoundException("StructureNode", nodeId)
}

/** R32.1 catalogue, sections, registration windows and the university's rules. */
@Service
@Transactional
class CatalogService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val academic: AcademicApi, private val people: PeopleApi, private val access: UniversityAccess,
    private val audit: AuditTrail, private val clock: Clock,
) {
    @Transactional(readOnly = true)
    fun rules(): UniversityRules = jdbc.queryForList("select rules::text from university.setting", String::class.java).firstOrNull()?.let { json.readValue<UniversityRules>(it) } ?: UniversityRules()

    fun saveRules(r: UniversityRules): UniversityRules {
        r.validate()
        val before = rules()
        jdbc.update("insert into university.setting (tenant_id, rules) values (?, ?::jsonb) on conflict (tenant_id) do update set rules = excluded.rules", tenant(), json.writeValueAsString(r))
        audit.record("university.rules.update", "UniversitySetting", null, before = mapOf("rules" to json.writeValueAsString(before)), after = mapOf("rules" to json.writeValueAsString(r)))
        return r
    }

    // ── courses

    private fun course(rs: ResultSet) = CourseDto(
        rs.getObject("id", UUID::class.java), rs.getObject("department_node_id", UUID::class.java), rs.getString("code"), json.readValue(rs.getString("title")),
        rs.getBigDecimal("credit_hours"), rs.getString("prerequisite")?.let(json::readTree),
    )

    @Transactional(readOnly = true)
    fun courses(departmentId: UUID?, q: String?): List<CourseDto> {
        val like = q?.trim()?.takeIf { it.isNotEmpty() }?.let { "%" + it.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_") + "%" }
        return jdbc.query(
            """select id, department_node_id, code, title::text, credit_hours, prerequisite::text from university.course
               where (?::uuid is null or department_node_id = ?::uuid) and (?::text is null or code ilike ? or title ->> 'ar' ilike ? or title ->> 'en' ilike ?) order by code limit 1000""",
            { rs, _ -> course(rs) }, departmentId, departmentId, like, like, like, like,
        )
    }

    fun courseById(id: UUID): CourseDto =
        jdbc.query("select id, department_node_id, code, title::text, credit_hours, prerequisite::text from university.course where id = ?", { rs, _ -> course(rs) }, id).firstOrNull() ?: throw NotFoundException("Course", id)

    /** Creates a course, or changes the one with [id]. Prerequisites must name existing courses and never lead back to the course. */
    fun saveCourse(id: UUID?, b: CourseDto): CourseDto {
        val branch = access.departmentBranch(b.departmentNodeId)
        access.requireBranch(branch)
        id?.let { access.requireBranch(jdbc.queryForList("select branch_id from university.course where id = ?", UUID::class.java, it).firstOrNull() ?: throw NotFoundException("Course", it)) }
        val code = b.code.trim().uppercase()
        if (!Regex("^[\\p{L}0-9][\\p{L}0-9 -]{1,19}$").matches(code)) throw DomainException("invalid-code", "A course code is 2-20 letters and digits")
        if (b.title.ar.isBlank()) throw DomainException("title-required", "Enter the course title")
        if (b.creditHours <= BigDecimal.ZERO || b.creditHours > BigDecimal(30)) throw DomainException("invalid-credits", "Credit hours must be above 0 and at most 30")
        val tree = b.prerequisite?.takeIf { !it.isNull && !(it.isObject && it.size() == 0) }
        tree?.let { checkPrerequisite(code, Prerequisite.parse(it, rules())) }
        val now = Timestamp.from(clock.instant())
        val key = id ?: Ids.newId()
        try {
            if (id == null) jdbc.update(
                "insert into university.course (id, tenant_id, department_node_id, branch_id, code, title, credit_hours, prerequisite, created_at, created_by, updated_at) values (?, ?, ?, ?, ?, ?::jsonb, ?, ?::jsonb, ?, ?, ?)",
                key, tenant(), b.departmentNodeId, branch, code, json.writeValueAsString(b.title), b.creditHours, tree?.toString(), now, user(), now,
            ) else jdbc.update(
                "update university.course set department_node_id = ?, branch_id = ?, code = ?, title = ?::jsonb, credit_hours = ?, prerequisite = ?::jsonb, updated_at = ? where id = ?",
                b.departmentNodeId, branch, code, json.writeValueAsString(b.title), b.creditHours, tree?.toString(), now, key,
            )
        } catch (e: DuplicateKeyException) {
            throw ConflictException("duplicate-code", "Course $code already exists")
        }
        audit.record(if (id == null) "university.course.create" else "university.course.update", "Course", key, after = mapOf("code" to code, "creditHours" to b.creditHours, "prerequisite" to tree?.toString()))
        return courseById(key)
    }

    private fun checkPrerequisite(code: String, p: Prerequisite) {
        val all = jdbc.query("select code, prerequisite::text from university.course") { rs, _ -> rs.getString(1) to rs.getString(2) }.toMap()
        p.courses().firstOrNull { it !in all && it != code }?.let { throw DomainException("unknown-course", "There is no course $it") }
        val rules = rules()
        val seen = HashSet<String>()
        val queue = ArrayDeque(p.courses())
        while (queue.isNotEmpty()) {
            val c = queue.removeFirst()
            if (c == code) throw DomainException("prerequisite-cycle", "The prerequisites of $code lead back to it")
            if (seen.add(c)) all[c]?.let { queue += Prerequisite.parse(json.readTree(it), rules).courses() }
        }
    }

    // ── sections

    @Transactional(readOnly = true)
    fun sections(termId: UUID?, courseId: UUID?, ids: Collection<UUID>? = null): List<SectionDto> {
        if (ids != null && ids.isEmpty()) return emptyList()
        val rows = jdbc.query(
            """select s.id, s.course_id, s.term_id, s.code, s.instructor_id, s.capacity, s.room_id, c.code, c.title::text, c.credit_hours,
                      (select count(*) from university.registration r where r.section_id = s.id and r.status in ('REGISTERED', 'COMPLETED')),
                      (select count(*) from university.registration r where r.section_id = s.id and r.status = 'WAITLISTED')
               from university.section s join university.course c on c.id = s.course_id
               where (?::uuid is null or s.term_id = ?::uuid) and (?::uuid is null or s.course_id = ?::uuid) ${if (ids == null) "" else "and s.id in (${marks(ids.size)})"}
               order by c.code, s.code""",
            { rs, _ ->
                SectionDto(
                    rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getString(4), rs.getObject(5, UUID::class.java), rs.getInt(6),
                    rs.getInt(11), rs.getInt(12), rs.getObject(7, UUID::class.java), emptyList(), rs.getString(8), json.readValue(rs.getString(9)), rs.getBigDecimal(10),
                )
            },
            termId, termId, courseId, courseId, *ids.orEmpty().toTypedArray(),
        )
        if (rows.isEmpty()) return rows
        val meetings = jdbc.query(
            "select section_id, day_of_week, starts_at, ends_at from university.section_meeting where section_id in (${marks(rows.size)}) order by day_of_week, starts_at",
            { rs, _ -> rs.getObject(1, UUID::class.java) to MeetingDto(rs.getInt(2), rs.getTime(3).toLocalTime().format(HM), rs.getTime(4).toLocalTime().format(HM)) },
            *rows.map { it.id }.toTypedArray(),
        ).groupBy({ it.first }, { it.second })
        val staff = people.staff(rows.mapNotNull { it.instructorId }.toSet())
        val rooms = academic.rooms(rows.mapNotNull { it.roomId }.toSet())
        return rows.map { it.copy(meetings = meetings[it.id].orEmpty(), instructorName = staff[it.instructorId]?.fullName, roomName = rooms[it.roomId]?.name) }
    }

    fun createSection(b: SectionDto): SectionDto {
        val course = courseById(b.courseId)
        val branch = access.departmentBranch(course.departmentNodeId)
        access.requireBranch(branch)
        academic.term(b.termId) ?: throw NotFoundException("Term", b.termId)
        val code = b.code.trim()
        if (code.isEmpty() || code.length > 20) throw DomainException("invalid-code", "Enter a section code")
        if (b.capacity !in 1..5000) throw DomainException("invalid-capacity", "Capacity must be 1 to 5000")
        b.instructorId?.let { people.staff(listOf(it))[it] ?: throw NotFoundException("Staff", it) }
        val room = b.roomId?.let { academic.rooms(listOf(it))[it] ?: throw NotFoundException("Room", it) }
        if (room?.capacity != null && room.capacity!! < b.capacity) throw DomainException("room-too-small", "The hall holds ${room.capacity}")
        val times = b.meetings.map { m ->
            val (from, to) = runCatching { LocalTime.parse(m.startsAt, HM) to LocalTime.parse(m.endsAt, HM) }.getOrElse { throw DomainException("invalid-time", "Use HH:mm") }
            if (m.dayOfWeek !in 1..7 || !to.isAfter(from)) throw DomainException("invalid-time", "Check the meeting times")
            Triple(m.dayOfWeek, from, to)
        }
        times.forEachIndexed { i, a -> if (times.drop(i + 1).any { overlap(a, it) }) throw DomainException("invalid-time", "Two meetings of the section overlap") }
        // Sections of a term are planned one at a time, so two requests cannot take the same hall at once.
        jdbc.query("select pg_advisory_xact_lock(hashtextextended(?, 0))", { _, _ -> 0 }, "university-term:${b.termId}")
        times.forEach { (day, from, to) ->
            val busy = jdbc.query(
                """select s.room_id = ?::uuid, c.code || ' ' || s.code from university.section_meeting m join university.section s on s.id = m.section_id join university.course c on c.id = s.course_id
                   where s.term_id = ? and m.day_of_week = ? and m.starts_at < ? and m.ends_at > ? and (s.room_id = ?::uuid or s.instructor_id = ?::uuid) limit 1""",
                { rs, _ -> rs.getBoolean(1) to rs.getString(2) }, b.roomId, b.termId, day, Time.valueOf(to), Time.valueOf(from), b.roomId, b.instructorId,
            ).firstOrNull()
            if (busy != null) throw ConflictException(if (busy.first) "room-busy" else "instructor-busy", "${if (busy.first) "The hall" else "The instructor"} is taken by ${busy.second} at that time")
        }
        val id = Ids.newId()
        val now = Timestamp.from(clock.instant())
        try {
            jdbc.update(
                "insert into university.section (id, tenant_id, course_id, term_id, code, instructor_id, capacity, room_id, created_at, created_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                id, tenant(), b.courseId, b.termId, code, b.instructorId, b.capacity, b.roomId, now, user(),
            )
        } catch (e: DuplicateKeyException) {
            throw ConflictException("duplicate-code", "Section $code of ${course.code} already exists in this term")
        }
        times.forEach { (day, from, to) ->
            jdbc.update("insert into university.section_meeting (id, tenant_id, section_id, day_of_week, starts_at, ends_at) values (?, ?, ?, ?, ?, ?)", Ids.newId(), tenant(), id, day, Time.valueOf(from), Time.valueOf(to))
        }
        audit.record("university.section.create", "CourseSection", id, after = mapOf("course" to course.code, "code" to code, "capacity" to b.capacity))
        return sections(null, null, listOf(id)).single()
    }

    private fun overlap(a: Triple<Int, LocalTime, LocalTime>, b: Triple<Int, LocalTime, LocalTime>) = a.first == b.first && a.second < b.third && b.second < a.third

    // ── registration windows

    @Transactional(readOnly = true)
    fun window(termId: UUID): WindowDto? = jdbc.query(
        "select opens_at, closes_at, withdraw_until from university.registration_window where term_id = ?",
        { rs, _ -> WindowDto(termId, rs.getTimestamp(1).toInstant(), rs.getTimestamp(2).toInstant(), rs.getTimestamp(3).toInstant()) }, termId,
    ).firstOrNull()

    fun saveWindow(termId: UUID, b: WindowDto): WindowDto {
        academic.term(termId) ?: throw NotFoundException("Term", termId)
        if (!b.closesAt.isAfter(b.opensAt) || b.withdrawUntil.isBefore(b.closesAt)) throw DomainException("invalid-dates", "The window must open, close, then end withdrawal, in that order")
        jdbc.update(
            """insert into university.registration_window (tenant_id, term_id, opens_at, closes_at, withdraw_until) values (?, ?, ?, ?, ?)
               on conflict (tenant_id, term_id) do update set opens_at = excluded.opens_at, closes_at = excluded.closes_at, withdraw_until = excluded.withdraw_until""",
            tenant(), termId, Timestamp.from(b.opensAt), Timestamp.from(b.closesAt), Timestamp.from(b.withdrawUntil),
        )
        audit.record("university.window.update", "Term", termId, after = mapOf("opensAt" to b.opensAt, "closesAt" to b.closesAt, "withdrawUntil" to b.withdrawUntil))
        return window(termId)!!
    }
}

/** Seeds the grading scale, credit limits and standing rules from the institution template (R33.1). */
@Component
class UniversitySeeder(private val jdbc: JdbcTemplate, private val json: JsonMapper) : InstitutionSeeder {
    override val section = "university"
    override val order = 50

    override fun seed(part: JsonNode, branchId: UUID) {
        val rules = json.treeToValue(part.get("rules"), UniversityRules::class.java).also { it.validate() }
        jdbc.update("insert into university.setting (tenant_id, rules) values (?, ?::jsonb) on conflict do nothing", tenant(), json.writeValueAsString(rules))
    }
}
