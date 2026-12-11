package app.taallam.analytics.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.LocalizedText
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.context.event.EventListener
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.sql.Date
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

/** Tenant-local dates for facts and rules. */
@Component
class AnalyticsCalendar(private val tenancy: TenancyApi, private val clock: Clock) {
    fun zone(tenantId: UUID? = TaallamContext.current()?.tenantId): ZoneId =
        tenantId?.let { tenancy.tenantInfo(it) }?.settings?.timeZone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: ZoneId.of("Africa/Cairo")

    fun today(): LocalDate = LocalDate.now(clock.withZone(zone()))

    fun now(): Instant = clock.instant()

    fun dayOf(at: Instant): LocalDate = at.atZone(zone()).toLocalDate()
}

/**
 * Projects domain events into the read models (ADR-0020). Every handler is an idempotent upsert keyed by the source's
 * own ids, so the live stream and a replay of the outbox (rebuild) give the same tables. Returns the students whose
 * data changed, for the early-warning rules.
 */
@Component
class AnalyticsProjector(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val tx: TenantTransactions,
    private val curriculum: CurriculumApi,
    private val people: PeopleApi,
    private val calendar: AnalyticsCalendar,
    private val warnings: EarlyWarnings,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @EventListener
    fun on(message: OutboxMessage) {
        if (message.eventType !in EVENTS) return
        // A failure here must not hold back the other consumers of the event; a rebuild restores the read models.
        try {
            tx.asSystem(message.tenantId) {
                val students = apply(message)
                if (students.isNotEmpty()) warnings.evaluate(students)
            }
        } catch (e: Exception) {
            log.error("Analytics could not project {} {}", message.eventType, message.eventId, e)
        }
    }

    /** Applies one event inside the tenant's transaction. */
    fun apply(m: OutboxMessage): Set<UUID> {
        val p = json.readTree(m.payload)
        return when (m.eventType) {
            "grading.grades-published" -> gradesPublished(p)
            "grading.grade-amended" -> gradeAmended(p)
            "attendance.recorded" -> attendance(p)
            "homework.assigned" -> homeworkAssigned(p)
            "homework.submitted" -> homeworkSubmitted(p)
            "homework.graded" -> homeworkGraded(p)
            "assessment.attempt-graded" -> attemptGraded(p, m.occurredAt)
            "content.published" -> contentPublished(p)
            "content.viewed" -> contentViewed(p)
            "identity.student-active" -> studentActive(p)
            "finance.payment-posted" -> paymentPosted(p, m.occurredAt)
            "finance.payment-reversed" -> paymentReversed(p, m.occurredAt)
            else -> emptySet()
        }
    }

    private fun tenant(): UUID = TaallamContext.require().requireTenant()

    private fun JsonNode.uuid(field: String): UUID? = get(field)?.takeIf { !it.isNull }?.asString()?.let(UUID::fromString)
    private fun JsonNode.text(field: String): String? = get(field)?.takeIf { !it.isNull }?.asString()
    private fun JsonNode.decimal(field: String): BigDecimal? = get(field)?.takeIf { !it.isNull }?.let { BigDecimal(it.asString()) }
    private fun JsonNode.date(field: String): LocalDate? = text(field)?.let(LocalDate::parse)
    private fun JsonNode.instant(field: String): Instant? = text(field)?.let(Instant::parse)
    private fun ts(i: Instant?) = i?.let(Timestamp::from)

    private fun gradesPublished(p: JsonNode): Set<UUID> {
        val max = p.decimal("maxMarks") ?: return emptySet() // published before marks travelled with the event
        val id = p.uuid("assessmentId")!!
        val subject = p.uuid("subjectId")!!
        val group = p.uuid("groupId")!!
        val year = p.uuid("academicYearId")
        val assignment = p.uuid("teachingAssignmentId")
        val teacher = assignment?.let { curriculum.assignment(it)?.teacherId }
        val publishedAt = p.instant("publishedAt")
        val effective = p.date("heldOn") ?: p.date("releaseOn") ?: publishedAt?.let(calendar::dayOf) ?: calendar.today()
        jdbc.update(
            """insert into analytics.assessment_fact (tenant_id, assessment_id, subject_id, group_id, class_section_id, teaching_assignment_id, teacher_id, branch_id,
                   academic_year_id, grading_period_id, category, held_on, effective_on, max_marks, exam_id, submitted_at, published_at)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id, assessment_id) do update set subject_id = excluded.subject_id, group_id = excluded.group_id, class_section_id = excluded.class_section_id,
                   teaching_assignment_id = excluded.teaching_assignment_id, teacher_id = excluded.teacher_id, branch_id = excluded.branch_id,
                   academic_year_id = excluded.academic_year_id, grading_period_id = excluded.grading_period_id, category = excluded.category, held_on = excluded.held_on,
                   effective_on = excluded.effective_on, max_marks = excluded.max_marks, exam_id = excluded.exam_id, submitted_at = excluded.submitted_at,
                   published_at = excluded.published_at""",
            tenant(), id, subject, group, p.uuid("classSectionId"), assignment, teacher, p.uuid("branchId"), year, p.uuid("gradingPeriodId")!!,
            p.text("category"), p.date("heldOn")?.let(Date::valueOf), Date.valueOf(effective), max, p.uuid("examId"), ts(p.instant("submittedAt")), ts(publishedAt),
        )
        jdbc.update("delete from analytics.mark_fact where assessment_id = ?", id)
        val students = HashSet<UUID>()
        p.get("marks")?.values()?.forEach { m ->
            val student = m.uuid("studentId")!!
            students += student
            insertMark(id, student, subject, group, effective, year, m.decimal("value"), m.text("special"), max)
        }
        return students
    }

    private fun insertMark(assessment: UUID, student: UUID, subject: UUID, group: UUID, effective: LocalDate, year: UUID?, value: BigDecimal?, special: String?, max: BigDecimal) {
        val zero = special == "ABS" || special == "CHEAT"
        val counted = value != null || zero
        jdbc.update(
            """insert into analytics.mark_fact (tenant_id, assessment_id, student_id, subject_id, group_id, effective_on, academic_year_id, earned, possible, special, counted)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id, assessment_id, student_id) do update set earned = excluded.earned, special = excluded.special, counted = excluded.counted,
                   possible = excluded.possible, effective_on = excluded.effective_on""",
            tenant(), assessment, student, subject, group, Date.valueOf(effective), year, value ?: if (zero) BigDecimal.ZERO else null, max, special, counted,
        )
    }

    private fun gradeAmended(p: JsonNode): Set<UUID> {
        val assessment = p.uuid("assessmentId")!!
        val student = p.uuid("studentId")!!
        val a = jdbc.query(
            "select subject_id, group_id, effective_on, academic_year_id, max_marks from analytics.assessment_fact where assessment_id = ?",
            { rs, _ -> listOf(rs.getObject(1), rs.getObject(2), rs.getDate(3).toLocalDate(), rs.getObject(4), rs.getBigDecimal(5)) }, assessment,
        ).firstOrNull() ?: return emptySet()
        insertMark(assessment, student, a[0] as UUID, a[1] as UUID, a[2] as LocalDate, a[3] as UUID?, p.decimal("newValue"), p.text("newSpecial"), a[4] as BigDecimal)
        return setOf(student)
    }

    private fun attendance(p: JsonNode): Set<UUID> {
        val session = p.uuid("sessionId")!!
        jdbc.update("delete from analytics.attendance_fact where session_id = ?", session)
        val students = HashSet<UUID>()
        p.get("records")?.values()?.forEach { r ->
            val student = r.uuid("studentId")!!
            students += student
            jdbc.update(
                """insert into analytics.attendance_fact (tenant_id, session_id, student_id, on_date, class_section_id, branch_id, subject_id, status)
                   values (?, ?, ?, ?, ?, ?, ?, ?)""",
                tenant(), session, student, Date.valueOf(p.date("onDate")!!), p.uuid("classSectionId")!!, p.uuid("branchId")!!, p.uuid("subjectId"), r.text("status")!!,
            )
        }
        return students
    }

    private fun homeworkAssigned(p: JsonNode): Set<UUID> {
        val hw = p.uuid("homeworkId")!!
        val students = p.get("studentIds")?.values()?.map { UUID.fromString(it.asString()) }.orEmpty()
        students.forEach { s ->
            jdbc.update(
                """insert into analytics.homework_fact (tenant_id, homework_id, student_id, subject_id, class_section_id, teacher_id, due_at, max_marks)
                   values (?, ?, ?, ?, ?, ?, ?, ?)
                   on conflict (tenant_id, homework_id, student_id) do update set subject_id = coalesce(excluded.subject_id, analytics.homework_fact.subject_id),
                       class_section_id = coalesce(excluded.class_section_id, analytics.homework_fact.class_section_id),
                       teacher_id = coalesce(excluded.teacher_id, analytics.homework_fact.teacher_id), due_at = excluded.due_at,
                       max_marks = coalesce(excluded.max_marks, analytics.homework_fact.max_marks)""",
                tenant(), hw, s, p.uuid("subjectId"), p.uuid("classSectionId"), p.uuid("teacherId"), ts(p.instant("dueAt")), p.decimal("maxMarks"),
            )
        }
        return students.toSet()
    }

    private fun homeworkSubmitted(p: JsonNode): Set<UUID> {
        val student = p.uuid("studentId")!!
        jdbc.update(
            """insert into analytics.homework_fact (tenant_id, homework_id, student_id, subject_id, due_at, submitted_at, late)
               values (?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id, homework_id, student_id) do update set submitted_at = excluded.submitted_at, late = excluded.late,
                   due_at = coalesce(analytics.homework_fact.due_at, excluded.due_at), subject_id = coalesce(analytics.homework_fact.subject_id, excluded.subject_id)""",
            tenant(), p.uuid("homeworkId")!!, student, p.uuid("subjectId"), ts(p.instant("dueAt")), ts(p.instant("submittedAt")), p.get("late")?.asBoolean() ?: false,
        )
        return setOf(student)
    }

    private fun homeworkGraded(p: JsonNode): Set<UUID> {
        val student = p.uuid("studentId")!!
        jdbc.update(
            """insert into analytics.homework_fact (tenant_id, homework_id, student_id, subject_id, marks, max_marks, submitted_at)
               values (?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id, homework_id, student_id) do update set marks = excluded.marks, max_marks = excluded.max_marks,
                   submitted_at = coalesce(analytics.homework_fact.submitted_at, excluded.submitted_at)""",
            tenant(), p.uuid("homeworkId")!!, student, p.uuid("subjectId"), p.decimal("marks"), p.decimal("maxMarks"), ts(p.instant("gradedAt")),
        )
        return setOf(student)
    }

    private fun attemptGraded(p: JsonNode, at: Instant): Set<UUID> {
        val attempt = p.uuid("attemptId")!!
        val items = p.get("items")?.values()?.toList().orEmpty()
        if (items.isEmpty()) return emptySet()
        val student = p.uuid("studentId")!!
        jdbc.update("delete from analytics.item_fact where attempt_id = ?", attempt)
        val day = Date.valueOf(calendar.dayOf(at))
        items.forEach { i ->
            jdbc.update(
                """insert into analytics.item_fact (tenant_id, attempt_id, exam_question_id, exam_id, assessment_id, student_id, subject_id, question_id, unit_id,
                       lesson_id, objective_id, earned, possible, answered, chosen, graded_on)
                   values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)""",
                tenant(), attempt, i.uuid("examQuestionId")!!, p.uuid("examId"), p.uuid("assessmentId"), student, p.uuid("subjectId"), i.uuid("questionId")!!,
                i.uuid("unitId"), i.uuid("lessonId"), i.uuid("objectiveId"), i.decimal("earned")!!, i.decimal("possible")!!, i.get("answered")?.asBoolean() ?: false,
                json.writeValueAsString(i.get("chosen")?.values()?.map { it.asInt() }.orEmpty()), day,
            )
        }
        return setOf(student)
    }

    // Engagement facts feed no early-warning rule, so these return no students to re-evaluate.

    private fun contentPublished(p: JsonNode): Set<UUID> {
        val day = Date.valueOf(calendar.dayOf(p.instant("visibleFrom")!!))
        p.get("classIds")?.values()?.forEach { c ->
            jdbc.update(
                """insert into analytics.content_fact (tenant_id, content_id, class_section_id, published_on) values (?, ?, ?, ?)
                   on conflict (tenant_id, content_id, class_section_id) do update set published_on = least(analytics.content_fact.published_on, excluded.published_on)""",
                tenant(), p.uuid("contentId")!!, UUID.fromString(c.asString()), day,
            )
        }
        return emptySet()
    }

    private fun contentViewed(p: JsonNode): Set<UUID> {
        jdbc.update(
            "insert into analytics.content_view_fact (tenant_id, content_id, student_id, viewed_on) values (?, ?, ?, ?) on conflict do nothing",
            tenant(), p.uuid("contentId")!!, p.uuid("studentId")!!, Date.valueOf(calendar.dayOf(p.instant("viewedAt")!!)),
        )
        return emptySet()
    }

    private fun studentActive(p: JsonNode): Set<UUID> {
        jdbc.update(
            "insert into analytics.app_usage_fact (tenant_id, student_id, on_date) values (?, ?, ?) on conflict do nothing",
            tenant(), p.uuid("studentId")!!, Date.valueOf(p.date("onDate")!!),
        )
        return emptySet()
    }

    private fun paymentPosted(p: JsonNode, at: Instant): Set<UUID> {
        val student = p.uuid("studentId")
        val branch = student?.let { people.studentBranches(listOf(it))[it] }
        jdbc.update(
            """insert into analytics.payment_fact (tenant_id, payment_id, student_id, branch_id, paid_on, amount_minor, currency, method)
               values (?, ?, ?, ?, ?, ?, ?, ?) on conflict (tenant_id, payment_id) do nothing""",
            tenant(), p.uuid("paymentId")!!, student, branch, Date.valueOf(calendar.dayOf(at)), p.get("amountMinor").asLong(), p.text("currency")!!, p.text("method"),
        )
        return emptySet()
    }

    private fun paymentReversed(p: JsonNode, at: Instant): Set<UUID> {
        jdbc.update(
            """insert into analytics.payment_reversal_fact (tenant_id, reversal_id, payment_id, kind, amount_minor, reversed_on)
               values (?, ?, ?, ?, ?, ?) on conflict (tenant_id, reversal_id) do nothing""",
            tenant(), p.uuid("reversalId")!!, p.uuid("paymentId")!!, p.text("kind") ?: "", p.get("amountMinor").asLong(), Date.valueOf(calendar.dayOf(at)),
        )
        return emptySet()
    }

    companion object {
        val EVENTS = setOf(
            "grading.grades-published", "grading.grade-amended", "attendance.recorded", "homework.assigned", "homework.submitted", "homework.graded",
            "assessment.attempt-graded", "finance.payment-posted", "finance.payment-reversed", "content.published", "content.viewed", "identity.student-active",
        )
        val FACT_TABLES = listOf("assessment_fact", "mark_fact", "attendance_fact", "homework_fact", "item_fact", "payment_fact", "payment_reversal_fact", "content_fact", "content_view_fact", "app_usage_fact")
    }
}

/** Rebuilds a tenant's read models by replaying its events from the outbox, in order, through the projector. */
@Service
class AnalyticsRebuild(
    private val jdbc: JdbcTemplate,
    private val tx: TenantTransactions,
    private val projector: AnalyticsProjector,
    private val warnings: EarlyWarnings,
    private val jobs: JobService,
    private val cache: ResultCache,
) : app.taallam.analytics.AnalyticsApi {
    private val log = LoggerFactory.getLogger(javaClass)

    fun start(): JobView {
        val ctx = TaallamContext.require()
        if (ctx.scope != AccessScope.Tenant && ctx.scope != AccessScope.Platform) throw ForbiddenException("tenant-scope-required", "Only a tenant-wide role rebuilds analytics")
        val tenant = ctx.requireTenant()
        return jobs.start("analytics.rebuild") { progress -> JobOutcome(result = mapOf("events" to rebuild(tenant) { progress.update(it) })) }
    }

    /** Deletes the facts and replays every analytics event of [tenant]; returns how many events were applied. */
    override fun rebuild(tenantId: UUID, progress: (Int) -> Unit): Int {
        val tenant = tenantId
        tx.asSystem(tenant) { AnalyticsProjector.FACT_TABLES.forEach { jdbc.update("delete from analytics.$it") } }
        val types = AnalyticsProjector.EVENTS.toTypedArray()
        val total = tx.asSystem(tenant) {
            jdbc.queryForObject(
                "select count(*) from platform.outbox_event where tenant_id = ? and event_type in (${types.joinToString(",") { "?" }})",
                Int::class.java, tenant, *types,
            ) ?: 0
        }
        var after: Pair<Timestamp, UUID>? = null
        var done = 0
        while (true) {
            val page = tx.asSystem(tenant) {
                val rows = jdbc.query(
                    """select id, event_type, tenant_id, aggregate_type, aggregate_id, occurred_at, payload::text from platform.outbox_event
                       where tenant_id = ? and event_type in (${types.joinToString(",") { "?" }})
                         and (?::timestamptz is null or (occurred_at, id) > (?::timestamptz, ?::uuid))
                       order by occurred_at, id limit 500""",
                    { rs, _ ->
                        OutboxMessage(
                            rs.getObject(1, UUID::class.java), rs.getString(2), rs.getObject(3, UUID::class.java), rs.getString(4),
                            rs.getObject(5, UUID::class.java), rs.getTimestamp(6).toInstant(), rs.getString(7),
                        )
                    },
                    tenant, *types, after?.first, after?.first, after?.second,
                )
                rows.forEach { projector.apply(it) }
                rows
            }
            if (page.isEmpty()) break
            done += page.size
            after = Timestamp.from(page.last().occurredAt) to page.last().eventId
            if (total > 0) progress((90 * done / total).coerceAtMost(90))
        }
        tx.asSystem(tenant) { warnings.evaluateAll() }
        cache.clear(tenant)
        log.info("Analytics rebuilt for tenant {} from {} events", tenant, done)
        return done
    }
}

/**
 * Early-warning rules (R27.1), evaluated for a student whenever their facts change and daily for everyone. A rule
 * raises one open alert per student and subject, escalates its severity, and resolves it when the condition clears.
 */
@Component
class EarlyWarnings(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val calendar: AnalyticsCalendar,
    private val people: PeopleApi,
    private val academic: AcademicApi,
    private val identity: IdentityApi,
    private val notifications: NotificationApi,
    private val tenancy: TenancyApi,
    private val tx: TenantTransactions,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    data class Finding(val rule: String, val subjectId: UUID?, val severity: String, val message: LocalizedText, val evidence: Map<String, Any?>)

    @Scheduled(cron = "\${taallam.analytics.warnings-cron:0 30 5 * * *}")
    fun daily() {
        tenancy.activeTenantIds().forEach { t -> runCatching { tx.asSystem(t) { evaluateAll() } }.onFailure { log.error("Early warnings of tenant {} were not evaluated", t, it) } }
    }

    fun evaluateAll() {
        val students = jdbc.queryForList(
            """select student_id from analytics.mark_fact union select student_id from analytics.attendance_fact
               union select student_id from analytics.homework_fact union select student_id from analytics.early_warning where resolved_at is null""",
            UUID::class.java,
        )
        students.filterNotNull().chunked(200).forEach { evaluate(it.toSet()) }
    }

    fun evaluate(students: Set<UUID>) {
        val today = calendar.today()
        students.forEach { s ->
            val findings = findings(s, today)
            val open = jdbc.query(
                "select id, rule_key, subject_id, severity from analytics.early_warning where student_id = ? and resolved_at is null",
                { rs, _ -> Triple(rs.getObject(1, UUID::class.java), rs.getString(2) to (rs.getObject(3, UUID::class.java) as UUID?), rs.getString(4)) }, s,
            )
            val keyed = findings.associateBy { it.rule to it.subjectId }
            open.forEach { (id, key, severity) ->
                val f = keyed[key]
                if (f == null) {
                    jdbc.update("update analytics.early_warning set resolved_at = ? where id = ?", Timestamp.from(calendar.now()), id)
                } else {
                    jdbc.update(
                        "update analytics.early_warning set severity = ?, message = ?::jsonb, evidence = ?::jsonb where id = ?",
                        f.severity, json.writeValueAsString(f.message), json.writeValueAsString(f.evidence), id,
                    )
                    if (rank(f.severity) > rank(severity)) alert(s, f)
                }
            }
            val openKeys = open.map { it.second }.toSet()
            findings.filter { (it.rule to it.subjectId) !in openKeys }.forEach { f ->
                jdbc.update(
                    """insert into analytics.early_warning (id, tenant_id, student_id, rule_key, subject_id, severity, message, evidence, raised_at)
                       values (?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?)""",
                    UUID.randomUUID(), TaallamContext.require().requireTenant(), s, f.rule, f.subjectId, f.severity,
                    json.writeValueAsString(f.message), json.writeValueAsString(f.evidence), Timestamp.from(calendar.now()),
                )
                alert(s, f)
            }
        }
    }

    private fun rank(severity: String) = when (severity) { "CRITICAL" -> 3; "WARNING" -> 2; else -> 1 }

    /** The rules, from the read models alone. */
    fun findings(student: UUID, today: LocalDate): List<Finding> {
        val out = ArrayList<Finding>()
        // Attendance in the last 30 days, excused sessions left out; at least 10 sessions.
        val att = jdbc.query(
            """select count(*) filter (where status <> 'EXCUSED'), count(*) filter (where status in ('PRESENT', 'LATE', 'EARLY_LEAVE'))
               from analytics.attendance_fact where student_id = ? and on_date between ? and ?""",
            { rs, _ -> rs.getInt(1) to rs.getInt(2) }, student, Date.valueOf(today.minusDays(29)), Date.valueOf(today),
        ).first()
        if (att.first >= 10) {
            val rate = Metrics.round2(100.0 * att.second / att.first)
            if (rate < 85.0) out += Finding(
                "attendance-below-85pct", null, if (rate < 75.0) "CRITICAL" else "WARNING",
                LocalizedText("نسبة الحضور ${rate}% في آخر 30 يومًا", "Attendance ${rate}% in the last 30 days"),
                mapOf("rate" to rate, "sessions" to att.first, "attended" to att.second),
            )
        }
        // Subject level this academic year below the pass mark, with at least two assessments.
        val bySubject = jdbc.query(
            """select subject_id, sum(earned), sum(possible), count(*) from analytics.mark_fact
               where student_id = ? and counted and effective_on between ? and ? group by subject_id""",
            { rs, _ -> Triple(rs.getObject(1, UUID::class.java), Metrics.percent(listOf(Metrics.Counted(rs.getBigDecimal(2), rs.getBigDecimal(3)))), rs.getInt(4)) },
            student, Date.valueOf(today.minusDays(330)), Date.valueOf(today),
        )
        bySubject.filter { it.second != null && it.second!! < Metrics.PASS_PERCENT && it.third >= 2 }.forEach { (subject, pct, n) ->
            out += Finding(
                "failing-subject", subject, "WARNING",
                LocalizedText("المستوى ${pct}% أقل من درجة النجاح", "Level ${pct}% is below the pass mark"), mapOf("percent" to pct, "assessments" to n),
            )
        }
        // A drop of 15 points or more: the last 45 days against the 90 days before.
        val recent = levels(student, today.minusDays(44), today)
        val before = levels(student, today.minusDays(134), today.minusDays(45))
        recent.forEach { (subject, now) ->
            val then = before[subject] ?: return@forEach
            if (then - now >= 15.0) out += Finding(
                "grade-drop-15pct", subject, "WARNING",
                LocalizedText("انخفض المستوى من ${then}% إلى ${now}%", "Level fell from ${then}% to ${now}%"), mapOf("from" to then, "to" to now),
            )
        }
        // Homework due in the last 30 days and not handed in.
        val missed = jdbc.queryForObject(
            """select count(*) from analytics.homework_fact where student_id = ? and submitted_at is null and due_at between ? and ?""",
            Int::class.java, student, Timestamp.from(today.minusDays(29).atStartOfDay(calendar.zone()).toInstant()), Timestamp.from(calendar.now()),
        ) ?: 0
        if (missed >= 3) out += Finding(
            "homework-missed-3", null, if (missed >= 5) "WARNING" else "INFO",
            LocalizedText("لم يسلّم $missed واجبات في آخر 30 يومًا", "$missed homework not handed in during the last 30 days"), mapOf("missed" to missed),
        )
        return out
    }

    private fun levels(student: UUID, from: LocalDate, to: LocalDate): Map<UUID, Double> = jdbc.query(
        """select subject_id, sum(earned), sum(possible) from analytics.mark_fact where student_id = ? and counted and effective_on between ? and ? group by subject_id""",
        { rs, _ -> rs.getObject(1, UUID::class.java) to Metrics.percent(listOf(Metrics.Counted(rs.getBigDecimal(2), rs.getBigDecimal(3)))) },
        student, Date.valueOf(from), Date.valueOf(to),
    ).mapNotNull { (k, v) -> v?.let { k to it } }.toMap()

    /** Tells the homeroom teacher and the branch's supervisors; never the family (staff decide how to follow up). */
    private fun alert(student: UUID, f: Finding) {
        val classId = people.currentClasses(listOf(student))[student]
        val cls = classId?.let { academic.classInfo(it) }
        val homeroom = cls?.homeroomTeacherId?.let { people.staff(listOf(it))[it]?.userId }
        val branch = cls?.branchId ?: people.studentBranches(listOf(student))[student]
        val users = identity.usersWithRoles(setOf("supervisor", "branch-manager"), branch) + setOfNotNull(homeroom)
        if (users.isEmpty()) return
        val name = people.studentSummaries(listOf(student)).firstOrNull()?.fullName?.ar.orEmpty()
        val category = when (f.rule) {
            "attendance-below-85pct" -> NotificationCategory.ATTENDANCE
            "homework-missed-3" -> NotificationCategory.HOMEWORK
            else -> NotificationCategory.GRADES
        }
        notifications.notify(
            NotificationRequest(
                users, "analytics.early-warning", category, mapOf("student.name" to name, "warning" to f.message.ar),
                dedupKey = "early-warning:$student:${f.rule}:${f.subjectId}:${f.severity}", deepLink = "/analytics/students/$student",
                payload = mapOf("studentId" to student.toString(), "rule" to f.rule),
            ),
        )
    }
}
