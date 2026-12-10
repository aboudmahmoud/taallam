package app.taallam.grading.internal

import app.taallam.curriculum.CurriculumApi
import app.taallam.finance.ChargeRequest
import app.taallam.finance.FinanceApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.Authz
import app.taallam.platform.web.Page
import org.springframework.context.event.EventListener
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.time.Instant
import java.util.UUID

/** The mark by id, or by assessment and student (what a family sees on the results page). */
data class FileAppealDto(val markId: UUID? = null, val reason: String, val assessmentId: UUID? = null, val studentId: UUID? = null)

enum class AppealAction { START_REVIEW, ASSIGN_REMARKER, SUBMIT_REMARK, DECIDE, WITHDRAW }

data class AppealTransitionDto(
    val action: AppealAction,
    val remarkerIds: List<UUID> = emptyList(),
    val remarkValue: BigDecimal? = null,
    val decision: AppealStatus? = null,
    val reason: String? = null,
)

data class MoneyDto(val amountMinor: Long, val currency: String)

data class AppealDto(
    val id: UUID,
    val markId: UUID,
    val studentId: UUID,
    val assessmentId: UUID,
    val assessmentTitle: LocalizedText,
    val maxMarks: BigDecimal,
    val originalValue: BigDecimal?,
    val currentValue: BigDecimal?,
    val reason: String,
    val fee: MoneyDto?,
    val invoiceId: UUID?,
    val status: AppealStatus,
    val remarkerIds: List<UUID>,
    val remarkValue: BigDecimal?,
    val decisionReason: String?,
    val history: List<Map<String, Any?>>,
    val createdAt: Instant,
)

data class GradingSettingsDto(val appealWindowDays: Int = 7, val appealFeeMinor: Long = 0, val currency: String = "EGP")

/**
 * Appeals (M18). A student or parent appeals a released, published mark within the window (R18.1); a fee raises an
 * invoice and the appeal waits for payment. A reviewer starts the review and names re-markers, who must not include
 * the original teacher (R18.2); a re-marker submits a mark; someone other than the re-marker decides. Accepting
 * amends the mark through the audited amendment path, which recomputes results and reissues report cards (R18.3).
 * The student's guardians and the student are notified at every step.
 */
@Service
class AppealService(
    private val appeals: AppealRepository,
    private val marks: MarkRepository,
    private val assessments: GradedAssessmentRepository,
    private val markService: MarkService,
    private val access: GradingAccess,
    private val curriculum: CurriculumApi,
    private val people: PeopleApi,
    private val finance: FinanceApi,
    private val notifications: NotificationApi,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
) {
    @Transactional
    fun file(r: FileAppealDto): AppealDto {
        val learners = access.learnerStudents() ?: throw DomainException("learner-only", "Only a student or their parent can appeal a mark")
        val found = when {
            r.markId != null -> marks.findById(r.markId).orElse(null)
            r.assessmentId != null && r.studentId != null -> marks.findByAssessmentIdAndStudentIdAndDeletedAtIsNull(r.assessmentId, r.studentId)
            else -> throw DomainException("mark-required", "Name the mark, or the assessment and the student")
        }
        val missing = r.markId ?: r.assessmentId!!
        val m = found?.takeIf { !it.isDeleted && it.studentId in learners } ?: throw NotFoundException("Mark", missing)
        val a = assessments.findById(m.assessmentId).orElseThrow()
        val today = access.today()
        val release = a.releaseOn
        if (!m.published || release == null || release.isAfter(today)) throw NotFoundException("Mark", missing)
        val reason = r.reason.trim()
        if (reason.length !in 10..2000) throw DomainException("invalid-reason", "Explain the appeal in 10 to 2000 characters")
        val s = settings()
        if (today.isAfter(release.plusDays(s.appealWindowDays.toLong()))) {
            throw DomainException("appeal-window-closed", "Appeals for this mark closed on ${release.plusDays(s.appealWindowDays.toLong())}", mapOf("closedOn" to release.plusDays(s.appealWindowDays.toLong())))
        }
        if (jdbc.queryForObject("select count(*) from grading.appeal where mark_id = ? and status <> 'WITHDRAWN' and deleted_at is null", Int::class.java, m.id)!! > 0) {
            throw ConflictException("appeal-exists", "This mark already has an appeal")
        }
        val ap = appeals.save(Appeal(m.id, a.id, m.studentId, m.value, reason, s.appealFeeMinor, s.currency, access.userId()))
        if (s.appealFeeMinor > 0) {
            ap.invoiceId = finance.charge(
                ChargeRequest(
                    m.studentId, "APPEAL", LocalizedText("رسوم تظلّم: ${a.title.ar}", "Appeal fee: ${a.title.en ?: a.title.ar}"), s.appealFeeMinor, s.currency,
                    today.plusDays(3), "grading-appeal:${ap.id}",
                ),
            )
            move(ap, AppealStatus.AWAITING_PAYMENT, "invoice issued")
        } else {
            move(ap, AppealStatus.SUBMITTED, null)
        }
        appeals.save(ap)
        audit.record("grading.appeal.file", "Appeal", ap.id, null, mapOf("markId" to m.id, "fee" to s.appealFeeMinor, "status" to ap.status.name))
        notify(ap, a)
        return dto(ap, a, m)
    }

    @Transactional
    fun transition(id: UUID, t: AppealTransitionDto): AppealDto {
        val ap = appeals.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Appeal", id)
        val a = assessments.findById(ap.assessmentId).orElseThrow()
        val m = marks.findById(ap.markId).orElseThrow()
        val me = access.userId()
        val staff = access.staffId()
        when (t.action) {
            AppealAction.WITHDRAW -> {
                if (ap.filedBy != me && access.learnerStudents()?.contains(ap.studentId) != true) throw NotFoundException("Appeal", id)
                if (ap.status !in setOf(AppealStatus.SUBMITTED, AppealStatus.AWAITING_PAYMENT, AppealStatus.UNDER_REVIEW)) throw invalid(ap)
                move(ap, AppealStatus.WITHDRAWN, t.reason)
            }
            AppealAction.SUBMIT_REMARK -> {
                if (staff == null || staff !in ap.remarkerIds) throw NotFoundException("Appeal", id)
                if (ap.status != AppealStatus.UNDER_REVIEW) throw invalid(ap)
                val v = t.remarkValue ?: throw DomainException("remark-required", "Give the re-marked value")
                if (v.signum() < 0 || v > a.maxMarks) throw DomainException("out-of-range", "The value is between 0 and ${a.maxMarks}", mapOf("max" to a.maxMarks))
                ap.remarkValue = v.setScale(2, java.math.RoundingMode.HALF_UP)
                ap.remarkedBy = me
                move(ap, AppealStatus.REMARKED, t.reason)
            }
            else -> {
                if (!Authz.has("grading:appeal:process") || access.learnerStudents() != null || !access.seesAssessment(a)) throw NotFoundException("Appeal", id)
                when (t.action) {
                    AppealAction.START_REVIEW -> {
                        if (ap.status != AppealStatus.SUBMITTED) throw invalid(ap)
                        move(ap, AppealStatus.UNDER_REVIEW, t.reason)
                    }
                    AppealAction.ASSIGN_REMARKER -> {
                        if (ap.status != AppealStatus.UNDER_REVIEW) throw invalid(ap)
                        if (t.remarkerIds.isEmpty()) throw DomainException("remarker-required", "Name at least one re-marker")
                        val known = people.staff(t.remarkerIds)
                        t.remarkerIds.forEach { if (it !in known) throw NotFoundException("Staff", it) }
                        val graders = originalGraders(a, m)
                        if (t.remarkerIds.any { it in graders }) throw DomainException("remarker-is-grader", "The re-marker must not be the teacher who marked it")
                        ap.remarkerIds = t.remarkerIds.distinct()
                        record(ap, ap.status, ap.status, "remarkers: ${ap.remarkerIds.size}")
                    }
                    AppealAction.DECIDE -> {
                        if (ap.status != AppealStatus.REMARKED) throw invalid(ap)
                        if (ap.remarkedBy == me) throw DomainException("four-eyes", "Someone other than the re-marker decides")
                        val reason = t.reason?.trim()?.takeIf { it.length >= 5 } ?: throw DomainException("reason-required", "Give the reason for the decision")
                        ap.decisionReason = reason
                        ap.decidedBy = me
                        when (t.decision) {
                            AppealStatus.ACCEPTED -> {
                                move(ap, AppealStatus.ACCEPTED, reason)
                                appeals.save(ap)
                                if (ap.remarkValue != m.value) markService.amendForAppeal(m.id, ap.remarkValue!!, "Appeal accepted: $reason", ap.id)
                            }
                            AppealStatus.REJECTED -> move(ap, AppealStatus.REJECTED, reason)
                            else -> throw DomainException("decision-required", "Decide ACCEPTED or REJECTED")
                        }
                    }
                    else -> Unit
                }
            }
        }
        appeals.save(ap)
        audit.record("grading.appeal.${t.action.name.lowercase().replace('_', '-')}", "Appeal", ap.id, null,
            mapOf("status" to ap.status.name, "remarkerIds" to ap.remarkerIds, "remarkValue" to ap.remarkValue, "reason" to t.reason))
        notify(ap, a)
        return dto(ap, a, marks.findById(ap.markId).orElseThrow())
    }

    /** Moves appeals out of AWAITING_PAYMENT once their invoice is paid. */
    @Transactional
    fun invoicePaid(invoiceId: UUID) {
        appeals.findAllByInvoiceIdAndDeletedAtIsNull(invoiceId).filter { it.status == AppealStatus.AWAITING_PAYMENT }.forEach { ap ->
            move(ap, AppealStatus.SUBMITTED, "fee paid")
            appeals.save(ap)
            audit.record("grading.appeal.paid", "Appeal", ap.id, null, mapOf("invoiceId" to invoiceId))
            notify(ap, assessments.findById(ap.assessmentId).orElseThrow())
        }
    }

    @Transactional(readOnly = true)
    fun list(status: AppealStatus?, cursor: String?, limit: Int?): Page<AppealDto> {
        val size = (limit ?: 50).coerceIn(1, 200)
        val where = StringBuilder("deleted_at is null")
        val args = ArrayList<Any>()
        status?.let { where.append(" and status = ?"); args += it.name }
        cursor?.let { where.append(" and id > ?"); args += UUID.fromString(it) }
        access.learnerStudents()?.let { s ->
            if (s.isEmpty()) return Page(emptyList(), null)
            where.append(" and student_id in (${s.joinToString(",") { "?" }})"); args.addAll(s)
        }
        args += size * 4 + 1
        val ids = jdbc.queryForList("select id from grading.appeal where $where order by id limit ?", UUID::class.java, *args.toTypedArray()).filterNotNull()
        val list = appeals.findAllById(ids).sortedBy { it.id }
        val byAssessment = assessments.findAllById(list.map { it.assessmentId }.toSet()).associateBy { it.id }
        val staff = access.staffId()
        val visible = list.filter { ap ->
            access.learnerStudents() != null || (staff != null && staff in ap.remarkerIds) || byAssessment[ap.assessmentId]?.let { access.seesAssessment(it) } == true
        }
        val page = visible.take(size)
        val markById = marks.findAllById(page.map { it.markId }).associateBy { it.id }
        return Page(page.map { dto(it, byAssessment.getValue(it.assessmentId), markById.getValue(it.markId)) }, if (visible.size > size || ids.size > size * 4) page.lastOrNull()?.id?.toString() else null)
    }

    @Transactional(readOnly = true)
    fun settings(): GradingSettingsDto = jdbc.query(
        "select appeal_window_days, appeal_fee_minor, currency from grading.setting",
        { rs, _ -> GradingSettingsDto(rs.getInt(1), rs.getLong(2), rs.getString(3)) },
    ).firstOrNull() ?: GradingSettingsDto()

    @Transactional
    fun saveSettings(s: GradingSettingsDto): GradingSettingsDto {
        if (s.appealWindowDays !in 1..90) throw DomainException("invalid-window", "The appeal window is 1 to 90 days")
        if (s.appealFeeMinor < 0) throw DomainException("invalid-fee", "The fee cannot be negative")
        if (!s.currency.matches(Regex("^[A-Z]{3}$"))) throw DomainException("invalid-currency", "Use a 3-letter currency code")
        jdbc.update(
            """insert into grading.setting (tenant_id, appeal_window_days, appeal_fee_minor, currency, updated_at, updated_by) values (platform.current_tenant(), ?, ?, ?, now(), ?)
               on conflict (tenant_id) do update set appeal_window_days = excluded.appeal_window_days, appeal_fee_minor = excluded.appeal_fee_minor,
                 currency = excluded.currency, updated_at = now(), updated_by = excluded.updated_by""",
            s.appealWindowDays, s.appealFeeMinor, s.currency, access.userId(),
        )
        audit.record("grading.settings.update", "GradingSettings", null, null, mapOf("appealWindowDays" to s.appealWindowDays, "appealFeeMinor" to s.appealFeeMinor))
        return settings()
    }

    // ─────────────── internals ───────────────

    /** The staff who marked: the assignment's teacher and whoever entered or last changed the mark. */
    private fun originalGraders(a: GradedAssessment, m: Mark): Set<UUID> {
        val out = HashSet<UUID>()
        curriculum.assignment(a.teachingAssignmentId)?.teacherId?.let { out += it }
        listOfNotNull(m.createdBy, m.updatedBy).distinct().forEach { u -> people.staffByUser(u)?.id?.let { out += it } }
        return out
    }

    private fun move(ap: Appeal, to: AppealStatus, note: String?) {
        val from = ap.status
        ap.status = to
        record(ap, from, to, note)
    }

    private fun record(ap: Appeal, from: AppealStatus, to: AppealStatus, note: String?) {
        ap.history = ap.history + mapOf("from" to from.name, "to" to to.name, "actorId" to TaallamContext.current()?.userId?.toString(), "note" to note, "at" to Instant.now().toString())
    }

    private fun invalid(ap: Appeal) = ConflictException("invalid-transition", "The appeal is ${ap.status.name.lowercase()}")

    private fun notify(ap: Appeal, a: GradedAssessment) {
        val users = people.guardianUsers(listOf(ap.studentId))[ap.studentId].orEmpty() + listOfNotNull(studentUser(ap.studentId))
        if (users.isEmpty()) return
        val student = people.studentSummaries(listOf(ap.studentId)).firstOrNull() ?: return
        notifications.notify(
            NotificationRequest(
                users.distinct(), "grading.appeal-updated", NotificationCategory.APPEALS,
                mapOf("student.name" to student.fullName.ar, "assessment.title" to a.title.ar, "status" to STATUS_AR.getValue(ap.status)),
                dedupKey = "appeal:${ap.id}:${ap.status}:${ap.history.size}", deepLink = "taallam://appeals/${ap.id}",
                payload = mapOf("appealId" to ap.id.toString(), "status" to ap.status.name),
            ),
        )
    }

    private fun studentUser(studentId: UUID): UUID? = people.studentUsers(listOf(studentId))[studentId]

    private fun dto(ap: Appeal, a: GradedAssessment, m: Mark) = AppealDto(
        ap.id, ap.markId, ap.studentId, ap.assessmentId, a.title, a.maxMarks, ap.originalValue, m.value, ap.reason,
        if (ap.feeMinor > 0) MoneyDto(ap.feeMinor, ap.currency) else null, ap.invoiceId, ap.status, ap.remarkerIds, ap.remarkValue, ap.decisionReason, ap.history, ap.createdAt,
    )

    companion object {
        private val STATUS_AR = mapOf(
            AppealStatus.SUBMITTED to "مقدَّم", AppealStatus.AWAITING_PAYMENT to "بانتظار سداد الرسوم", AppealStatus.UNDER_REVIEW to "قيد المراجعة",
            AppealStatus.REMARKED to "أعيد التصحيح", AppealStatus.ACCEPTED to "مقبول", AppealStatus.REJECTED to "مرفوض", AppealStatus.WITHDRAWN to "مسحوب",
        )
    }
}

/** Appeal fees: a paid invoice releases the appeal for review. */
@Component
class AppealPaymentListener(
    private val service: AppealService,
    private val consumed: ConsumedEvents,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
) {
    @EventListener(condition = "#message.eventType == 'finance.invoice-paid'")
    fun on(message: OutboxMessage) {
        val invoiceId = java.util.UUID.fromString(json.readTree(message.payload).get("invoiceId").asString())
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("grading.appeal-payment", message.eventId)) return@asSystem
            service.invoicePaid(invoiceId)
        }
    }
}

