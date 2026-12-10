package app.taallam.academic.internal

import app.taallam.academic.EnrollmentCounter
import app.taallam.kernel.LocalizedText
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.dbJson
import app.taallam.platform.reporting.Dataset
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
import org.springframework.beans.factory.ObjectProvider
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.namedparam.MapSqlParameterSource
import org.springframework.jdbc.core.namedparam.NamedParameterJdbcTemplate
import org.springframework.stereotype.Component
import tools.jackson.module.kotlin.readValue
import java.util.UUID

/** Classes and subjects in the global search. They open on pages of the school office, so only staff are offered them. */
@Component
class AcademicSearch(jdbc: JdbcTemplate) : SearchProvider {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val types = setOf("CLASS", "SUBJECT")

    override fun search(type: String, q: String, limit: Int): List<SearchHit> {
        val ctx = TaallamContext.require()
        if (ctx.scope is AccessScope.Self || ctx.scope is AccessScope.Children || ctx.scope == AccessScope.None) return emptyList()
        val p = MapSqlParameterSource().addValue("q", q).addValue("limit", limit)
        if (type == "CLASS") {
            if (!Authz.has("academic:class:view")) return emptyList()
            val scope = DataScope.branches()?.let { b -> if (b.isEmpty()) return emptyList(); p.addValue("branches", b); "n.branch_id in (:branches)" } ?: "true"
            val name = SearchSql.name("c.name")
            return named.query(
                """select c.id, c.code, c.name::text cname, n.name::text gname, case when platform.search_text(c.code) = platform.search_text(:q) then 1.0 else 0.7 end score
                   from academic.class_section c join academic.structure_node n on n.id = c.grade_node_id join academic.academic_year y on y.id = c.academic_year_id
                   where c.deleted_at is null and y.status <> 'CLOSED' and $scope
                     and platform.search_vector($name || ' ' || c.code || ' ' || ${SearchSql.name("n.name")}) @@ platform.search_query(:q)
                   order by score desc, c.code, c.id limit :limit""",
                p,
            ) { rs, _ ->
                val id = rs.getObject("id", UUID::class.java)
                SearchHit("CLASS", id, text(rs.getString("cname")).inLocale(ctx.locale), "${rs.getString("code")} · ${text(rs.getString("gname")).inLocale(ctx.locale)}", "/students?classId=$id", rs.getDouble("score"))
            }
        }
        if (!Authz.has("academic:subject:view")) return emptyList()
        return named.query(
            """select id, code, name::text sname, case when platform.search_text(code) = platform.search_text(:q) then 1.0 else 0.7 end score from academic.subject
               where deleted_at is null and platform.search_vector(${SearchSql.name("name")} || ' ' || code) @@ platform.search_query(:q) order by score desc, code limit :limit""",
            p,
        ) { rs, _ ->
            val id = rs.getObject("id", UUID::class.java)
            SearchHit("SUBJECT", id, text(rs.getString("sname")).inLocale(ctx.locale), rs.getString("code"), "/library?subjectId=$id", rs.getDouble("score"))
        }
    }

    private fun text(json: String): LocalizedText = dbJson.readValue(json)
}

/** Classes of the years that are not closed, with how full they are. */
@Component
class ClassesDataset(private val service: AcademicService, private val tenancy: TenancyApi, private val counter: ObjectProvider<EnrollmentCounter>) : Dataset {
    override val key = "classes"
    override val label = LocalizedText("الفصول", "Classes")
    override val permission = "academic:class:view"
    override val fields = listOf(
        field("code", "كود الفصل", "Class code"), field("name", "الفصل", "Class"), field("grade", "الصف", "Grade"), field("branch", "الفرع", "Branch"),
        field("year", "السنة الدراسية", "Academic year"), field("capacity", "السعة", "Capacity", FieldType.NUMBER), field("enrolled", "المقيدون", "Enrolled", FieldType.NUMBER),
        field("free", "الأماكن المتاحة", "Free places", FieldType.NUMBER),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val list = service.listClasses(null, null, null)
        val years = list.map { it.academicYearId }.toSet().associateWith { service.year(it) }
        val grades = list.map { it.gradeNodeId }.toSet().associateWith { service.gradeNode(it) }
        val branches = tenancy.branches().associate { it.id to it.name }
        val open = list.filter { years[it.academicYearId]?.status != YearStatus.CLOSED.name }.take(query.maxRows + 1)
        val enrolled = counter.ifAvailable?.enrolledCounts(open.map { it.id }).orEmpty()
        return open.map { c ->
            val n = enrolled[c.id] ?: 0
            mapOf(
                "code" to c.code, "name" to c.name, "grade" to grades[c.gradeNodeId]?.name, "branch" to branches[grades[c.gradeNodeId]?.branchId],
                "year" to years[c.academicYearId]?.name, "capacity" to c.capacity, "enrolled" to n, "free" to c.capacity?.let { it - n },
            )
        }
    }
}
