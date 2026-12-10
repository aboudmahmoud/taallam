package app.taallam.attendance.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.LocalizedText
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.reporting.Dataset
import app.taallam.platform.reporting.DatasetField.Companion.codes
import app.taallam.platform.reporting.DatasetQuery
import app.taallam.platform.reporting.FieldType
import app.taallam.platform.reporting.field
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.namedparam.MapSqlParameterSource
import org.springframework.jdbc.core.namedparam.NamedParameterJdbcTemplate
import org.springframework.stereotype.Component
import java.util.UUID

/** One row per student and session: daily attendance, or each period where a school records periods. */
@Component
class AttendanceDataset(
    jdbc: JdbcTemplate,
    private val people: PeopleApi,
    private val academic: AcademicApi,
    private val curriculum: CurriculumApi,
    private val tenancy: TenancyApi,
    private val service: AttendanceService,
) : Dataset {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val key = "attendance"
    override val label = LocalizedText("الحضور والغياب", "Attendance")
    override val permission = "attendance:record:view"
    override val dateField = "date"
    override val defaultDays = 31L
    override val fields = listOf(
        field("date", "التاريخ", "Date", FieldType.DATE), field("studentCode", "كود الطالب", "Student code"), field("student", "الطالب", "Student"),
        field("class", "الفصل", "Class"), field("branch", "الفرع", "Branch"), field("period", "الحصة", "Period", FieldType.NUMBER), field("subject", "المادة", "Subject"),
        field("status", "الحالة", "Status", FieldType.ENUM, codes(
            Triple("PRESENT", "حاضر", "Present"), Triple("ABSENT", "غائب", "Absent"), Triple("LATE", "متأخر", "Late"),
            Triple("EXCUSED", "غياب بعذر", "Excused"), Triple("EARLY_LEAVE", "انصراف مبكر", "Left early"))),
        field("minutesLate", "دقائق التأخير", "Minutes late", FieldType.NUMBER),
        field("absences", "غياب", "Absences", FieldType.NUMBER), field("presences", "حضور", "Attended", FieldType.NUMBER),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val p = MapSqlParameterSource().addValue("from", query.from).addValue("to", query.to).addValue("limit", query.maxRows + 1)
        val scope = when (val s = TaallamContext.require().scope) {
            AccessScope.Tenant, AccessScope.Platform -> "true"
            is AccessScope.Branches -> s.branchIds.takeIf { it.isNotEmpty() }?.let { p.addValue("ids", it); "s.branch_id in (:ids)" }
            is AccessScope.Department -> s.branchIds.takeIf { it.isNotEmpty() }?.let { p.addValue("ids", it); "s.branch_id in (:ids)" }
            is AccessScope.Assignments -> (curriculum.activeAssignments(service.today(), s.teacherId).mapNotNull { it.classSectionId } + academic.homeroomClasses(s.teacherId)).toSet()
                .takeIf { it.isNotEmpty() }?.let { p.addValue("ids", it); "s.class_section_id in (:ids)" }
            is AccessScope.Children -> s.studentIds.takeIf { it.isNotEmpty() }?.let { p.addValue("ids", it); "r.student_id in (:ids)" }
            is AccessScope.Self -> s.personId?.let { p.addValue("ids", setOf(it)); "r.student_id in (:ids)" }
            AccessScope.None -> null
        } ?: return emptyList()
        data class Raw(val student: UUID, val classId: UUID, val subject: UUID?, val values: Map<String, Any?>)
        val branches = tenancy.branches().associate { it.id to it.name }
        val raw = named.query(
            """select s.on_date, s.branch_id, s.class_section_id, s.period_no, s.subject_id, r.student_id, r.status, r.minutes_late
               from attendance.session s join attendance.record r on r.session_id = s.id and r.deleted_at is null
               where s.deleted_at is null and s.on_date between :from and :to and $scope order by s.on_date, s.class_section_id, s.period_no, r.student_id limit :limit""",
            p,
        ) { rs, _ ->
            val status = rs.getString("status")
            Raw(
                rs.getObject("student_id", UUID::class.java), rs.getObject("class_section_id", UUID::class.java), rs.getObject("subject_id", UUID::class.java),
                mapOf(
                    "date" to rs.getDate("on_date").toLocalDate(), "branch" to branches[rs.getObject("branch_id", UUID::class.java)], "period" to rs.getObject("period_no"),
                    "status" to status, "minutesLate" to rs.getObject("minutes_late"),
                    "absences" to if (status == "ABSENT" || status == "EXCUSED") 1 else 0, "presences" to if (status == "ABSENT" || status == "EXCUSED") 0 else 1,
                ),
            )
        }
        val students = people.studentSummaries(raw.map { it.student }.distinct()).associateBy { it.id }
        val classes = academic.classes(raw.map { it.classId }.toSet())
        val subjects = academic.subjects(raw.mapNotNull { it.subject }.toSet())
        return raw.map { r ->
            r.values + mapOf("studentCode" to students[r.student]?.studentCode, "student" to students[r.student]?.fullName, "class" to classes[r.classId]?.name, "subject" to subjects[r.subject]?.name)
        }
    }
}
