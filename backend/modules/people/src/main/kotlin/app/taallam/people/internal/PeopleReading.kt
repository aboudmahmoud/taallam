package app.taallam.people.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.LocalizedText
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.imports.ImportChecks
import app.taallam.platform.persistence.dbJson
import app.taallam.platform.reporting.Dataset
import app.taallam.platform.reporting.DatasetField.Companion.codes
import app.taallam.platform.reporting.DatasetQuery
import app.taallam.platform.reporting.FieldType
import app.taallam.platform.reporting.field
import app.taallam.platform.search.SearchHit
import app.taallam.platform.search.SearchProvider
import app.taallam.platform.search.SearchSql
import app.taallam.platform.search.inLocale
import app.taallam.platform.security.Authz
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.namedparam.MapSqlParameterSource
import org.springframework.jdbc.core.namedparam.NamedParameterJdbcTemplate
import org.springframework.stereotype.Component
import tools.jackson.module.kotlin.readValue
import java.sql.ResultSet
import java.util.UUID

private fun ResultSet.localized(column: String): LocalizedText = dbJson.readValue(getString(column))
private fun ResultSet.uuid(column: String): UUID? = getObject(column, UUID::class.java)

/** The caller's student scope as a condition on `people.student s` (and `people.enrollment e`, the open enrollment); null when nothing is visible. */
internal fun StudentScope.sql(p: MapSqlParameterSource): String? = when (this) {
    StudentScope.All -> "true"
    StudentScope.Nothing -> null
    is StudentScope.Branches -> if (ids.isEmpty()) null else "s.branch_id in (:scopeBranches)".also { p.addValue("scopeBranches", ids) }
    is StudentScope.Students -> if (ids.isEmpty()) null else "s.id in (:scopeStudents)".also { p.addValue("scopeStudents", ids) }
    is StudentScope.Teaching -> if (classIds.isEmpty() && studentIds.isEmpty()) null else {
        p.addValue("scopeClasses", classIds.ifEmpty { setOf(UUID(0, 0)) })
        p.addValue("scopeStudents", studentIds.ifEmpty { setOf(UUID(0, 0)) })
        "(e.class_section_id in (:scopeClasses) or s.id in (:scopeStudents))"
    }
}

/** Students, guardians and staff in the global search, each within the same scope as its own list. */
@Component
class PeopleSearch(jdbc: JdbcTemplate, private val scopes: StudentScopes, private val academic: AcademicApi) : SearchProvider {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val types = setOf("STUDENT", "GUARDIAN", "STAFF")

    override fun search(type: String, q: String, limit: Int): List<SearchHit> = when (type) {
        "STUDENT" -> if (Authz.has("people:student:view")) students(q, limit) else emptyList()
        "GUARDIAN" -> if (Authz.has("people:guardian:view")) guardians(q, limit) else emptyList()
        else -> if (Authz.has("people:staff:view")) staff(q, limit) else emptyList()
    }

    private fun params(q: String, limit: Int) = MapSqlParameterSource().addValue("q", q).addValue("limit", limit).addValue("phone", ImportChecks.normalizePhone(q))

    private fun score(name: String, code: String) =
        """case when platform.search_text($code) = platform.search_text(:q) then 1.0
                when platform.search_text($name) like platform.search_text(:q) || '%' then 0.9 else 0.6 end"""

    private fun students(q: String, limit: Int): List<SearchHit> {
        val p = params(q, limit)
        val scope = scopes.current().sql(p) ?: return emptyList()
        val name = SearchSql.name("s.full_name")
        data class Found(val id: UUID, val name: LocalizedText, val code: String, val classId: UUID?, val score: Double)
        val found = named.query(
            """select s.id, s.full_name::text full_name, s.student_code, e.class_section_id, ${score(name, "s.student_code")} score
               from people.student s left join people.enrollment e on e.student_id = s.id and e.left_on is null and e.deleted_at is null
               where s.deleted_at is null and platform.search_vector($name || ' ' || s.student_code) @@ platform.search_query(:q) and $scope
               order by score desc, s.full_name->>'ar', s.id limit :limit""",
            p,
        ) { rs, _ -> Found(rs.uuid("id")!!, rs.localized("full_name"), rs.getString("student_code"), rs.uuid("class_section_id"), rs.getDouble("score")) }
        val classes = academic.classes(found.mapNotNull { it.classId }.toSet())
        val locale = TaallamContext.require().locale
        return found.map { f ->
            SearchHit("STUDENT", f.id, f.name.inLocale(locale), listOfNotNull(f.code, classes[f.classId]?.name?.inLocale(locale)).joinToString(" · "), "/students/${f.id}", f.score)
        }
    }

    /** A guardian opens on a child the caller may see. */
    private fun guardians(q: String, limit: Int): List<SearchHit> {
        val p = params(q, limit)
        val scope = scopes.current().sql(p) ?: return emptyList()
        val name = SearchSql.name("g.full_name")
        val locale = TaallamContext.require().locale
        return named.query(
            """select g.id, g.full_name::text full_name, g.phone_e164, child.id child_id, child.full_name::text child_name, ${score(name, "g.phone_e164")} score
               from people.guardian g
               join lateral (
                 select s.id, s.full_name from people.student_guardian sg join people.student s on s.id = sg.student_id and s.deleted_at is null
                 left join people.enrollment e on e.student_id = s.id and e.left_on is null and e.deleted_at is null
                 where sg.guardian_id = g.id and sg.deleted_at is null and $scope order by s.created_at limit 1) child on true
               where g.deleted_at is null and (platform.search_vector($name) @@ platform.search_query(:q) or g.phone_e164 = :phone)
               order by score desc, g.full_name->>'ar', g.id limit :limit""",
            p,
        ) { rs, _ ->
            SearchHit(
                "GUARDIAN", rs.uuid("id")!!, rs.localized("full_name").inLocale(locale),
                "${rs.getString("phone_e164")} · ${rs.localized("child_name").inLocale(locale)}", "/students/${rs.uuid("child_id")}", rs.getDouble("score"),
            )
        }
    }

    private fun staff(q: String, limit: Int): List<SearchHit> {
        val p = params(q, limit)
        val ctx = TaallamContext.require()
        // Person-level scopes are not offices: they find staff through the pages made for them.
        val scope = when (ctx.scope) {
            AccessScope.Tenant, AccessScope.Platform -> "true"
            is AccessScope.Branches, is AccessScope.Department -> DataScope.branches()!!.takeIf { it.isNotEmpty() }?.let { p.addValue("branches", it); "st.branch_id in (:branches)" } ?: return emptyList()
            else -> return emptyList()
        }
        val name = SearchSql.name("st.full_name")
        return named.query(
            """select st.id, st.full_name::text full_name, st.staff_code, st.job_title, ${score(name, "st.staff_code")} score from people.staff st
               where st.deleted_at is null and (platform.search_vector($name || ' ' || st.staff_code) @@ platform.search_query(:q) or st.phone_e164 = :phone) and $scope
               order by score desc, st.full_name->>'ar', st.id limit :limit""",
            p,
        ) { rs, _ ->
            val code = rs.getString("staff_code")
            SearchHit("STAFF", rs.uuid("id")!!, rs.localized("full_name").inLocale(ctx.locale), "$code · ${rs.getString("job_title")}", "/staff?q=$code", rs.getDouble("score"))
        }
    }
}

/** The student register: one row per student, with the current class and the primary guardian. */
@Component
class StudentsDataset(jdbc: JdbcTemplate, private val scopes: StudentScopes, private val academic: AcademicApi, private val tenancy: TenancyApi) : Dataset {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val key = "students"
    override val label = LocalizedText("الطلاب", "Students")
    override val permission = "people:student:view"
    override val fields = listOf(
        field("code", "كود الطالب", "Student code"), field("name", "اسم الطالب", "Student name"),
        field("gender", "النوع", "Gender", FieldType.ENUM, codes(Triple("MALE", "ذكر", "Male"), Triple("FEMALE", "أنثى", "Female"))),
        field("birthDate", "تاريخ الميلاد", "Date of birth", FieldType.DATE),
        field("status", "الحالة", "Status", FieldType.ENUM, codes(
            Triple("APPLICANT", "متقدم", "Applicant"), Triple("ACTIVE", "مقيد", "Active"), Triple("WITHDRAWN", "منسحب", "Withdrawn"),
            Triple("TRANSFERRED", "محوّل", "Transferred"), Triple("GRADUATED", "متخرج", "Graduated"), Triple("ALUMNI", "خريج", "Alumni"))),
        field("branch", "الفرع", "Branch"), field("grade", "الصف", "Grade"), field("class", "الفصل", "Class"),
        field("enrolledOn", "تاريخ القيد", "Enrolled on", FieldType.DATE), field("nationality", "الجنسية", "Nationality"),
        field("guardianName", "ولي الأمر", "Guardian", permission = "people:guardian:view"),
        field("guardianPhone", "هاتف ولي الأمر", "Guardian phone", permission = "people:guardian:view"),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val p = MapSqlParameterSource("limit", query.maxRows + 1)
        val scope = scopes.current().sql(p) ?: return emptyList()
        val branches = tenancy.branches().associate { it.id to it.name }
        val raw = named.query(
            """select s.student_code, s.full_name::text full_name, s.gender, s.birth_date, s.status, s.branch_id, s.nationality, e.class_section_id, e.enrolled_on,
                      g.full_name::text guardian_name, g.phone_e164 guardian_phone
               from people.student s left join people.enrollment e on e.student_id = s.id and e.left_on is null and e.deleted_at is null
               left join lateral (select gg.full_name, gg.phone_e164 from people.student_guardian sg join people.guardian gg on gg.id = sg.guardian_id and gg.deleted_at is null
                 where sg.student_id = s.id and sg.deleted_at is null order by sg.is_primary desc, sg.created_at limit 1) g on true
               where s.deleted_at is null and $scope order by s.student_code limit :limit""",
            p,
        ) { rs, _ ->
            mapOf(
                "code" to rs.getString("student_code"), "name" to rs.localized("full_name"), "gender" to rs.getString("gender"),
                "birthDate" to rs.getDate("birth_date").toLocalDate(), "status" to rs.getString("status"), "branch" to branches[rs.uuid("branch_id")],
                "nationality" to rs.getString("nationality"), "classId" to rs.uuid("class_section_id"), "enrolledOn" to rs.getDate("enrolled_on")?.toLocalDate(),
                "guardianName" to rs.getString("guardian_name")?.let { dbJson.readValue<LocalizedText>(it) }, "guardianPhone" to rs.getString("guardian_phone"),
            )
        }
        val classes = academic.classes(raw.mapNotNull { it["classId"] as UUID? }.toSet())
        val grades = classes.values.map { it.gradeNodeId }.toSet().associateWith { academic.gradeNode(it)?.name }
        return raw.map { r -> classes[r["classId"]].let { c -> r - "classId" + mapOf("class" to c?.name, "grade" to c?.let { grades[it.gradeNodeId] }) } }
    }
}

/** Staff records without pay. */
@Component
class StaffDataset(jdbc: JdbcTemplate, private val tenancy: TenancyApi) : Dataset {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val key = "staff"
    override val label = LocalizedText("الموظفون", "Staff")
    override val permission = "people:staff:view"
    override val fields = listOf(
        field("code", "كود الموظف", "Staff code"), field("name", "الاسم", "Name"), field("jobTitle", "الوظيفة", "Job title"), field("branch", "الفرع", "Branch"),
        field("phone", "الهاتف", "Phone"), field("email", "البريد الإلكتروني", "E-mail"), field("maxWeeklyPeriods", "أقصى حصص أسبوعية", "Max weekly periods", FieldType.NUMBER),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val p = MapSqlParameterSource("limit", query.maxRows + 1)
        val scope = when (TaallamContext.require().scope) {
            AccessScope.Tenant, AccessScope.Platform -> "true"
            is AccessScope.Branches, is AccessScope.Department -> DataScope.branches()!!.takeIf { it.isNotEmpty() }?.let { p.addValue("branches", it); "branch_id in (:branches)" } ?: return emptyList()
            else -> return emptyList()
        }
        val branches = tenancy.branches().associate { it.id to it.name }
        return named.query(
            "select staff_code, full_name::text full_name, job_title, branch_id, phone_e164, email, max_weekly_periods from people.staff where deleted_at is null and $scope order by staff_code limit :limit", p,
        ) { rs, _ ->
            mapOf(
                "code" to rs.getString("staff_code"), "name" to rs.localized("full_name"), "jobTitle" to rs.getString("job_title"), "branch" to branches[rs.uuid("branch_id")],
                "phone" to rs.getString("phone_e164"), "email" to rs.getString("email"), "maxWeeklyPeriods" to rs.getObject("max_weekly_periods"),
            )
        }
    }
}
