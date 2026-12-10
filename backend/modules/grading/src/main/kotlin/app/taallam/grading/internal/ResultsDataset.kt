package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.LocalizedText
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.persistence.dbJson
import app.taallam.platform.reporting.Dataset
import app.taallam.platform.reporting.DatasetField.Companion.codes
import app.taallam.platform.reporting.DatasetQuery
import app.taallam.platform.reporting.FieldType
import app.taallam.platform.reporting.field
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.namedparam.MapSqlParameterSource
import org.springframework.jdbc.core.namedparam.NamedParameterJdbcTemplate
import org.springframework.stereotype.Component
import tools.jackson.module.kotlin.readValue
import java.util.UUID

/** Published results: one row per student, subject and period (an exam, a month, a term or the year). Never a draft mark. */
@Component
class ResultsDataset(jdbc: JdbcTemplate, private val access: GradingAccess, private val people: PeopleApi, private val academic: AcademicApi) : Dataset {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val key = "results"
    override val label = LocalizedText("النتائج المنشورة", "Published results")
    override val permission = "grading:result:view"
    override val dateField = "publishedOn"
    override val fields = listOf(
        field("studentCode", "كود الطالب", "Student code"), field("student", "الطالب", "Student"), field("class", "الفصل", "Class"), field("subject", "المادة", "Subject"),
        field("periodKind", "نوع الفترة", "Period kind", FieldType.ENUM, codes(
            Triple("EXAM", "امتحان", "Exam"), Triple("MONTH", "شهر", "Month"), Triple("TERM", "فصل دراسي", "Term"), Triple("YEAR", "سنة", "Year"))),
        field("period", "الفترة أو الامتحان", "Period or exam"), field("publishedOn", "تاريخ النشر", "Published on", FieldType.DATE),
        field("percent", "النسبة", "Percent", FieldType.PERCENT), field("grade", "التقدير", "Grade"), field("rank", "الترتيب", "Rank", FieldType.NUMBER),
        field("classAverage", "متوسط الفصل", "Class average", FieldType.PERCENT),
        field("outcome", "النتيجة", "Outcome", FieldType.ENUM, codes(
            Triple("PASSED", "ناجح", "Passed"), Triple("FAILED", "راسب", "Failed"), Triple("INCOMPLETE", "غير مكتمل", "Incomplete"))),
        field("failures", "رسوب", "Failures", FieldType.NUMBER),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val p = MapSqlParameterSource().addValue("from", query.from).addValue("to", query.to).addValue("limit", query.maxRows + 1)
        // The same rule as the results screen: learners see themselves from the release day, teachers their groups, offices their branches and subjects.
        val scope = when (access.scope()) {
            AccessScope.Tenant, AccessScope.Platform -> "true"
            AccessScope.None -> return emptyList()
            else -> {
                val learners = access.learnerStudents()
                if (learners != null) {
                    if (learners.isEmpty()) return emptyList()
                    p.addValue("students", learners).addValue("today", access.today())
                    "r.student_id in (:students) and r.visible_from <= :today"
                } else {
                    val mine = access.teacherGroups()
                    val seen = named.jdbcTemplate.query("select distinct class_section_id, subject_id from grading.result") { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getObject(2, UUID::class.java) }
                        .filter { (group, subject) -> if (access.isTeacher()) (group to subject) in mine else access.branchOfGroup(group)?.let { access.officeSees(it, subject) } == true }
                    if (seen.isEmpty()) return emptyList()
                    p.addValue("groups", seen.map { arrayOf<Any>(it.first, it.second) })
                    "(r.class_section_id, r.subject_id) in (:groups)"
                }
            }
        }
        data class Raw(val student: UUID, val group: UUID, val subject: UUID, val period: UUID, val values: Map<String, Any?>)
        val raw = named.query(
            """select r.*, a.title::text exam_title from grading.result r left join grading.assessment a on r.period_kind = 'EXAM' and a.id = r.period_ref
               where r.visible_from between :from and :to and $scope order by r.visible_from, r.class_section_id, r.subject_id, r.class_rank nulls last, r.id limit :limit""",
            p,
        ) { rs, _ ->
            val passed = rs.getObject("passed") as Boolean?
            Raw(
                rs.getObject("student_id", UUID::class.java), rs.getObject("class_section_id", UUID::class.java), rs.getObject("subject_id", UUID::class.java), rs.getObject("period_ref", UUID::class.java),
                mapOf(
                    "periodKind" to rs.getString("period_kind"), "period" to rs.getString("exam_title")?.let { dbJson.readValue<LocalizedText>(it) },
                    "publishedOn" to rs.getDate("visible_from").toLocalDate(), "percent" to rs.getBigDecimal("percent"), "grade" to rs.getString("letter"),
                    "rank" to rs.getObject("class_rank"), "classAverage" to rs.getBigDecimal("class_average"),
                    "outcome" to when { rs.getString("status") == ResultStatus.INCOMPLETE.name -> "INCOMPLETE"; passed == true -> "PASSED"; passed == false -> "FAILED"; else -> null },
                    "failures" to if (passed == false) 1 else 0,
                ),
            )
        }
        val students = people.studentSummaries(raw.map { it.student }.distinct()).associateBy { it.id }
        val classes = academic.classes(raw.map { it.group }.toSet())
        val subjects = academic.subjects(raw.map { it.subject }.toSet())
        val periods = raw.filter { it.values["period"] == null }.map { it.period }.toSet().associateWith { academic.gradingPeriod(it)?.name }
        return raw.map { r ->
            r.values + mapOf(
                "studentCode" to students[r.student]?.studentCode, "student" to students[r.student]?.fullName, "class" to classes[r.group]?.name,
                "subject" to subjects[r.subject]?.name, "period" to (r.values["period"] ?: periods[r.period]),
            )
        }
    }
}
