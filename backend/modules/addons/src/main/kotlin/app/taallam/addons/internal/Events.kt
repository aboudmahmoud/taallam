package app.taallam.addons.internal

import app.taallam.finance.ChargeAdjustments
import app.taallam.finance.ChargeRequest
import app.taallam.finance.FinanceApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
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
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class ConsentDto(val studentId: UUID, val studentName: LocalizedText? = null, val consent: Boolean, val note: String? = null, val invoiceId: UUID? = null, val paid: Boolean? = null, val answeredAt: Instant? = null)

data class SchoolEventDto(
    val id: UUID? = null, val branchId: UUID? = null, val kind: String, val title: LocalizedText, val description: LocalizedText? = null, val startsAt: Instant, val endsAt: Instant? = null,
    val location: String? = null, val fee: Amount? = null, val requiresConsent: Boolean? = null, val consentDeadline: Instant? = null, val audienceClassIds: List<UUID> = emptyList(),
    val capacity: Int? = null, val seatsLeft: Int? = null, val cancelled: Boolean = false,
    /** For a family: its children in the audience; for staff: empty (they read the consent list). */
    val eligibleStudentIds: List<UUID> = emptyList(), val consents: List<ConsentDto> = emptyList(),
)

data class ConsentBody(val studentId: UUID, val consent: Boolean, val note: String? = null)

/** M34 events and trips: the guardian agrees (or not) for each child; agreeing to an event with a fee issues the invoice. */
@Service
@Transactional
class EventService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val people: PeopleApi, private val finance: FinanceApi,
    private val charges: ChargeAdjustments, private val notifications: NotificationApi, private val audit: AuditTrail,
) {
    private data class Row(
        val id: UUID, val branchId: UUID, val kind: String, val title: LocalizedText, val description: LocalizedText?, val startsAt: Instant, val endsAt: Instant?, val location: String?,
        val fee: Long, val currency: String, val requiresConsent: Boolean, val deadline: Instant?, val classes: List<UUID>, val capacity: Int?, val cancelled: Boolean,
    )

    private fun rows(tail: String, vararg args: Any): List<Row> = jdbc.query(
        """select id, branch_id, kind, title::text as title, description::text as description, starts_at, ends_at, location, fee_minor, currency, requires_consent, consent_deadline,
                  audience_class_ids::text as classes, capacity, cancelled_at from addon_events.event $tail""",
        { rs, _ ->
            Row(
                rs.uuid("id")!!, rs.uuid("branch_id")!!, rs.getString("kind"), json.text(rs.getString("title")), rs.getString("description")?.let { json.text(it) }, rs.at("starts_at")!!, rs.at("ends_at"),
                rs.getString("location"), rs.getLong("fee_minor"), rs.getString("currency").trim(), rs.getBoolean("requires_consent"), rs.at("consent_deadline"), json.ids(rs.getString("classes")),
                rs.getObject("capacity") as Int?, rs.getTimestamp("cancelled_at") != null,
            )
        },
        *args,
    )

    private fun seatsTaken(eventId: UUID): Int = jdbc.queryForObject("select count(*) from addon_events.consent where event_id = ? and consent", Int::class.java, eventId)!!

    private fun consents(eventId: UUID, students: Collection<UUID>?): List<ConsentDto> = jdbc.query(
        "select student_id, consent, note, invoice_id, answered_at from addon_events.consent where event_id = ? order by answered_at",
        { rs, _ -> ConsentDto(rs.uuid("student_id")!!, null, rs.getBoolean("consent"), rs.getString("note"), rs.uuid("invoice_id"), null, rs.at("answered_at")) }, eventId,
    ).filter { students == null || it.studentId in students }.map { c -> c.copy(paid = c.invoiceId?.let { finance.isPaid(it) }) }

    private fun dto(r: Row, children: List<UUID>): SchoolEventDto = SchoolEventDto(
        r.id, r.branchId, r.kind, r.title, r.description, r.startsAt, r.endsAt, r.location, if (r.fee > 0) Amount(r.fee, r.currency) else null, r.requiresConsent, r.deadline, r.classes, r.capacity,
        r.capacity?.let { maxOf(0, it - seatsTaken(r.id)) }, r.cancelled, children, if (children.isEmpty()) emptyList() else consents(r.id, children),
    )

    /** Which of the family's children the event is for. */
    private fun children(r: Row, family: Set<UUID>, branches: Map<UUID, UUID>, classes: Map<UUID, UUID>): List<UUID> =
        family.filter { branches[it] == r.branchId && (r.classes.isEmpty() || classes[it] in r.classes) }

    /** Events from a month ago on; families see those for their children, staff those of their branches. */
    @Transactional(readOnly = true)
    fun list(): List<SchoolEventDto> {
        val all = rows("where starts_at > ? order by starts_at limit 500", ts(access.now().minusSeconds(30L * 86_400)))
        val family = access.family() ?: return all.filter { access.inBranch(it.branchId) }.map { dto(it, emptyList()) }
        val branches = people.studentBranches(family)
        val classes = people.currentClasses(family)
        return all.mapNotNull { r -> children(r, family, branches, classes).takeIf { it.isNotEmpty() }?.let { dto(r, it) } }
    }

    fun create(b: SchoolEventDto): SchoolEventDto {
        val branch = access.branch(b.branchId)
        if (b.kind !in setOf("EVENT", "TRIP", "MEETING", "COMPETITION")) throw DomainException("invalid-kind", "Unknown event kind ${b.kind}")
        if (!b.startsAt.isAfter(access.now())) throw DomainException("starts-in-past", "The event must start in the future")
        if (b.endsAt != null && !b.endsAt.isAfter(b.startsAt)) throw DomainException("invalid-range", "The event ends before it starts")
        if (b.consentDeadline != null && b.consentDeadline.isAfter(b.startsAt)) throw DomainException("invalid-deadline", "The deadline is after the start")
        if (b.capacity != null && b.capacity < 1) throw DomainException("invalid-capacity", "The capacity is at least 1")
        if (b.fee != null && (b.fee.amountMinor < 0 || b.fee.currency != access.currency())) throw DomainException("invalid-amount", "The fee is zero or more in ${access.currency()}")
        access.requireClasses(branch, b.audienceClassIds)
        val fee = b.fee?.amountMinor ?: 0
        val id = Ids.newId()
        jdbc.update(
            """insert into addon_events.event (id, tenant_id, branch_id, kind, title, description, starts_at, ends_at, location, fee_minor, currency, requires_consent, consent_deadline, audience_class_ids, capacity, created_at, created_by)
               values (?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)""",
            id, tenant(), branch, b.kind, json.writeValueAsString(b.title), b.description?.let { json.writeValueAsString(it) }, ts(b.startsAt), b.endsAt?.let(::ts), b.location?.trim(), fee, access.currency(),
            // Nobody is charged, or taken off the premises, without a guardian's yes.
            b.requiresConsent ?: false || fee > 0 || b.kind == "TRIP", b.consentDeadline?.let(::ts), json.writeValueAsString(b.audienceClassIds), b.capacity, ts(access.now()), user(),
        )
        audit.record("events.event.create", "SchoolEvent", id, after = mapOf("kind" to b.kind, "fee" to fee))
        tell(id, branch, b.audienceClassIds, b.title, b.startsAt)
        return dto(rows("where id = ?", id).single(), emptyList())
    }

    private fun tell(id: UUID, branch: UUID, classes: List<UUID>, title: LocalizedText, startsAt: Instant) {
        val users = people.guardianUsers(access.studentsOf(branch, classes)).values.flatten().distinct()
        if (users.isEmpty()) return
        notifications.notify(
            NotificationRequest(users, "events.created", NotificationCategory.ANNOUNCEMENT, mapOf("event.title" to title.ar, "startsAt" to access.shown(startsAt)), dedupKey = "event:$id", deepLink = "taallam://events/$id"),
        )
    }

    private fun row(id: UUID, lock: Boolean = false): Row = rows("where id = ?" + if (lock) " for update" else "", id).firstOrNull() ?: throw NotFoundException("SchoolEvent", id)

    /** Staff: who answered what. */
    @Transactional(readOnly = true)
    fun consentsOf(id: UUID): List<ConsentDto> {
        val r = row(id)
        if (!access.inBranch(r.branchId)) throw NotFoundException("SchoolEvent", id)
        val list = consents(id, null)
        val names = access.names(list.map { it.studentId })
        return list.map { it.copy(studentName = names[it.studentId]) }
    }

    /** A guardian answers for a child, and may change the answer until the deadline while nothing was paid. */
    fun answer(id: UUID, b: ConsentBody): ConsentDto {
        // The event row is locked, so the last seat goes to one child only.
        val r = row(id, lock = true)
        val family = access.family() ?: emptySet()
        if (b.studentId !in family || b.studentId !in children(r, setOf(b.studentId), people.studentBranches(listOf(b.studentId)), people.currentClasses(listOf(b.studentId)))) throw NotFoundException("SchoolEvent", id)
        if (r.cancelled) throw ConflictException("event-cancelled", "The event was cancelled")
        if (!r.requiresConsent) throw DomainException("consent-not-needed", "This event needs no reply")
        if (!access.now().isBefore(r.deadline ?: r.startsAt)) throw DomainException("deadline-passed", "The time to reply has passed")
        data class Old(val consent: Boolean, val invoice: UUID?, val round: Int)
        val old = jdbc.query("select consent, invoice_id, round from addon_events.consent where event_id = ? and student_id = ?", { rs, _ -> Old(rs.getBoolean("consent"), rs.uuid("invoice_id"), rs.getInt("round")) }, id, b.studentId).firstOrNull()
        var invoice = old?.invoice
        var round = old?.round ?: 1
        if (b.consent && old?.consent != true) {
            if (r.capacity != null && seatsTaken(id) >= r.capacity) throw DomainException("event-full", "No seats are left")
            if (r.fee > 0) {
                if (old != null) round++
                // Due by the deadline at the latest, never in the past.
                val due = maxOf(access.today(), LocalDate.ofInstant(r.deadline ?: r.startsAt, access.zone()))
                invoice = finance.charge(ChargeRequest(b.studentId, "EVENT", r.title, r.fee, r.currency, due, "event:$id:${b.studentId}:$round"))
            }
        } else if (!b.consent && old?.invoice != null) {
            if (!charges.cancelCharge(old.invoice, "Consent withdrawn")) throw ConflictException("event-paid", "The fee was paid. Ask the school for a refund")
            invoice = null
        }
        jdbc.update(
            """insert into addon_events.consent (id, tenant_id, event_id, student_id, consent, note, invoice_id, round, answered_at, answered_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               on conflict (event_id, student_id) do update set consent = excluded.consent, note = excluded.note, invoice_id = excluded.invoice_id, round = excluded.round, answered_at = excluded.answered_at, answered_by = excluded.answered_by""",
            Ids.newId(), tenant(), id, b.studentId, b.consent, b.note?.trim()?.take(500), invoice, round, ts(access.now()), user(),
        )
        audit.record("events.consent.answer", "SchoolEvent", id, after = mapOf("studentId" to b.studentId, "consent" to b.consent))
        return consents(id, listOf(b.studentId)).single()
    }

    /** Cancels an event: unpaid fees are cancelled, and a refund is requested for each paid one (a second person approves it). */
    fun cancel(id: UUID, reason: String): SchoolEventDto {
        if (reason.isBlank()) throw DomainException("reason-required", "Say why the event is cancelled")
        val r = row(id, lock = true)
        if (!access.inBranch(r.branchId)) throw NotFoundException("SchoolEvent", id)
        if (r.cancelled) throw ConflictException("event-cancelled", "The event was already cancelled")
        consents(id, null).mapNotNull { it.invoiceId }.forEach { if (!charges.cancelCharge(it, reason)) charges.requestRefund(it, charges.paidMinor(it), reason) }
        jdbc.update("update addon_events.event set cancelled_at = ? where id = ?", ts(access.now()), id)
        audit.record("events.event.cancel", "SchoolEvent", id, after = mapOf("reason" to reason))
        return dto(row(id), emptyList())
    }
}
