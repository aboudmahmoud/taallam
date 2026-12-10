package app.taallam.analytics.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.Authz
import org.apache.poi.ss.usermodel.HorizontalAlignment
import org.apache.poi.xssf.usermodel.XSSFWorkbook
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.io.ByteArrayOutputStream
import java.sql.Date
import java.sql.Timestamp
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

// ── surveys (R28.1): students and parents rate their teachers; only aggregates are ever shown

data class SurveyQuestion(val key: String, val text: LocalizedText)

data class SurveyBody(val title: LocalizedText, val questions: List<SurveyQuestion>, val audience: String, val opensOn: LocalDate, val closesOn: LocalDate)

data class SurveyDto(val id: UUID, val title: LocalizedText, val questions: List<SurveyQuestion>, val audience: String, val opensOn: LocalDate, val closesOn: LocalDate, val responses: Int?)

data class SurveyTeacher(val teacherId: UUID, val name: LocalizedText, val subjects: List<LocalizedText>, val answered: Boolean)

data class SurveyResponseBody(val subjectTeacherId: UUID? = null, val answers: Map<String, Any?>)

@Service
@Transactional
class Surveys(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val calendar: AnalyticsCalendar,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val academic: AcademicApi,
    private val audit: AuditTrail,
) {
    fun create(b: SurveyBody): SurveyDto {
        if (b.audience !in setOf("STUDENT", "PARENT", "BOTH")) throw DomainException("invalid-audience", "Audience is STUDENT, PARENT or BOTH")
        if (b.questions.isEmpty() || b.questions.size > 30) throw DomainException("invalid-questions", "Give between 1 and 30 questions")
        if (b.questions.map { it.key }.toSet().size != b.questions.size || b.questions.any { it.key.isBlank() || it.key.length > 40 }) {
            throw DomainException("invalid-questions", "Question keys are unique, 1–40 characters")
        }
        if (b.closesOn.isBefore(b.opensOn)) throw DomainException("invalid-range", "The survey closes before it opens")
        if (b.title.ar.isBlank()) throw DomainException("title-required", "Give the survey a title")
        val ctx = TaallamContext.require()
        val id = UUID.randomUUID()
        jdbc.update(
            """insert into analytics.survey (id, tenant_id, title, questions, audience, opens_on, closes_on, created_at, created_by)
               values (?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?, ?)""",
            id, ctx.requireTenant(), json.writeValueAsString(b.title), json.writeValueAsString(b.questions), b.audience,
            Date.valueOf(b.opensOn), Date.valueOf(b.closesOn), Timestamp.from(calendar.now()), ctx.requireUser(),
        )
        audit.record("analytics.survey.create", "Survey", id, null, mapOf("audience" to b.audience, "opensOn" to b.opensOn, "closesOn" to b.closesOn))
        return SurveyDto(id, b.title, b.questions, b.audience, b.opensOn, b.closesOn, 0)
    }

    /** Surveys managers see all of (with response counts); students and parents see the open ones meant for them. */
    @Transactional(readOnly = true)
    fun list(): List<SurveyDto> {
        val manager = Authz.has("analytics:teacher:configure")
        val audience = when (TaallamContext.require().scope) {
            is AccessScope.Self -> setOf("STUDENT", "BOTH")
            is AccessScope.Children -> setOf("PARENT", "BOTH")
            else -> setOf("STUDENT", "PARENT", "BOTH")
        }
        val today = calendar.today()
        return jdbc.query(
            """select s.id, s.title::text, s.questions::text, s.audience, s.opens_on, s.closes_on, (select count(*) from analytics.survey_response r where r.survey_id = s.id)
               from analytics.survey s order by s.opens_on desc limit 200""",
            { rs, _ ->
                SurveyDto(
                    rs.getObject(1, UUID::class.java), json.readValue(rs.getString(2), LocalizedText::class.java),
                    json.readValue(rs.getString(3), Array<SurveyQuestion>::class.java).toList(), rs.getString(4),
                    rs.getDate(5).toLocalDate(), rs.getDate(6).toLocalDate(), rs.getInt(7),
                )
            },
        ).filter { manager || (it.audience in audience && !today.isBefore(it.opensOn) && !today.isAfter(it.closesOn)) }
            .map { if (manager) it else it.copy(responses = null) }
    }

    /** The teachers the caller (a student, or a parent for their children) may rate in [surveyId], with what they teach. */
    @Transactional(readOnly = true)
    fun teachers(surveyId: UUID): List<SurveyTeacher> {
        val ctx = TaallamContext.require()
        list().firstOrNull { it.id == surveyId } ?: throw NotFoundException("Survey", surveyId)
        val students = respondentStudents()
        val classes = people.currentClasses(students).values.toSet()
        val today = calendar.today()
        val byTeacher = curriculum.activeAssignments(today).filter { it.classSectionId in classes }.groupBy { it.teacherId }
        val homeroom = classes.mapNotNull { academic.classInfo(it)?.homeroomTeacherId }
        val ids = (byTeacher.keys + homeroom).toSet()
        val staff = people.staff(ids)
        val subjects = academic.subjects(byTeacher.values.flatten().map { it.subjectId }.toSet())
        val answered = jdbc.queryForList(
            "select teacher_id from analytics.survey_response where survey_id = ? and respondent_user_id = ?", UUID::class.java, surveyId, ctx.requireUser(),
        ).toSet()
        return ids.mapNotNull { id ->
            staff[id]?.let { s -> SurveyTeacher(id, s.fullName, byTeacher[id].orEmpty().mapNotNull { subjects[it.subjectId]?.name }.distinct(), id in answered) }
        }.sortedBy { it.name.ar }
    }

    private fun respondentStudents(): Set<UUID> = when (val s = TaallamContext.require().scope) {
        is AccessScope.Self -> setOfNotNull(s.personId)
        is AccessScope.Children -> s.studentIds
        else -> throw DomainException("not-a-respondent", "Only students and parents answer surveys")
    }

    /** One response per respondent, survey and teacher; the teacher must teach the student (or the parent's child). */
    fun respond(surveyId: UUID, b: SurveyResponseBody): UUID {
        val ctx = TaallamContext.require()
        val survey = list().firstOrNull { it.id == surveyId } ?: throw NotFoundException("Survey", surveyId)
        val teacher = b.subjectTeacherId ?: throw DomainException("teacher-required", "Choose the teacher this response is about")
        val students = respondentStudents()
        val today = calendar.today()
        val taught = curriculum.activeAssignments(today, teacher).mapNotNull { it.classSectionId }.toSet() + academic.homeroomClasses(teacher)
        if (people.currentClasses(students).values.none { it in taught }) throw DomainException("teacher-not-yours", "This teacher does not teach you")
        val keys = survey.questions.map { it.key }.toSet()
        val scores = b.answers.filterKeys { it in keys }.mapNotNull { (_, v) -> (v as? Number)?.toDouble() }
        if (b.answers.keys.any { it !in keys }) throw DomainException("unknown-question", "An answer refers to a question that is not in the survey")
        if (scores.isEmpty() || scores.any { it < 1.0 || it > 5.0 }) throw DomainException("invalid-answers", "Rate at least one question from 1 to 5")
        val id = UUID.randomUUID()
        val inserted = jdbc.update(
            """insert into analytics.survey_response (id, tenant_id, survey_id, respondent_user_id, teacher_id, answers, mean_score, created_at)
               values (?, ?, ?, ?, ?, ?::jsonb, ?, ?) on conflict (survey_id, respondent_user_id, teacher_id) do nothing""",
            id, ctx.requireTenant(), surveyId, ctx.requireUser(), teacher, json.writeValueAsString(b.answers.filterKeys { it in keys }),
            Metrics.round2(scores.average()), Timestamp.from(calendar.now()),
        )
        if (inserted == 0) throw DomainException("already-answered", "You have already answered this survey about this teacher")
        return id
    }
}

// ── dashboards (R30)

data class Widget(val key: String, val type: String, val title: LocalizedText, val data: Map<String, Any?>)

data class Dashboard(val kind: String, val generatedAt: Instant, val filter: Map<String, Any?>, val widgets: List<Widget>)

@Service
@Transactional(readOnly = true)
class Dashboards(
    private val platform: org.springframework.beans.factory.ObjectProvider<app.taallam.analytics.PlatformFigures>,
    private val jdbc: JdbcTemplate,
    private val facts: MarkFacts,
    private val access: AnalyticsAccess,
    private val students: StudentAnalytics,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val calendar: AnalyticsCalendar,
    private val tenancy: app.taallam.tenancy.TenancyApi,
) {
    fun build(kind: String, scopeId: UUID?, period: Period): Dashboard {
        val widgets = when (kind) {
            "me" -> me(scopeId, period)
            "class" -> classDashboard(scopeId ?: throw DomainException("scope-required", "Choose the class"), period)
            "grade" -> grade(scopeId ?: throw DomainException("scope-required", "Choose the grade"), period)
            "branch" -> branch(scopeId ?: singleBranch() ?: throw DomainException("scope-required", "Choose the branch"), period)
            "institution" -> institution(period)
            "finance" -> finance(scopeId, period)
            "platform" -> platform.getObject().figures().map { Widget(it.key, "KPI", it.title, mapOf("value" to it.value, "unit" to it.unit)) }
            else -> throw DomainException("unknown-dashboard", "Unknown dashboard $kind")
        }
        return Dashboard(kind, calendar.now(), period.json() + mapOf("scopeId" to scopeId), widgets)
    }

    private fun singleBranch(): UUID? = (access.scope() as? AccessScope.Branches)?.branchIds?.singleOrNull()

    private fun kpi(key: String, ar: String, en: String, value: Any?, unit: String? = null) = Widget(key, "KPI", LocalizedText(ar, en), mapOf("value" to value, "unit" to unit))

    private fun subjectBars(levels: LevelSummary): Widget {
        val subjects = levels.by(By.SUBJECT)
        val names = academic.subjects(subjects.keys)
        val bars = subjects.map { (s, l) ->
            mapOf("label" to names[s]?.name, "refId" to s, "value" to l.average)
        }.sortedBy { (it["label"] as LocalizedText?)?.ar ?: "" }
        return Widget("subject-averages", "BAR", LocalizedText("متوسط المواد", "Subject averages"), mapOf("unit" to "percent", "points" to bars))
    }

    private fun distribution(levels: Levels): Widget {
        val buckets = levels.distribution.map { mapOf("label" to it.first, "value" to it.second) }
        return Widget("distribution", "BAR", LocalizedText("توزيع المستويات", "Level distribution"), mapOf("unit" to "students", "points" to buckets))
    }

    private fun attendanceRate(where: String, vararg args: Any?, period: Period): Double? {
        val (all, present) = jdbc.query(
            """select count(*) filter (where status <> 'EXCUSED'), count(*) filter (where status in ('PRESENT', 'LATE', 'EARLY_LEAVE'))
               from analytics.attendance_fact where on_date between ? and ? and ($where)""",
            { rs, _ -> rs.getInt(1) to rs.getInt(2) }, Date.valueOf(period.from), Date.valueOf(period.to), *args,
        ).first()
        return if (all == 0) null else Metrics.round2(100.0 * present / all)
    }

    private fun attendanceTrend(where: String, vararg args: Any?, period: Period): Widget {
        val points = jdbc.query(
            """select date_trunc('week', on_date)::date w, count(*) filter (where status <> 'EXCUSED'), count(*) filter (where status in ('PRESENT', 'LATE', 'EARLY_LEAVE'))
               from analytics.attendance_fact where on_date between ? and ? and ($where) group by 1 order by 1""",
            { rs, _ -> mapOf("x" to rs.getDate(1).toLocalDate().toString(), "y" to rs.getInt(2).takeIf { it > 0 }?.let { n -> Metrics.round2(100.0 * rs.getInt(3) / n) }) },
            Date.valueOf(period.from), Date.valueOf(period.to), *args,
        )
        return Widget("attendance-trend", "LINE", LocalizedText("الحضور أسبوعيًا", "Weekly attendance"), mapOf("unit" to "percent", "points" to points))
    }

    private fun warningList(studentIds: Set<UUID>?): Widget {
        val list = students.warnings(null, null, true).filter { studentIds == null || it.studentId in studentIds }.take(20)
        return Widget(
            "early-warnings", "LIST", LocalizedText("إنذارات مبكرة مفتوحة", "Open early warnings"),
            mapOf("items" to list.map { mapOf("id" to it.id, "studentId" to it.studentId, "studentName" to it.studentName, "severity" to it.severity, "message" to it.message) }),
        )
    }

    private fun me(scopeId: UUID?, period: Period): List<Widget> = when (val s = access.scope()) {
        is AccessScope.Self, is AccessScope.Children -> {
            val student = scopeId ?: (s as? AccessScope.Self)?.personId ?: (s as AccessScope.Children).studentIds.singleOrNull()
                ?: throw DomainException("scope-required", "Choose the child")
            access.requireStudent(student)
            val perf = students.subjects(student, period)
            val overall = Metrics.mean(perf.subjects.mapNotNull { it.percent })
            val att = attendanceRate("student_id = ?", student, period = period)
            listOf(
                kpi("overall", "المستوى العام", "Overall level", overall, "percent"),
                kpi("attendance", "نسبة الحضور", "Attendance", att, "percent"),
                Widget("subjects", "BAR", LocalizedText("المواد", "Subjects"), mapOf("unit" to "percent", "points" to perf.subjects.map {
                    mapOf("label" to it.subjectName, "refId" to it.subjectId, "value" to it.percent, "compare" to it.classAverage)
                })),
            )
        }
        is AccessScope.Assignments -> {
            val groups = access.teacherGroups(s.teacherId).toList()
            val all = if (groups.isEmpty()) Levels.EMPTY else facts.summarize(period, emptySet(), "m.group_id in (${marks(groups.size)}) and a.teacher_id = ?", *groups.toTypedArray(), s.teacherId).overall
            val classes = access.teacherClasses(s.teacherId).toList()
            listOf(
                kpi("students", "طلابي", "My students", all.students),
                kpi("average", "متوسط فصولي", "My classes' average", all.average, "percent"),
                kpi("attendance", "حضور فصولي", "My classes' attendance",
                    if (classes.isEmpty()) null else attendanceRate("class_section_id in (${marks(classes.size)})", *classes.toTypedArray(), period = period), "percent"),
                distribution(all),
                warningList(null),
            )
        }
        else -> institution(period)
    }

    private fun classDashboard(classId: UUID, period: Period): List<Widget> {
        access.requireClass(classId)
        val levels = facts.summarize(period, setOf(By.SUBJECT), "m.group_id = ?", classId)
        val roster = people.rosters(listOf(classId), calendar.today())[classId].orEmpty().toSet()
        return listOf(
            kpi("students", "عدد الطلاب", "Students", roster.size),
            kpi("average", "متوسط الفصل", "Class average", levels.overall.average, "percent"),
            kpi("pass-rate", "نسبة النجاح", "Pass rate", levels.overall.passRate, "percent"),
            kpi("attendance", "نسبة الحضور", "Attendance", attendanceRate("class_section_id = ?", classId, period = period), "percent"),
            subjectBars(levels),
            distribution(levels.overall),
            attendanceTrend("class_section_id = ?", classId, period = period),
            warningList(roster),
        )
    }

    private fun grade(gradeNodeId: UUID, period: Period): List<Widget> {
        val groups = jdbc.queryForList(
            "select distinct group_id from analytics.assessment_fact where effective_on between ? and ?", UUID::class.java, Date.valueOf(period.from), Date.valueOf(period.to),
        ).filterNotNull()
        val classes = academic.classes(groups).values.filter { it.gradeNodeId == gradeNodeId }
            .filter { c -> access.branchFilter()?.contains(c.branchId) ?: true }
            .filter { c -> access.groupFilter()?.contains(c.id) ?: true }
        if (classes.isEmpty()) return listOf(kpi("classes", "الفصول", "Classes", 0))
        val ids = classes.map { it.id }
        val levels = facts.summarize(period, setOf(By.SUBJECT, By.GROUP), "m.group_id in (${marks(ids.size)})", *ids.toTypedArray())
        val byClass = levels.by(By.GROUP).map { (g, l) ->
            mapOf("label" to classes.first { it.id == g }.code, "refId" to g, "value" to l.average)
        }.sortedBy { it["label"] as String }
        return listOf(
            kpi("classes", "الفصول", "Classes", classes.size),
            kpi("average", "متوسط الصف", "Grade average", levels.overall.average, "percent"),
            kpi("pass-rate", "نسبة النجاح", "Pass rate", levels.overall.passRate, "percent"),
            Widget("class-averages", "BAR", LocalizedText("متوسط الفصول", "Class averages"), mapOf("unit" to "percent", "points" to byClass)),
            subjectBars(levels),
            distribution(levels.overall),
        )
    }

    private fun branch(branchId: UUID, period: Period): List<Widget> {
        val allowed = access.branchFilter()
        val s = access.scope()
        if ((allowed != null && branchId !in allowed) || !(s == AccessScope.Tenant || s == AccessScope.Platform || s is AccessScope.Branches || s is AccessScope.Department)) {
            throw NotFoundException("Branch", branchId)
        }
        val levels = facts.summarize(period, setOf(By.SUBJECT), "a.branch_id = ?", branchId)
        val warned = jdbc.queryForList("select student_id from analytics.early_warning where resolved_at is null", UUID::class.java).filterNotNull()
        val branchOf = people.studentBranches(warned.toSet())
        val open = warned.count { branchOf[it] == branchId }
        return listOf(
            kpi("students", "طلاب لهم نتائج", "Students with results", levels.overall.students),
            kpi("average", "متوسط الفرع", "Branch average", levels.overall.average, "percent"),
            kpi("pass-rate", "نسبة النجاح", "Pass rate", levels.overall.passRate, "percent"),
            kpi("attendance", "نسبة الحضور", "Attendance", attendanceRate("branch_id = ?", branchId, period = period), "percent"),
            kpi("warnings", "إنذارات مفتوحة", "Open warnings", open),
            subjectBars(levels),
            attendanceTrend("branch_id = ?", branchId, period = period),
            distribution(levels.overall),
        )
    }

    private fun institution(period: Period): List<Widget> {
        val s = access.scope()
        if (!(s == AccessScope.Tenant || s == AccessScope.Platform || s is AccessScope.Branches || s is AccessScope.Department)) throw NotFoundException("Dashboard", "institution")
        val branches = access.branchFilter()
        val dims = setOf(By.SUBJECT, By.BRANCH)
        val levels = if (branches == null) facts.summarize(period, dims, "true") else if (branches.isEmpty()) LevelSummary.EMPTY
        else facts.summarize(period, dims, "a.branch_id in (${marks(branches.size)})", *branches.toTypedArray())
        val names = tenancy.branches().associate { it.id to it.name }
        val byBranch = levels.by(By.BRANCH).map { (b, l) ->
            mapOf("label" to (names[b] ?: LocalizedText(b.toString(), b.toString())), "refId" to b, "value" to l.average)
        }
        val attWhere = if (branches == null) "true" else if (branches.isEmpty()) "false" else "branch_id in (${marks(branches.size)})"
        return listOf(
            kpi("students", "طلاب لهم نتائج", "Students with results", levels.overall.students),
            kpi("average", "المتوسط العام", "Overall average", levels.overall.average, "percent"),
            kpi("pass-rate", "نسبة النجاح", "Pass rate", levels.overall.passRate, "percent"),
            kpi("attendance", "نسبة الحضور", "Attendance", attendanceRate(attWhere, *(branches?.toTypedArray() ?: emptyArray()), period = period), "percent"),
            Widget("branch-averages", "BAR", LocalizedText("متوسط الفروع", "Branch averages"), mapOf("unit" to "percent", "points" to byBranch)),
            subjectBars(levels),
            attendanceTrend(attWhere, *(branches?.toTypedArray() ?: emptyArray()), period = period),
        )
    }

    /** Collections in the range: needs the finance report permission on top of dashboards. */
    private fun finance(branchId: UUID?, period: Period): List<Widget> {
        Authz.require("finance:report:view")
        val allowed = access.branchFilter()
        if (branchId != null && allowed != null && branchId !in allowed) throw NotFoundException("Branch", branchId)
        val branches: Set<UUID>? = branchId?.let { setOf(it) } ?: allowed
        val where = if (branches == null) "true" else if (branches.isEmpty()) "false" else "p.branch_id in (${marks(branches.size)})"
        val args = branches?.toTypedArray<Any?>() ?: emptyArray()
        val from = Date.valueOf(period.from)
        val to = Date.valueOf(period.to)
        val collected = jdbc.queryForObject("select coalesce(sum(amount_minor), 0) from analytics.payment_fact p where paid_on between ? and ? and ($where)", Long::class.java, from, to, *args) ?: 0L
        val reversed = jdbc.queryForObject(
            """select coalesce(sum(r.amount_minor), 0) from analytics.payment_reversal_fact r join analytics.payment_fact p on p.tenant_id = r.tenant_id and p.payment_id = r.payment_id
               where r.reversed_on between ? and ? and ($where)""",
            Long::class.java, from, to, *args,
        ) ?: 0L
        val byMethod = jdbc.query(
            "select coalesce(method, 'OTHER'), sum(amount_minor) from analytics.payment_fact p where paid_on between ? and ? and ($where) group by 1 order by 2 desc",
            { rs, _ -> mapOf("label" to rs.getString(1), "value" to rs.getLong(2)) }, from, to, *args,
        )
        val daily = jdbc.query(
            "select paid_on, sum(amount_minor) from analytics.payment_fact p where paid_on between ? and ? and ($where) group by 1 order by 1",
            { rs, _ -> mapOf("x" to rs.getDate(1).toLocalDate().toString(), "y" to rs.getLong(2)) }, from, to, *args,
        )
        val currency = jdbc.query("select currency from analytics.payment_fact limit 1") { rs, _ -> rs.getString(1) }.firstOrNull() ?: "EGP"
        return listOf(
            kpi("collected", "المحصّل", "Collected", collected, "minor:$currency"),
            kpi("reversed", "المردود", "Reversed", reversed, "minor:$currency"),
            kpi("net", "الصافي", "Net", collected - reversed, "minor:$currency"),
            Widget("by-method", "PIE", LocalizedText("حسب طريقة الدفع", "By payment method"), mapOf("unit" to "minor:$currency", "points" to byMethod)),
            Widget("daily", "LINE", LocalizedText("التحصيل اليومي", "Daily collections"), mapOf("unit" to "minor:$currency", "points" to daily)),
        )
    }
}

// ── export (XLSX, PDF)

data class Sheet(val title: String, val headers: List<String>, val rows: List<List<Any?>>)

@Component
class AnalyticsExport(private val documents: DocumentsApi) {
    fun xlsx(sheet: Sheet, english: Boolean): ByteArray = XSSFWorkbook().use { wb ->
        val s = wb.createSheet(sheet.title.replace(Regex("[\\\\/?*\\[\\]:]"), " ").take(31).ifBlank { "Sheet" })
        s.isRightToLeft = !english
        val bold = wb.createFont().apply { this.bold = true }
        val head = wb.createCellStyle().apply { setFont(bold); alignment = HorizontalAlignment.CENTER }
        s.createRow(0).let { r -> sheet.headers.forEachIndexed { i, h -> r.createCell(i).apply { setCellValue(h); cellStyle = head } } }
        sheet.rows.forEachIndexed { ri, data ->
            val r = s.createRow(ri + 1)
            data.forEachIndexed { i, v ->
                val c = r.createCell(i)
                when (v) {
                    null -> c.setBlank()
                    is Number -> c.setCellValue(v.toDouble())
                    else -> c.setCellValue(v.toString())
                }
            }
        }
        sheet.headers.indices.forEach { s.setColumnWidth(it, 22 * 256) }
        ByteArrayOutputStream().also { wb.write(it) }.toByteArray()
    }

    fun pdf(sheet: Sheet, english: Boolean): ByteArray {
        val body = StringBuilder("<h1>").append(Html.esc(sheet.title)).append("</h1><table><thead><tr>")
        sheet.headers.forEach { body.append("<th>").append(Html.esc(it)).append("</th>") }
        body.append("</tr></thead><tbody>")
        sheet.rows.forEach { r -> body.append("<tr>"); r.forEach { body.append("<td>").append(Html.esc(it?.toString() ?: "—")).append("</td>") }; body.append("</tr>") }
        body.append("</tbody></table>")
        val css = "table{width:100%;border-collapse:collapse;font-size:11pt}th,td{border:1px solid #999;padding:4px 6px;text-align:start}th{background:#eee}"
        return documents.renderPdf(documents.page(sheet.title, if (english) "en" else "ar", body.toString(), css))
    }
}
