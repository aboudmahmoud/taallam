package app.taallam.analytics.internal

import app.taallam.academic.AcademicApi
import app.taallam.attendance.AttendanceApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.curriculum.CurriculumCoverage
import app.taallam.kernel.DomainException
import app.taallam.grading.GradingApi
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.sql.Date
import java.sql.ResultSet
import java.sql.Timestamp
import java.time.Duration
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import java.time.temporal.TemporalAdjusters
import java.util.UUID

internal fun marks(n: Int) = List(n) { "?" }.joinToString(",")

/** The period a query covers (contract PeriodFilter): one assessment, a grading period's dates, or a date range. */
data class Period(val kind: String, val assessmentId: UUID?, val from: LocalDate, val to: LocalDate) {
    fun json(): Map<String, Any?> = mapOf(
        "periodKind" to kind, "periodRef" to assessmentId,
        "from" to from.takeIf { assessmentId == null }, "to" to to.takeIf { assessmentId == null },
    )
}

@Component
class Periods(private val academic: AcademicApi, private val calendar: AnalyticsCalendar) {
    /**
     * EXAM: [ref] is an assessment id. MONTH, TERM, YEAR: [ref] is a grading period id (or the term or academic year
     * itself) and its dates apply. RANGE (and
     * no kind): [from]..[to], by default the last 365 days.
     */
    fun resolve(kind: String?, ref: UUID?, from: LocalDate?, to: LocalDate?): Period {
        val k = (kind ?: "RANGE").uppercase()
        return when (k) {
            "EXAM" -> Period(k, ref ?: throw DomainException("period-ref-required", "Choose the assessment"), LocalDate.of(1900, 1, 1), LocalDate.of(9999, 12, 31))
            "MONTH", "TERM", "YEAR" -> {
                val id = ref ?: throw DomainException("period-ref-required", "Choose the grading period")
                // A grading period of any kind; a term or an academic year may be given directly as well.
                academic.gradingPeriod(id)?.let { Period(k, null, it.startsOn, it.endsOn) }
                    ?: academic.term(id)?.takeIf { k == "TERM" }?.let { Period(k, null, it.startsOn, it.endsOn) }
                    ?: academic.year(id)?.takeIf { k == "YEAR" }?.let { Period(k, null, it.startsOn, it.endsOn) }
                    ?: throw NotFoundException("GradingPeriod", id)
            }
            "RANGE" -> {
                val end = to ?: calendar.today()
                val start = from ?: end.minusDays(364)
                if (start.isAfter(end)) throw DomainException("invalid-range", "The start date is after the end date")
                Period(k, null, start, end)
            }
            else -> throw DomainException("invalid-period-kind", "Unknown period kind $kind")
        }
    }
}

/** Who may see which student's, class's and teacher's analytics (docs/02-permission-matrix.md §3). Hidden = 404. */
@Component
class AnalyticsAccess(private val people: PeopleApi, private val curriculum: CurriculumApi, private val academic: AcademicApi, private val calendar: AnalyticsCalendar) {
    fun scope(): AccessScope = TaallamContext.require().scope

    fun teacherClasses(teacherId: UUID): Set<UUID> =
        curriculum.activeAssignments(calendar.today(), teacherId).mapNotNull { it.classSectionId }.toSet() + academic.homeroomClasses(teacherId)

    /** Class sections and elective groups the teacher teaches today. */
    fun teacherGroups(teacherId: UUID): Set<UUID> =
        curriculum.activeAssignments(calendar.today(), teacherId).flatMap { listOfNotNull(it.classSectionId, it.electiveGroupId) }.toSet() + academic.homeroomClasses(teacherId)

    fun canSeeStudent(studentId: UUID): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> true
        is AccessScope.Branches -> people.studentBranches(listOf(studentId))[studentId]?.let { it in s.branchIds } ?: false
        is AccessScope.Department -> people.studentBranches(listOf(studentId))[studentId]?.let { it in s.branchIds } ?: false
        is AccessScope.Assignments -> people.currentClasses(listOf(studentId))[studentId]?.let { it in teacherClasses(s.teacherId) } ?: false
        is AccessScope.Children -> studentId in s.studentIds
        is AccessScope.Self -> studentId == s.personId
        AccessScope.None -> false
    }

    fun requireStudent(studentId: UUID) {
        if (!canSeeStudent(studentId)) throw NotFoundException("Student", studentId)
    }

    /** Students of [ids] the caller may see. */
    fun visibleStudents(ids: Collection<UUID>): Set<UUID> {
        if (ids.isEmpty()) return emptySet()
        return when (val s = scope()) {
            AccessScope.Tenant, AccessScope.Platform -> ids.toSet()
            is AccessScope.Branches -> people.studentBranches(ids).filterValues { it in s.branchIds }.keys
            is AccessScope.Department -> people.studentBranches(ids).filterValues { it in s.branchIds }.keys
            is AccessScope.Assignments -> teacherClasses(s.teacherId).let { mine -> people.currentClasses(ids).filterValues { it in mine }.keys }
            is AccessScope.Children -> ids.filter { it in s.studentIds }.toSet()
            is AccessScope.Self -> ids.filter { it == s.personId }.toSet()
            AccessScope.None -> emptySet()
        }
    }

    fun requireClass(classId: UUID) {
        val cls = academic.classInfo(classId) ?: throw NotFoundException("ClassSection", classId)
        val ok = when (val s = scope()) {
            AccessScope.Tenant, AccessScope.Platform -> true
            is AccessScope.Branches -> cls.branchId in s.branchIds
            is AccessScope.Department -> cls.branchId in s.branchIds
            is AccessScope.Assignments -> classId in teacherClasses(s.teacherId)
            else -> false
        }
        if (!ok) throw NotFoundException("ClassSection", classId)
    }

    /** A teacher's own evaluation, or a teacher in the supervisor's or manager's branches. */
    fun requireTeacher(teacherId: UUID) {
        val staff = people.staff(listOf(teacherId))[teacherId] ?: throw NotFoundException("Staff", teacherId)
        val ok = when (val s = scope()) {
            AccessScope.Tenant, AccessScope.Platform -> true
            is AccessScope.Branches -> staff.branchId in s.branchIds
            is AccessScope.Department -> staff.branchId in s.branchIds
            is AccessScope.Assignments -> s.teacherId == teacherId
            else -> false
        }
        if (!ok) throw NotFoundException("Staff", teacherId)
    }

    /** Branch filter for group queries (null = all); teachers are limited to their groups by [groupFilter]. */
    fun branchFilter(): Set<UUID>? = when (val s = scope()) {
        is AccessScope.Branches -> s.branchIds
        is AccessScope.Department -> s.branchIds
        else -> null
    }

    fun groupFilter(): Set<UUID>? = when (val s = scope()) {
        is AccessScope.Assignments -> teacherGroups(s.teacherId)
        AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches, is AccessScope.Department -> null
        else -> emptySet()
    }

    fun requireSubject(subjectId: UUID) {
        val s = scope()
        if (s is AccessScope.Department && subjectId !in s.subjectIds) throw NotFoundException("Subject", subjectId)
    }
}

/** A counted mark with what it belongs to. */
data class MarkRow(val assessmentId: UUID, val studentId: UUID, val subjectId: UUID, val groupId: UUID, val on: LocalDate, val earned: BigDecimal, val possible: BigDecimal) {
    fun counted() = Metrics.Counted(earned, possible)
}

/** What marks can be broken down by; [column] is over mark_fact m joined to assessment_fact a. */
enum class By(val column: String) { SUBJECT("m.subject_id"), GROUP("m.group_id"), BRANCH("a.branch_id"), ASSESSMENT("m.assessment_id") }

/** The levels of a set of students: how many, their mean, the share who pass, and the ten distribution buckets. */
data class Levels(val students: Int, val average: Double?, val passRate: Double?, val distribution: List<Pair<String, Int>>) {
    companion object {
        val EMPTY = Levels(0, null, null, Metrics.distribution(emptyList()))
    }
}

data class LevelSummary(val overall: Levels, private val parts: Map<By, Map<UUID, Levels>>) {
    fun by(dimension: By): Map<UUID, Levels> = parts[dimension].orEmpty()

    companion object {
        val EMPTY = LevelSummary(Levels.EMPTY, emptyMap())
    }
}

@Component
class MarkFacts(private val jdbc: JdbcTemplate) {
    /**
     * Levels of the students with counted marks matching [where], overall and broken down [by]. The database does the
     * arithmetic (each student's Σ earned / Σ possible, then the mean over students) in one pass, so a whole
     * institution costs a few hundred result rows rather than every mark in memory (AT-9.3).
     */
    fun summarize(period: Period, by: Set<By>, where: String, vararg args: Any?): LevelSummary {
        val dims = by.toList()
        val sets = (listOf("(m.student_id)") + dims.map { "(m.student_id, ${it.column})" }).joinToString(", ")
        val dim = if (dims.isEmpty()) "'ALL'" else "case ${dims.joinToString(" ") { "when grouping(${it.column}) = 0 then '${it.name}'" }} else 'ALL' end"
        val key = if (dims.isEmpty()) "null::uuid" else "coalesce(${dims.joinToString(", ") { it.column }})"
        val buckets = (0..9).joinToString(", ") { "count(*) filter (where least(floor(pct / 10), 9) = $it)" }
        val parts = HashMap<By, MutableMap<UUID, Levels>>()
        var overall = Levels.EMPTY
        jdbc.query(
            """with level as (
                 select $dim dim, $key ref, round(100 * sum(m.earned) / nullif(sum(m.possible), 0), 2) pct
                 from analytics.mark_fact m join analytics.assessment_fact a on a.tenant_id = m.tenant_id and a.assessment_id = m.assessment_id
                 where m.counted and (?::uuid is null or m.assessment_id = ?::uuid) and m.effective_on between ? and ? and ($where)
                 group by grouping sets ($sets))
               select dim, ref, count(*), sum(pct), count(*) filter (where pct >= ?), $buckets from level where pct is not null group by dim, ref""",
            { rs ->
                val n = rs.getInt(3)
                val labels = Metrics.distribution(emptyList())
                val levels = Levels(
                    n, Metrics.round2(rs.getDouble(4) / n), Metrics.round2(100.0 * rs.getInt(5) / n), labels.mapIndexed { i, (label, _) -> label to rs.getInt(6 + i) },
                )
                val ref = rs.getObject(2, UUID::class.java)
                if (rs.getString(1) == "ALL") overall = levels
                else if (ref != null) parts.getOrPut(By.valueOf(rs.getString(1))) { HashMap() }[ref] = levels
            },
            period.assessmentId, period.assessmentId, Date.valueOf(period.from), Date.valueOf(period.to), *args, Metrics.PASS_PERCENT,
        )
        return LevelSummary(overall, parts)
    }

    /** Counted marks matching [where] (over mark_fact m joined to assessment_fact a) inside [period]. */
    fun load(period: Period, where: String, vararg args: Any?): List<MarkRow> = jdbc.query(
        """select m.assessment_id, m.student_id, m.subject_id, m.group_id, m.effective_on, m.earned, m.possible
           from analytics.mark_fact m join analytics.assessment_fact a on a.tenant_id = m.tenant_id and a.assessment_id = m.assessment_id
           where m.counted and (?::uuid is null or m.assessment_id = ?::uuid) and m.effective_on between ? and ? and ($where)
           order by m.effective_on, m.assessment_id""",
        { rs, _ -> row(rs) },
        period.assessmentId, period.assessmentId, Date.valueOf(period.from), Date.valueOf(period.to), *args,
    )

    private fun row(rs: ResultSet) = MarkRow(
        rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getObject(4, UUID::class.java),
        rs.getDate(5).toLocalDate(), rs.getBigDecimal(6), rs.getBigDecimal(7),
    )

    companion object {
        /** Per-student level over [rows]. */
        fun perStudent(rows: Collection<MarkRow>): Map<UUID, Double> =
            rows.groupBy { it.studentId }.mapNotNull { (s, r) -> Metrics.percent(r.map(MarkRow::counted))?.let { s to it } }.toMap()
    }
}

data class SeriesPoint(val x: String, val y: Double?, val refId: UUID? = null)

data class SubjectPerformance(
    val subjectId: UUID, val subjectName: LocalizedText?, val percent: Double?, val classAverage: Double?, val letter: String?,
    val trend: List<SeriesPoint>, val classAverageTrend: List<SeriesPoint>, val direction: String,
)

data class StudentPerformance(val studentId: UUID, val filter: Map<String, Any?>, val subjects: List<SubjectPerformance>)

data class MasteryRow(val level: String, val refId: UUID, val label: LocalizedText?, val percent: Double?, val itemsAttempted: Int, val classPercent: Double?, val classification: String)

data class EngagementBucket(
    val bucket: LocalDate, val attendanceRate: Double?, val homeworkRate: Double?, val examParticipation: Double?,
    /** Published items of the bucket the student opened, and class days on which they used the app. */
    val contentViews: Int, val appActiveDays: Int, val score: Double?,
)

data class EngagementSeries(val score: Double?, val components: Map<String, Double?>, val series: List<EngagementBucket>)

data class EarlyWarningDto(
    val id: UUID, val studentId: UUID, val studentName: LocalizedText?, val ruleKey: String, val severity: String, val subjectId: UUID?,
    val message: LocalizedText, val evidence: Map<String, Any?>, val raisedAt: java.time.Instant, val resolvedAt: java.time.Instant?,
)

/** M27: a student's levels, mastery, engagement and early warnings. */
@Service
@Transactional(readOnly = true)
class StudentAnalytics(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val facts: MarkFacts,
    private val access: AnalyticsAccess,
    private val academic: AcademicApi,
    private val curriculum: CurriculumApi,
    private val people: PeopleApi,
    private val calendar: AnalyticsCalendar,
    private val grading: GradingApi,
) {
    fun subjects(studentId: UUID, period: Period): StudentPerformance {
        access.requireStudent(studentId)
        val mine = facts.load(period, "m.student_id = ?", studentId)
        if (mine.isEmpty()) return StudentPerformance(studentId, period.json(), emptyList())
        val groups = mine.map { it.groupId }.toSet().toList()
        val subjects = mine.map { it.subjectId }.toSet().toList()
        val peers = facts.load(period, "m.group_id in (${marks(groups.size)}) and m.subject_id in (${marks(subjects.size)})", *groups.toTypedArray(), *subjects.toTypedArray())
        val names = academic.subjects(subjects)
        val percents = mine.groupBy { it.subjectId }.mapNotNull { (s, r) -> Metrics.percent(r.map(MarkRow::counted))?.let { s to it } }.toMap()
        val letters = grading.letters(studentId, percents)
        val rows = mine.groupBy { it.subjectId }.map { (subject, rows) ->
            val myGroups = rows.map { it.groupId }.toSet()
            val classRows = peers.filter { it.subjectId == subject && it.groupId in myGroups }
            val trend = rows.groupBy { it.assessmentId }.map { (a, r) -> SeriesPoint(r.first().on.toString(), Metrics.percent(r.map(MarkRow::counted)), a) }
            val classTrend = trend.map { p ->
                SeriesPoint(p.x, Metrics.mean(MarkFacts.perStudent(classRows.filter { it.assessmentId == p.refId }).values), p.refId)
            }
            SubjectPerformance(
                subject, names[subject]?.name, percents[subject], Metrics.mean(MarkFacts.perStudent(classRows).values), letters[subject],
                trend, classTrend, Metrics.direction(trend.mapNotNull { it.y }),
            )
        }.sortedBy { it.subjectName?.ar ?: "" }
        return StudentPerformance(studentId, period.json(), rows)
    }

    private data class Item(val student: UUID, val unit: UUID?, val lesson: UUID?, val objective: UUID?, val earned: BigDecimal, val possible: BigDecimal)

    private fun items(period: Period, subjectId: UUID?, students: Collection<UUID>): List<Item> {
        if (students.isEmpty()) return emptyList()
        val list = students.toList()
        return jdbc.query(
            """select student_id, unit_id, lesson_id, objective_id, earned, possible from analytics.item_fact
               where student_id in (${marks(list.size)}) and (?::uuid is null or subject_id = ?::uuid)
                 and (?::uuid is null or assessment_id = ?::uuid) and graded_on between ? and ?""",
            { rs, _ ->
                Item(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getObject(4, UUID::class.java), rs.getBigDecimal(5), rs.getBigDecimal(6))
            },
            *list.toTypedArray(), subjectId, subjectId, period.assessmentId, period.assessmentId, Date.valueOf(period.from), Date.valueOf(period.to),
        )
    }

    fun mastery(studentId: UUID, subjectId: UUID?, period: Period): List<MasteryRow> {
        access.requireStudent(studentId)
        val mine = items(period, subjectId, listOf(studentId))
        if (mine.isEmpty()) return emptyList()
        val classId = people.currentClasses(listOf(studentId))[studentId]
        val classmates = classId?.let { people.rosters(listOf(it), calendar.today())[it] }.orEmpty().toSet() - studentId
        val classItems = items(period, subjectId, classmates) + mine
        val units = curriculum.units(mine.mapNotNull { it.unit })
        val lessons = curriculum.lessons(mine.mapNotNull { it.lesson })
        val objectives = curriculum.objectives(mine.mapNotNull { it.objective })
        fun rows(level: String, key: (Item) -> UUID?, label: (UUID) -> LocalizedText?): List<MasteryRow> =
            mine.filter { key(it) != null }.groupBy { key(it)!! }.map { (ref, r) ->
                val pct = Metrics.percent(r.map { Metrics.Counted(it.earned, it.possible) })
                val cls = Metrics.percent(classItems.filter { key(it) == ref }.map { Metrics.Counted(it.earned, it.possible) })
                MasteryRow(level, ref, label(ref), pct, r.size, cls, Metrics.classification(pct, r.size))
            }.sortedBy { it.percent ?: 101.0 }
        return rows("UNIT", { it.unit }) { units[it]?.title } +
            rows("LESSON", { it.lesson }) { lessons[it]?.title } +
            rows("OBJECTIVE", { it.objective }) { objectives[it]?.text }
    }

    fun engagement(studentId: UUID, from: LocalDate?, to: LocalDate?, bucket: String?): EngagementSeries {
        access.requireStudent(studentId)
        val end = to ?: calendar.today()
        val start = from ?: end.minusDays(89)
        if (start.isAfter(end)) throw DomainException("invalid-range", "The start date is after the end date")
        val unit = (bucket ?: "WEEK").uppercase()
        if (unit !in setOf("DAY", "WEEK", "MONTH")) throw DomainException("invalid-bucket", "Bucket must be DAY, WEEK or MONTH")
        if (ChronoUnit.DAYS.between(start, end) > 731) throw DomainException("range-too-long", "At most two years")
        fun bucketOf(d: LocalDate): LocalDate = when (unit) {
            "DAY" -> d
            "WEEK" -> d.minusDays(((d.dayOfWeek.value - 6 + 7) % 7).toLong()) // weeks start on Saturday
            else -> d.with(TemporalAdjusters.firstDayOfMonth())
        }
        val att = jdbc.query(
            "select on_date, status from analytics.attendance_fact where student_id = ? and on_date between ? and ?",
            { rs, _ -> rs.getDate(1).toLocalDate() to rs.getString(2) }, studentId, Date.valueOf(start), Date.valueOf(end),
        ).filter { it.second != "EXCUSED" }
        val zone = calendar.zone()
        val hw = jdbc.query(
            "select due_at, submitted_at is not null from analytics.homework_fact where student_id = ? and due_at >= ? and due_at < ?",
            { rs, _ -> rs.getTimestamp(1).toInstant().atZone(zone).toLocalDate() to rs.getBoolean(2) },
            studentId, Timestamp.from(start.atStartOfDay(zone).toInstant()), Timestamp.from(end.plusDays(1).atStartOfDay(zone).toInstant()),
        ).filter { !it.first.isAfter(calendar.today()) }
        val exams = jdbc.query(
            """select effective_on, coalesce(special, '') <> 'ABS' from analytics.mark_fact where student_id = ? and counted and effective_on between ? and ?""",
            { rs, _ -> rs.getDate(1).toLocalDate() to rs.getBoolean(2) }, studentId, Date.valueOf(start), Date.valueOf(end),
        )
        // Reading and app use are measured from the student's own first day in the app. Someone who never signed in
        // (a nursery child, a family without a phone) is not measured, which is not the same as scoring zero.
        val firstUse = jdbc.query("select min(on_date) from analytics.app_usage_fact where student_id = ?", { rs, _ -> rs.getDate(1)?.toLocalDate() }, studentId).firstOrNull()
        val content = if (firstUse == null) emptyList() else people.currentClasses(listOf(studentId))[studentId]?.let { cls ->
            jdbc.query(
                """select c.published_on, v.student_id is not null from analytics.content_fact c
                   left join analytics.content_view_fact v on v.tenant_id = c.tenant_id and v.content_id = c.content_id and v.student_id = ?
                   where c.class_section_id = ? and c.published_on between ? and ?""",
                { rs, _ -> rs.getDate(1).toLocalDate() to rs.getBoolean(2) },
                studentId, cls, Date.valueOf(maxOf(start, firstUse)), Date.valueOf(minOf(end, calendar.today())),
            )
        }.orEmpty()
        val usedOn = jdbc.query(
            "select on_date from analytics.app_usage_fact where student_id = ? and on_date between ? and ?",
            { rs, _ -> rs.getDate(1).toLocalDate() }, studentId, Date.valueOf(start), Date.valueOf(end),
        ).toSet()
        // App use is judged on class days: using it on a day off is neither expected nor counted.
        val usage = if (firstUse == null) emptyList() else att.map { it.first }.distinct().filter { !it.isBefore(firstUse) }.map { it to (it in usedOn) }
        val attended = att.map { it.first to (it.second in setOf("PRESENT", "LATE", "EARLY_LEAVE")) }
        fun measure(keep: (LocalDate) -> Boolean): Metrics.Engagement {
            fun share(rows: List<Pair<LocalDate, Boolean>>) = Metrics.Share.of(rows.filter { keep(it.first) }.map { it.second }).rate
            return Metrics.Engagement(share(attended), share(hw), share(exams), share(content), share(usage))
        }
        val buckets = generateSequence(bucketOf(start)) { d -> when (unit) { "DAY" -> d.plusDays(1); "WEEK" -> d.plusWeeks(1); else -> d.plusMonths(1) } }
            .takeWhile { !it.isAfter(end) }.toList()
        val series = buckets.map { b ->
            val e = measure { bucketOf(it) == b }
            EngagementBucket(
                b, e.attendance, e.homework, e.exams, content.count { it.second && bucketOf(it.first) == b }, usage.count { it.second && bucketOf(it.first) == b }, e.score,
            )
        }
        val all = measure { true }
        return EngagementSeries(
            all.score,
            mapOf("attendance" to all.attendance, "homework" to all.homework, "exams" to all.exams, "contentViews" to all.contentViews, "appUsage" to all.appUsage),
            series,
        )
    }

    /** Early warnings are for staff, who decide how to follow up; students and families get an empty list. */
    fun warnings(classId: UUID?, studentId: UUID?, open: Boolean): List<EarlyWarningDto> {
        if (access.scope().let { it is AccessScope.Self || it is AccessScope.Children }) {
            studentId?.let(access::requireStudent)
            return emptyList()
        }
        val students: Set<UUID>? = when {
            studentId != null -> { access.requireStudent(studentId); setOf(studentId) }
            classId != null -> { access.requireClass(classId); people.rosters(listOf(classId), calendar.today())[classId].orEmpty().toSet() }
            else -> null
        }
        if (students != null && students.isEmpty()) return emptyList()
        val filter = students?.toList()
        val rows = jdbc.query(
            """select id, student_id, rule_key, severity, subject_id, message::text, evidence::text, raised_at, resolved_at from analytics.early_warning
               where (? = false or resolved_at is null) ${if (filter != null) "and student_id in (${marks(filter.size)})" else ""}
               order by case severity when 'CRITICAL' then 0 when 'WARNING' then 1 else 2 end, raised_at desc limit 1000""",
            { rs, _ ->
                EarlyWarningDto(
                    rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), null, rs.getString(3), rs.getString(4), rs.getObject(5, UUID::class.java),
                    json.readValue(rs.getString(6), LocalizedText::class.java), json.readValue(rs.getString(7), Map::class.java).mapKeys { it.key.toString() },
                    rs.getTimestamp(8).toInstant(), rs.getTimestamp(9)?.toInstant(),
                )
            },
            open, *(filter?.toTypedArray() ?: emptyArray()),
        )
        val visible = if (students != null) students else access.visibleStudents(rows.map { it.studentId }.toSet())
        val shown = rows.filter { it.studentId in visible }
        val names = people.studentSummaries(shown.map { it.studentId }.distinct()).associate { it.id to it.fullName }
        return shown.map { it.copy(studentName = names[it.studentId]) }
    }
}

// ── M28 teacher evaluation

data class TeacherWeights(
    val results: Double, val resultsTrend: Double, val coverage: Double, val punctuality: Double,
    val gradingTurnaround: Double, val surveys: Double, val observations: Double,
) {
    fun asMap() = mapOf(
        "results" to results, "resultsTrend" to resultsTrend, "coverage" to coverage, "punctuality" to punctuality,
        "gradingTurnaround" to gradingTurnaround, "surveys" to surveys, "observations" to observations,
    )

    companion object {
        val DEFAULT = TeacherWeights(30.0, 10.0, 15.0, 15.0, 10.0, 10.0, 10.0)
    }
}

data class EvaluationComponent(val key: String, val score: Double?, val raw: Double?, val unit: String, val count: Int)

data class TeacherEvaluation(
    val teacherId: UUID, val teacherName: LocalizedText?, val filter: Map<String, Any?>, val composite: Double?, val weights: TeacherWeights,
    val components: List<EvaluationComponent>, val trend: List<SeriesPoint>,
)

data class ObservationBody(
    val teacherId: UUID, val classSectionId: UUID? = null, val subjectId: UUID? = null, val observedOn: LocalDate,
    val formId: UUID? = null, val scores: Map<String, Double>, val notes: String? = null, val sharedWithTeacher: Boolean = true,
)

@Service
@Transactional
class TeacherEvaluations(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val facts: MarkFacts,
    private val access: AnalyticsAccess,
    private val coverage: CurriculumCoverage,
    private val attendance: AttendanceApi,
    private val people: PeopleApi,
    private val audit: AuditTrail,
    private val calendar: AnalyticsCalendar,
) {
    /** Surveys are shown only from this many responses, so no single student or parent can be singled out. */
    val minimumResponses = 5

    @Transactional(readOnly = true)
    fun weights(): TeacherWeights = jdbc.query(
        "select results, results_trend, coverage, punctuality, grading_turnaround, surveys, observations from analytics.teacher_weights",
        { rs, _ -> TeacherWeights(rs.getDouble(1), rs.getDouble(2), rs.getDouble(3), rs.getDouble(4), rs.getDouble(5), rs.getDouble(6), rs.getDouble(7)) },
    ).firstOrNull() ?: TeacherWeights.DEFAULT

    fun putWeights(w: TeacherWeights): TeacherWeights {
        val values = w.asMap().values
        if (values.any { it < 0.0 || it > 100.0 || it.isNaN() }) throw DomainException("invalid-weights", "Each weight is between 0 and 100")
        if (Math.abs(values.sum() - 100.0) > 0.01) throw DomainException("weights-must-total-100", "The weights must add up to 100")
        val before = weights()
        val ctx = TaallamContext.require()
        jdbc.update(
            """insert into analytics.teacher_weights (tenant_id, results, results_trend, coverage, punctuality, grading_turnaround, surveys, observations, updated_at, updated_by)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id) do update set results = excluded.results, results_trend = excluded.results_trend, coverage = excluded.coverage,
                   punctuality = excluded.punctuality, grading_turnaround = excluded.grading_turnaround, surveys = excluded.surveys,
                   observations = excluded.observations, updated_at = excluded.updated_at, updated_by = excluded.updated_by,
                   version = analytics.teacher_weights.version + 1""",
            ctx.requireTenant(), w.results, w.resultsTrend, w.coverage, w.punctuality, w.gradingTurnaround, w.surveys, w.observations,
            Timestamp.from(calendar.now()), ctx.userId,
        )
        audit.record("analytics.teacher-weights.update", "TeacherEvaluationWeights", ctx.requireTenant(), before.asMap(), w.asMap())
        return w
    }

    fun observe(b: ObservationBody): UUID {
        if (b.scores.isEmpty() || b.scores.size > 50) throw DomainException("invalid-scores", "Give between 1 and 50 scores")
        if (b.scores.values.any { it < 1.0 || it > 5.0 || it.isNaN() }) throw DomainException("invalid-scores", "Each score is between 1 and 5")
        if (b.observedOn.isAfter(calendar.today())) throw DomainException("observed-in-future", "The observation date is in the future")
        access.requireTeacher(b.teacherId)
        val ctx = TaallamContext.require()
        val id = UUID.randomUUID()
        jdbc.update(
            """insert into analytics.observation (id, tenant_id, teacher_id, observer_id, class_section_id, subject_id, observed_on, form_id, scores, mean_score,
                   notes, shared_with_teacher, created_at) values (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?)""",
            id, ctx.requireTenant(), b.teacherId, ctx.requireUser(), b.classSectionId, b.subjectId, Date.valueOf(b.observedOn), b.formId,
            json.writeValueAsString(b.scores), Metrics.round2(b.scores.values.average()), b.notes?.trim()?.take(4000), b.sharedWithTeacher, Timestamp.from(calendar.now()),
        )
        audit.record("analytics.observation.create", "ClassroomObservation", id, null, mapOf("teacherId" to b.teacherId, "observedOn" to b.observedOn))
        return id
    }

    @Transactional(readOnly = true)
    fun evaluate(teacherId: UUID, period: Period): TeacherEvaluation {
        access.requireTeacher(teacherId)
        if (period.assessmentId != null) throw DomainException("period-kind-unsupported", "Teacher evaluation covers a date range, not one exam")
        val weights = weights()
        val days = ChronoUnit.DAYS.between(period.from, period.to) + 1
        val results = classResults(teacherId, period.from, period.to)
        val earlier = classResults(teacherId, period.from.minusDays(days), period.from.minusDays(1))
        val resultsScore = Metrics.mean(results.values)
        val delta = if (resultsScore != null && earlier.isNotEmpty()) Metrics.round2(resultsScore - Metrics.mean(earlier.values)!!) else null
        val cov = coverage.coverageOf(teacherId, minOf(period.to, calendar.today())).filter { it.plannedToDate > 0 }
        val coverageRaw = if (cov.isEmpty()) null else Metrics.round2(cov.sumOf { 100.0 * minOf(it.taughtToDate, it.plannedToDate) / it.plannedToDate } / cov.size)
        val staffDays = attendance.staffStatusCounts(teacherId, period.from, period.to)
        val absent = staffDays["ABSENT"] ?: 0
        val present = staffDays["PRESENT"] ?: 0
        val late = staffDays["LATE"] ?: 0
        val turnaround = turnaroundHours(teacherId, period.from, period.to)
        val (surveyMean, surveyN) = means("select avg(mean_score), count(*) from analytics.survey_response where teacher_id = ? and created_at >= ? and created_at < ?", teacherId, period)
        val (obsMean, obsN) = means("select avg(mean_score), count(*) from analytics.observation where teacher_id = ? and observed_on >= ?::date and observed_on < ?::date", teacherId, period)
        val surveysShown = surveyN >= minimumResponses
        val components = listOf(
            EvaluationComponent("results", resultsScore, resultsScore, "percent", results.size),
            EvaluationComponent("resultsTrend", delta?.let(Metrics::trendScore), delta, "points", earlier.size),
            EvaluationComponent("coverage", coverageRaw, coverageRaw, "percent", cov.size),
            EvaluationComponent("punctuality", Metrics.punctualityScore(present, late, absent), (present + late + absent).toDouble().takeIf { it > 0 }, "days", present + late + absent),
            EvaluationComponent("gradingTurnaround", turnaround.first?.let(Metrics::turnaroundScore), turnaround.first, "hours", turnaround.second),
            EvaluationComponent("surveys", if (surveysShown) surveyMean?.let(Metrics::scaleScore) else null, if (surveysShown) surveyMean else null, "scale-1-5", if (surveysShown) surveyN else 0),
            EvaluationComponent("observations", obsMean?.let(Metrics::scaleScore), obsMean, "scale-1-5", obsN),
        )
        val composite = Metrics.composite(components.associate { it.key to it.score }, weights.asMap())
        val trend = generateSequence(period.from.with(TemporalAdjusters.firstDayOfMonth())) { it.plusMonths(1) }.takeWhile { !it.isAfter(period.to) }.map { m ->
            val r = classResults(teacherId, maxOf(m, period.from), minOf(m.plusMonths(1).minusDays(1), period.to))
            SeriesPoint(m.toString().substring(0, 7), Metrics.mean(r.values))
        }.toList()
        return TeacherEvaluation(teacherId, people.staff(listOf(teacherId))[teacherId]?.fullName, mapOf("periodKind" to period.kind, "from" to period.from, "to" to period.to), composite, weights, components, trend)
    }

    /** The class average of each of the teacher's published assessments in the range. */
    private fun classResults(teacherId: UUID, from: LocalDate, to: LocalDate): Map<UUID, Double> {
        if (from.isAfter(to)) return emptyMap()
        return facts.summarize(Period("RANGE", null, from, to), setOf(By.ASSESSMENT), "a.teacher_id = ?", teacherId).by(By.ASSESSMENT)
            .mapNotNull { (a, l) -> l.average?.let { a to it } }.toMap()
    }

    /** Mean hours from the end of the assessment day to the teacher's submission of marks (else publication). */
    private fun turnaroundHours(teacherId: UUID, from: LocalDate, to: LocalDate): Pair<Double?, Int> {
        val zone = calendar.zone()
        val hours = jdbc.query(
            """select held_on, coalesce(submitted_at, published_at) from analytics.assessment_fact
               where teacher_id = ? and held_on between ? and ? and coalesce(submitted_at, published_at) is not null""",
            { rs, _ ->
                val due = rs.getDate(1).toLocalDate().plusDays(1).atStartOfDay(zone).toInstant()
                Duration.between(due, rs.getTimestamp(2).toInstant()).toMinutes().coerceAtLeast(0) / 60.0
            },
            teacherId, Date.valueOf(from), Date.valueOf(to),
        )
        return (if (hours.isEmpty()) null else Metrics.round2(hours.average())) to hours.size
    }

    private fun means(sql: String, teacherId: UUID, period: Period): Pair<Double?, Int> {
        val zone = calendar.zone()
        val sqlArgs: Array<Any?> = if (sql.contains("::date")) arrayOf(teacherId, Date.valueOf(period.from), Date.valueOf(period.to.plusDays(1)))
        else arrayOf(teacherId, Timestamp.from(period.from.atStartOfDay(zone).toInstant()), Timestamp.from(period.to.plusDays(1).atStartOfDay(zone).toInstant()))
        return jdbc.query(sql, { rs, _ -> rs.getBigDecimal(1)?.toDouble()?.let(Metrics::round2) to rs.getInt(2) }, *sqlArgs).first()
    }
}

// ── M29 subject analytics and item analysis

data class DistributionBucket(val bucket: String, val count: Int)

data class ClassResult(val classSectionId: UUID, val classCode: String?, val teacherId: UUID?, val teacherName: LocalizedText?, val average: Double?, val passRate: Double?, val students: Int)

data class SubjectAnalytics(
    val subjectId: UUID, val filter: Map<String, Any?>, val students: Int, val average: Double?, val passRate: Double?,
    val distribution: List<DistributionBucket>, val byClass: List<ClassResult>, val hardestTopics: List<MasteryRow>,
)

data class ItemAnalysisRow(
    val examQuestionId: UUID, val questionId: UUID, val n: Int, val difficultyIndex: Double, val discrimination: Double,
    val optionCounts: Map<String, Int>, val flag: String,
)

@Service
@Transactional(readOnly = true)
class SubjectAnalyticsService(
    private val jdbc: JdbcTemplate,
    private val facts: MarkFacts,
    private val access: AnalyticsAccess,
    private val academic: AcademicApi,
    private val curriculum: CurriculumApi,
    private val people: PeopleApi,
) {
    fun subject(subjectId: UUID, classId: UUID?, teacherId: UUID?, period: Period): SubjectAnalytics {
        access.requireSubject(subjectId)
        classId?.let(access::requireClass)
        val where = StringBuilder("m.subject_id = ?")
        val args = mutableListOf<Any?>(subjectId)
        classId?.let { where.append(" and m.group_id = ?"); args += it }
        teacherId?.let { where.append(" and a.teacher_id = ?"); args += it }
        access.branchFilter()?.let { b ->
            if (b.isEmpty()) return empty(subjectId, period)
            where.append(" and a.branch_id in (${marks(b.size)})"); args.addAll(b)
        }
        access.groupFilter()?.let { g ->
            if (g.isEmpty()) return empty(subjectId, period)
            where.append(" and m.group_id in (${marks(g.size)})"); args.addAll(g)
        }
        val levels = facts.summarize(period, setOf(By.GROUP), where.toString(), *args.toTypedArray())
        val teacherOf = jdbc.query(
            "select group_id, teacher_id from analytics.assessment_fact where subject_id = ? and teacher_id is not null order by effective_on",
            { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getObject(2, UUID::class.java) }, subjectId,
        ).toMap()
        val groups = levels.by(By.GROUP)
        val classes = academic.classes(groups.keys)
        val teachers = people.staff(groups.keys.mapNotNull { teacherOf[it] })
        val byClass = groups.map { (g, l) ->
            ClassResult(g, classes[g]?.code, teacherOf[g], teacherOf[g]?.let { teachers[it]?.fullName }, l.average, l.passRate, l.students)
        }.sortedBy { it.classCode ?: "" }
        val all = levels.overall
        val topics = if (all.students == 0) emptyList() else hardestTopics(subjectId, period, where.toString(), args)
        return SubjectAnalytics(
            subjectId, period.json() + mapOf("classId" to classId, "teacherId" to teacherId), all.students, all.average, all.passRate,
            all.distribution.map { DistributionBucket(it.first, it.second) }, byClass, topics,
        )
    }

    private fun empty(subjectId: UUID, period: Period) =
        SubjectAnalytics(subjectId, period.json(), 0, null, null, Metrics.distribution(emptyList()).map { DistributionBucket(it.first, it.second) }, emptyList(), emptyList())

    /** The five lessons (or units, where items carry no lesson) the students with marks matching [where] did worst on, from at least 5 answers. */
    private fun hardestTopics(subjectId: UUID, period: Period, where: String, args: List<Any?>): List<MasteryRow> {
        val rows = jdbc.query(
            """select coalesce(lesson_id, unit_id), lesson_id is not null, sum(earned), sum(possible), count(*) from analytics.item_fact
               where subject_id = ? and coalesce(lesson_id, unit_id) is not null
                 and student_id in (select m.student_id from analytics.mark_fact m join analytics.assessment_fact a on a.tenant_id = m.tenant_id and a.assessment_id = m.assessment_id
                                    where m.counted and m.effective_on between ? and ? and ($where))
                 and (?::uuid is null or assessment_id = ?::uuid) and graded_on between ? and ?
               group by 1, 2 having count(*) >= 5""",
            { rs, _ -> Triple(rs.getObject(1, UUID::class.java), rs.getBoolean(2), Metrics.percent(listOf(Metrics.Counted(rs.getBigDecimal(3), rs.getBigDecimal(4)))) to rs.getInt(5)) },
            subjectId, Date.valueOf(period.from), Date.valueOf(period.to), *args.toTypedArray(), period.assessmentId, period.assessmentId, Date.valueOf(period.from), Date.valueOf(period.to),
        ).sortedBy { it.third.first ?: 101.0 }.take(5)
        val lessons = curriculum.lessons(rows.filter { it.second }.map { it.first })
        val units = curriculum.units(rows.filter { !it.second }.map { it.first })
        return rows.map { (ref, isLesson, stat) ->
            MasteryRow(if (isLesson) "LESSON" else "UNIT", ref, if (isLesson) lessons[ref]?.title else units[ref]?.title, stat.first, stat.second, stat.first, Metrics.classification(stat.first, stat.second))
        }
    }

    private data class Answer(val attempt: UUID, val student: UUID, val examQuestion: UUID, val question: UUID, val earned: Double, val possible: Double, val answered: Boolean, val chosen: List<Int>)

    fun itemAnalysis(examId: UUID, json: JsonMapper): List<ItemAnalysisRow> {
        val answers = jdbc.query(
            "select attempt_id, student_id, exam_question_id, question_id, earned, possible, answered, chosen::text from analytics.item_fact where exam_id = ?",
            { rs, _ ->
                Answer(
                    rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getObject(4, UUID::class.java),
                    rs.getDouble(5), rs.getDouble(6), rs.getBoolean(7), json.readValue(rs.getString(8), IntArray::class.java).toList(),
                )
            },
            examId,
        )
        if (answers.isEmpty()) throw NotFoundException("Exam", examId)
        // Visible when the caller can see any of the exam's students (a teacher's classes, a branch, the tenant).
        if (access.visibleStudents(answers.map { it.student }.toSet()).isEmpty()) throw NotFoundException("Exam", examId)
        val totals: Map<Any, Double> = answers.groupBy { it.attempt }.mapValues { (_, a) ->
            val possible = a.sumOf { it.possible }
            if (possible == 0.0) 0.0 else a.sumOf { it.earned } / possible
        }
        return answers.groupBy { it.examQuestion }.map { (eq, a) ->
            val stats = Metrics.itemAnalysis(
                a.map { Metrics.ItemResponse(it.attempt, if (it.possible == 0.0) 0.0 else it.earned / it.possible, it.answered, it.chosen) }, totals,
            )
            ItemAnalysisRow(eq, a.first().question, stats.n, stats.p, stats.d, stats.optionCounts, stats.flag)
        }
    }
}
