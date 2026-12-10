package app.taallam.booking.internal

import app.taallam.finance.ChargeAdjustments
import app.taallam.finance.ChargeRequest
import app.taallam.finance.FinanceApi
import app.taallam.identity.IdentityApi
import app.taallam.identity.IdentitySignup
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.event.EventListener
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.math.RoundingMode
import java.sql.ResultSet
import java.time.Duration
import java.time.Instant
import java.util.UUID

data class BookBody(val sessionId: UUID, val offeringId: UUID? = null, val learnerId: UUID? = null, val payAt: String? = null)

data class CheckInBody(val bookingId: UUID? = null, val qrPayload: String? = null)

data class BookingRow(
    val id: UUID, val packageId: UUID, val sessionId: UUID, val offeringId: UUID, val learnerId: UUID, val learnerType: String, val bookedBy: UUID?,
    val status: String, val payAt: String, val holdExpiresAt: Instant?, val waitlistedAt: Instant?, val invoiceId: UUID?, val priceMinor: Long,
    val currency: String, val shareMinor: Long, val refundMinor: Long, val cancelReason: String?, val createdAt: Instant,
)

/** Live statuses: the row holds a seat or a waitlist place. */
val LIVE = setOf("HELD", "CONFIRMED", "WAITLISTED")

/**
 * Seats (R26.3): a booking holds a seat for 10 minutes until it is paid online, is confirmed at once when paid at the
 * centre or free, and joins the waitlist when the session is full. Every change to a session's seats runs under the
 * session's row lock, so two learners never take the last seat and the waitlist is promoted in order.
 */
@Service
@Transactional
class BookingService(
    private val jdbc: JdbcTemplate,
    private val store: TutoringStore,
    private val access: TutoringAccess,
    private val calendar: TutoringCalendar,
    private val finance: FinanceApi,
    private val adjustments: ChargeAdjustments,
    private val signup: IdentitySignup,
    private val identity: IdentityApi,
    private val people: PeopleApi,
    private val notifications: NotificationApi,
    private val signer: CheckInSigner,
    private val audit: AuditTrail,
    @Value("\${taallam.tutoring.hold-minutes:10}") private val holdMinutes: Long,
    @Value("\${taallam.tutoring.promotion-hold-minutes:120}") private val promotionHoldMinutes: Long,
    @Value("\${taallam.tutoring.check-in-opens-minutes:60}") private val checkInOpensMinutes: Long,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    private val cols = """id, package_id, session_id, offering_id, learner_id, learner_type, booked_by, status, pay_at, hold_expires_at, waitlisted_at, invoice_id,
        price_minor, currency, share_minor, refund_minor, cancel_reason, created_at"""

    private fun row(rs: ResultSet) = BookingRow(
        rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getObject(4, UUID::class.java),
        rs.getObject(5, UUID::class.java), rs.getString(6), rs.getObject(7, UUID::class.java), rs.getString(8), rs.getString(9),
        rs.getTimestamp(10)?.toInstant(), rs.getTimestamp(11)?.toInstant(), rs.getObject(12, UUID::class.java), rs.getLong(13), rs.getString(14).trim(),
        rs.getLong(15), rs.getLong(16), rs.getString(17), rs.getTimestamp(18).toInstant(),
    )

    fun rows(where: String, vararg args: Any?): List<BookingRow> =
        jdbc.query("select $cols from booking.booking where deleted_at is null $where", { rs, _ -> row(rs) }, *args)

    private fun booking(id: UUID) = rows("and id = ?", id).firstOrNull() ?: throw NotFoundException("Booking", id)

    /** Runs finance calls as the system, in this transaction: the booking rules above have already decided who may act. */
    private fun <T> sys(block: () -> T): T = TaallamContext.runAsTenant(tenant(), TaallamContext.require().userId, block)

    // ───────────────────────── booking ─────────────────────────

    fun book(b: BookBody, idempotencyKey: String?): BookingDto {
        val key = idempotencyKey?.trim()?.takeIf { it.isNotEmpty() } ?: throw DomainException("idempotency-key-required", "Send an Idempotency-Key header")
        val user = TaallamContext.require().requireUser()
        rows("and idempotency_key = ?", key).let { previous ->
            if (previous.isNotEmpty()) {
                if (previous.any { it.bookedBy != user }) throw ConflictException("idempotency-key-reused", "This Idempotency-Key was used for another booking")
                return dto(previous.firstOrNull { it.sessionId == b.sessionId } ?: previous.first())
            }
        }
        val payAt = b.payAt ?: "ONLINE"
        if (payAt !in setOf("ONLINE", "CENTER")) throw DomainException("invalid-pay-at", "payAt is ONLINE or CENTER")
        val first = store.lockSession(b.sessionId) ?: throw NotFoundException("TutoringSession", b.sessionId)
        val o = store.offering(first.offeringId) ?: throw NotFoundException("TutoringSession", b.sessionId)
        if (b.offeringId != null && b.offeringId != o.id) throw DomainException("offering-mismatch", "The session belongs to another offering")
        val (learnerId, type) = access.learnerFor(b.learnerId, o.branchId)
        val now = calendar.now()
        if (o.status != "ACTIVE" || first.status != "SCHEDULED" || !first.startsAt.isAfter(now)) throw DomainException("session-closed", "This session is no longer open for booking")
        if (type == "EXTERNAL") {
            if (!o.openToExternal) throw DomainException("not-open-to-external", "This offering is for the school's own students")
            val learner = access.external(learnerId)!!
            if (learner.isMinor(calendar.today()) && !(learner.guardianConsentId != null && signup.hasConsent(learner.userId, "TUTORING"))) {
                throw DomainException("guardian-consent-required", "A guardian must agree before a learner under 18 books")
            }
            // Finance bills the learner in the branch they now study at, so that branch's cashier sees the invoice.
            jdbc.update("update booking.external_learner set home_branch_id = ? where id = ? and home_branch_id <> ?", o.branchId, learnerId, o.branchId)
        }
        // A monthly package books the rest of the session's month; a per-session offering books one session.
        val sessions = if (o.pricing == "MONTHLY") {
            val (_, end) = calendar.monthRange(calendar.month(first.startsAt))
            store.sessions("and offering_id = ? and status = 'SCHEDULED' and starts_at >= ? and starts_at < ?", o.id, ts(first.startsAt), ts(end))
                .onEach { if (it.id != first.id) store.lockSession(it.id) }
        } else listOf(first)
        val already = rows("and learner_id = ? and status in ('HELD', 'CONFIRMED', 'WAITLISTED') and session_id in (${sessions.joinToString(",") { "?" }})", learnerId, *sessions.map { it.id }.toTypedArray())
        if (already.isNotEmpty()) throw ConflictException("already-booked", "The learner already has a seat or a waitlist place in this session", mapOf("bookingId" to already.first().id))
        val seats = sessions.all { store.waitlisted(it.id) == 0 && store.taken(it.id, now) < o.capacity }
        val packageId = Ids.newId()
        val prices = split(o.priceMinor, sessions.size)
        val status = when {
            !seats -> "WAITLISTED"
            o.priceMinor == 0L || payAt == "CENTER" -> "CONFIRMED"
            else -> "HELD"
        }
        val hold = if (status == "HELD") now.plus(Duration.ofMinutes(holdMinutes)) else null
        val invoice = if (status != "WAITLISTED") charge(o, packageId, learnerId, first) else null
        sessions.forEachIndexed { i, s ->
            jdbc.update(
                """insert into booking.booking(id, tenant_id, package_id, session_id, offering_id, learner_id, learner_type, booked_by, status, pay_at, hold_expires_at,
                     waitlisted_at, invoice_id, price_minor, currency, share_minor, idempotency_key, created_at, created_by, updated_at, updated_by)
                   values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                Ids.newId(), tenant(), packageId, s.id, o.id, learnerId, type, user, status, payAt, hold?.let { ts(it) }, if (status == "WAITLISTED") ts(now) else null,
                invoice, prices[i], o.currency, share(prices[i], o.sharePct), key, ts(now), user, ts(now), user,
            )
        }
        val mine = rows("and package_id = ? and session_id = ?", packageId, first.id).single()
        audit.record("tutoring.booking.create", "Booking", mine.id, after = mapOf("status" to status, "sessions" to sessions.size, "learnerType" to type))
        return dto(mine)
    }

    private fun charge(o: OfferingRow, packageId: UUID, learnerId: UUID, first: SessionRow): UUID? {
        if (o.priceMinor == 0L) return null
        return sys {
            finance.charge(
                ChargeRequest(
                    learnerId, "TUTORING", o.title, o.priceMinor, o.currency, first.startsAt.atZone(calendar.zone()).toLocalDate(), "tutoring:$packageId",
                ),
            )
        }
    }

    /** Splits a package price over its sessions; the first sessions take the remainder so the parts add up. */
    fun split(total: Long, n: Int): List<Long> = List(n) { i -> total / n + if (i < total % n) 1 else 0 }

    fun share(price: Long, pct: BigDecimal): Long = BigDecimal.valueOf(price).multiply(pct).divide(BigDecimal(100), 0, RoundingMode.HALF_UP).toLong()

    // ───────────────────────── waitlist ─────────────────────────

    /**
     * Fills free seats of [sessionId] from its waitlist, oldest first; a package is promoted only when every one of its
     * sessions has a seat. Promoted learners get a longer hold to pay, and a notification. Caller holds the session lock.
     */
    fun promote(sessionId: UUID): Int {
        val s = store.session(sessionId) ?: return 0
        val o = store.offering(s.offeringId) ?: return 0
        val now = calendar.now()
        if (s.status != "SCHEDULED" || !s.startsAt.isAfter(now)) return 0
        var promoted = 0
        val packages = jdbc.queryForList(
            "select package_id from booking.booking where session_id = ? and status = 'WAITLISTED' and deleted_at is null order by waitlisted_at, created_at, id",
            UUID::class.java, sessionId,
        ).filterNotNull()
        for (p in packages) {
            if (store.taken(sessionId, now) >= o.capacity) break
            val rows = rows("and package_id = ? and status = 'WAITLISTED'", p)
            val others = rows.map { it.sessionId }.filter { it != sessionId }.sorted()
            others.forEach { store.lockSession(it) }
            if (others.any { store.taken(it, now) >= o.capacity }) continue
            val first = rows.minBy { r -> store.session(r.sessionId)!!.startsAt }
            val firstSession = store.session(first.sessionId)!!
            val status = if (o.priceMinor == 0L || first.payAt == "CENTER") "CONFIRMED" else "HELD"
            val hold = if (status == "HELD") now.plus(Duration.ofMinutes(promotionHoldMinutes)).coerceAtMost(firstSession.startsAt) else null
            val invoice = if (o.priceMinor == 0L) null else sys {
                finance.charge(
                    ChargeRequest(first.learnerId, "TUTORING", o.title, rows.sumOf { it.priceMinor }, o.currency, firstSession.startsAt.atZone(calendar.zone()).toLocalDate(), "tutoring:$p"),
                )
            }
            jdbc.update(
                "update booking.booking set status = ?, hold_expires_at = ?, promoted_at = ?, invoice_id = ?, version = version + 1, updated_at = ? where package_id = ? and status = 'WAITLISTED'",
                status, hold?.let { ts(it) }, ts(now), invoice, ts(now), p,
            )
            promoted++
            audit.record("tutoring.booking.promote", "Booking", first.id, after = mapOf("status" to status))
            notify(first, o, firstSession, "tutoring.waitlist-promoted", mapOf("holdUntil" to (hold?.let { calendar.label(it, "ar") } ?: "")))
        }
        return promoted
    }

    // ───────────────────────── cancellation ─────────────────────────

    /**
     * Cancels a booking (the whole package's sessions that have not started) under the offering's policy (R26.4): a full
     * refund up to `fullRefundHoursBefore` the first remaining session, a partial one up to `partialRefundHoursBefore`,
     * none after. Paid money is refunded through a finance reversal; an unpaid invoice is voided.
     */
    fun cancel(id: UUID): BookingDto {
        val b = booking(id)
        val o = store.offering(b.offeringId)!!
        val own = access.ownLearners()
        if (own != null) { if (b.learnerId !in own) throw NotFoundException("Booking", id) } else access.requireStaffOf(o.branchId)
        val now = calendar.now()
        val pkg = rows("and package_id = ?", b.packageId)
        pkg.map { it.sessionId }.distinct().sorted().forEach { store.lockSession(it) }
        val starts = pkg.associate { it.sessionId to store.session(it.sessionId)!!.startsAt }
        val open = rows("and package_id = ? and status in ('HELD', 'CONFIRMED', 'WAITLISTED')", b.packageId).filter { starts[it.sessionId]!!.isAfter(now) }
        if (open.isEmpty()) {
            if (b.status == "CANCELLED") return dto(b)
            throw DomainException("too-late", "The session has started; it can no longer be cancelled")
        }
        val firstStart = open.minOf { starts[it.sessionId]!! }
        val hours = Duration.between(now, firstStart).toMinutes() / 60.0
        val pct = when {
            hours >= o.fullRefundHours -> BigDecimal(100)
            hours >= o.partialRefundHours -> o.partialRefundPct
            else -> BigDecimal.ZERO
        }
        val refunds = settle(open, pct, if (own != null) "LEARNER" else "STAFF", "Tutoring booking cancelled (${pct.stripTrailingZeros().toPlainString()}%)")
        open.map { it.sessionId }.distinct().forEach { promote(it) }
        audit.record("tutoring.booking.cancel", "Booking", id, after = mapOf("sessions" to open.size, "refundPct" to pct, "refund" to refunds))
        return dto(booking(id))
    }

    /**
     * Marks [open] rows of one package cancelled with [reason] and refunds [pct] percent of their price from what was paid
     * (never more). Voids the invoice when nothing was paid and no seat of the package remains. Returns the refund.
     */
    private fun settle(open: List<BookingRow>, pct: BigDecimal, reason: String, note: String): Long {
        if (open.isEmpty()) return 0
        val now = calendar.now()
        val invoice = open.first().invoiceId
        val paid = invoice?.let { sys { adjustments.paidMinor(it) } } ?: 0L
        val wanted = open.filter { it.status != "WAITLISTED" }.associate { it.id to percent(it.priceMinor, pct) }
        var left = minOf(paid, wanted.values.sum())
        val total = left
        open.forEach { r ->
            val give = minOf(left, wanted[r.id] ?: 0L)
            left -= give
            jdbc.update(
                "update booking.booking set status = 'CANCELLED', cancel_reason = ?, cancelled_at = ?, refund_minor = ?, hold_expires_at = null, version = version + 1, updated_at = ?, updated_by = ? where id = ?",
                reason, ts(now), give, ts(now), TaallamContext.require().userId, r.id,
            )
        }
        if (invoice != null) {
            if (total > 0) adjustments.requestRefund(invoice, total, note)
            val remaining = rows("and package_id = ? and status <> 'CANCELLED'", open.first().packageId)
            if (paid == 0L && remaining.isEmpty()) sys { adjustments.cancelCharge(invoice, note) }
        }
        return total
    }

    private fun percent(minor: Long, pct: BigDecimal) = BigDecimal.valueOf(minor).multiply(pct).divide(BigDecimal(100), 0, RoundingMode.HALF_UP).toLong()

    /** Cancels a session for everyone booked (staff): full refunds, the waitlist cleared, learners notified. */
    fun cancelSession(sessionId: UUID): SessionDto {
        val s = store.lockSession(sessionId) ?: throw NotFoundException("TutoringSession", sessionId)
        val o = store.offering(s.offeringId)!!
        access.requireStaffOf(o.branchId)
        if (s.status == "CANCELLED") return sessionDto(s, o)
        if (s.status != "SCHEDULED" || !s.startsAt.isAfter(calendar.now())) throw DomainException("session-closed", "Only upcoming sessions can be cancelled")
        jdbc.update("update booking.session set status = 'CANCELLED', version = version + 1, updated_at = ?, updated_by = ? where id = ?", ts(calendar.now()), TaallamContext.require().userId, sessionId)
        val live = rows("and session_id = ? and status in ('HELD', 'CONFIRMED', 'WAITLISTED')", sessionId)
        live.groupBy { it.packageId }.forEach { (_, rs) -> settle(rs, BigDecimal(100), "SESSION_CANCELLED", "Tutoring session cancelled") }
        live.filter { it.status != "WAITLISTED" }.forEach { notify(it, o, s, "tutoring.session-cancelled", emptyMap()) }
        audit.record("tutoring.session.cancel", "TutoringSession", sessionId, after = mapOf("bookings" to live.size))
        return sessionDto(store.session(sessionId)!!, o)
    }

    private fun sessionDto(s: SessionRow, o: OfferingRow) = SessionDto(s.id, o.id, s.startsAt, s.endsAt, s.roomId, s.onlineUrl, 0, 0, s.status)

    // ───────────────────────── payment and check-in ─────────────────────────

    /** A paid invoice confirms its held seats; paid after the hold ran out, the seat comes back if one is free. */
    fun invoicePaid(invoiceId: UUID) {
        val list = rows("and invoice_id = ?", invoiceId)
        if (list.isEmpty()) return
        val o = store.offering(list.first().offeringId)!!
        val now = calendar.now()
        list.map { it.sessionId }.distinct().sorted().forEach { store.lockSession(it) }
        val held = list.filter { it.status == "HELD" }
        val expired = list.filter { it.status == "CANCELLED" && it.cancelReason == "HOLD_EXPIRED" }
        val sessions = list.associate { it.sessionId to store.session(it.sessionId)!! }
        if (held.isNotEmpty()) {
            jdbc.update("update booking.booking set status = 'CONFIRMED', hold_expires_at = null, version = version + 1, updated_at = ? where invoice_id = ? and status = 'HELD'", ts(now), invoiceId)
            val first = held.minBy { sessions[it.sessionId]!!.startsAt }
            notify(first, o, sessions[first.sessionId]!!, "tutoring.booking-confirmed", emptyMap())
        } else if (expired.isNotEmpty()) {
            val future = expired.filter { sessions[it.sessionId]!!.let { s -> s.status == "SCHEDULED" && s.startsAt.isAfter(now) } }
            val free = future.isNotEmpty() && future.size == expired.size && future.all { store.taken(it.sessionId, now) < o.capacity }
            if (free) {
                jdbc.update(
                    "update booking.booking set status = 'CONFIRMED', cancel_reason = null, cancelled_at = null, version = version + 1, updated_at = ? where invoice_id = ? and status = 'CANCELLED' and cancel_reason = 'HOLD_EXPIRED'",
                    ts(now), invoiceId,
                )
                val first = future.minBy { sessions[it.sessionId]!!.startsAt }
                notify(first, o, sessions[first.sessionId]!!, "tutoring.booking-confirmed", emptyMap())
            } else {
                jdbc.update("update booking.booking set cancel_reason = 'PAID_AFTER_EXPIRY', version = version + 1, updated_at = ? where invoice_id = ? and cancel_reason = 'HOLD_EXPIRED'", ts(now), invoiceId)
                val staff = identity.usersWithRoles(setOf("accountant", "branch-manager"), o.branchId)
                if (staff.isNotEmpty()) {
                    notifications.notify(
                        NotificationRequest(
                            staff, "tutoring.refund-due", NotificationCategory.TUTORING,
                            mapOf("offering.title" to o.title.ar, "learner.name" to (names(listOf(expired.first())).values.firstOrNull() ?: "")),
                            "tutoring:refund-due:$invoiceId", payload = mapOf("invoiceId" to invoiceId.toString()),
                        ),
                    )
                }
                audit.record("tutoring.booking.paid-after-expiry", "Booking", expired.first().id, after = mapOf("invoiceId" to invoiceId))
            }
        }
    }

    /** QR or manual check-in at the door (R26.3); a seat still to be paid at the centre is sent to the cashier first. */
    fun checkIn(b: CheckInBody): BookingDto {
        val id = when {
            !b.qrPayload.isNullOrBlank() -> signer.verify(b.qrPayload).also { if (it.t != tenant()) throw DomainException("invalid-qr", "The booking code is not valid") }.b
            b.bookingId != null -> b.bookingId
            else -> throw DomainException("booking-required", "Scan the booking code or choose the booking")
        }
        val method = if (!b.qrPayload.isNullOrBlank()) "QR" else "MANUAL"
        val r = booking(id)
        val o = store.offering(r.offeringId)!!
        if (!access.seesOffering(o.branchId, o.teacherId)) throw NotFoundException("Booking", id)
        store.lockSession(r.sessionId)
        val current = booking(id)
        if (current.status == "ATTENDED") return dto(current)
        val s = store.session(r.sessionId)!!
        val now = calendar.now()
        when (current.status) {
            "CONFIRMED" -> Unit
            "HELD" -> throw DomainException("payment-due", "The seat is held until it is paid", mapOf("invoiceId" to current.invoiceId))
            else -> throw DomainException("not-checkable", "This booking is ${current.status.lowercase()}")
        }
        if (s.status == "CANCELLED") throw DomainException("not-checkable", "The session was cancelled")
        if (now.isBefore(s.startsAt.minus(Duration.ofMinutes(checkInOpensMinutes))) || now.isAfter(s.endsAt)) {
            throw DomainException("outside-session", "Check-in opens $checkInOpensMinutes minutes before the session and closes at its end")
        }
        if (current.invoiceId != null && !finance.isPaid(current.invoiceId)) {
            throw DomainException("payment-due", "Collect the payment before check-in", mapOf("invoiceId" to current.invoiceId))
        }
        val user = TaallamContext.require().requireUser()
        jdbc.update("update booking.booking set status = 'ATTENDED', version = version + 1, updated_at = ?, updated_by = ? where id = ?", ts(now), user, id)
        jdbc.update("insert into booking.check_in(booking_id, tenant_id, at, by_user_id, method) values (?, ?, ?, ?, ?) on conflict do nothing", id, tenant(), ts(now), user, method)
        audit.record("tutoring.booking.check-in", "Booking", id, after = mapOf("method" to method))
        return dto(booking(id))
    }

    // ───────────────────────── sweeps ─────────────────────────

    /** Expires unpaid holds (and promotes the waitlist into the freed seats), then closes sessions that have ended. */
    fun sweep(): Int {
        val now = calendar.now()
        var changed = 0
        val expired = rows("and status = 'HELD' and hold_expires_at <= ?", ts(now))
        expired.groupBy { it.packageId }.forEach { (_, rs) ->
            rs.map { it.sessionId }.distinct().sorted().forEach { store.lockSession(it) }
            val invoice = rs.first().invoiceId
            if (invoice != null && finance.isPaid(invoice)) { invoicePaid(invoice); return@forEach }
            jdbc.update(
                "update booking.booking set status = 'CANCELLED', cancel_reason = 'HOLD_EXPIRED', cancelled_at = ?, hold_expires_at = null, version = version + 1, updated_at = ? where package_id = ? and status = 'HELD'",
                ts(now), ts(now), rs.first().packageId,
            )
            if (invoice != null && adjustments.paidMinor(invoice) == 0L) adjustments.cancelCharge(invoice, "Tutoring seat hold expired")
            rs.map { it.sessionId }.distinct().forEach { promote(it) }
            changed += rs.size
        }
        val ended = store.sessions("and status = 'SCHEDULED' and ends_at <= ?", ts(now))
        ended.forEach { s ->
            store.lockSession(s.id)
            jdbc.update("update booking.session set status = 'COMPLETED', version = version + 1, updated_at = ? where id = ?", ts(now), s.id)
            changed += jdbc.update("update booking.booking set status = 'NO_SHOW', version = version + 1, updated_at = ? where session_id = ? and status = 'CONFIRMED'", ts(now), s.id)
            changed += jdbc.update(
                "update booking.booking set status = 'CANCELLED', cancel_reason = 'SESSION_ENDED', cancelled_at = ?, hold_expires_at = null, version = version + 1, updated_at = ? where session_id = ? and status in ('HELD', 'WAITLISTED')",
                ts(now), ts(now), s.id,
            )
        }
        if (changed > 0) log.debug("Tutoring sweep changed {} bookings", changed)
        return changed
    }

    // ───────────────────────── reads ─────────────────────────

    @Transactional(readOnly = true)
    fun list(sessionId: UUID?, mine: Boolean?): List<BookingDto> {
        val own = access.ownLearners()
        val list = when {
            sessionId != null -> {
                val s = store.session(sessionId) ?: throw NotFoundException("TutoringSession", sessionId)
                val o = store.offering(s.offeringId)!!
                when {
                    own != null || mine == true -> rows("and session_id = ? and learner_id in (${(own ?: emptySet()).ifEmpty { setOf(Ids.newId()) }.joinToString(",") { "?" }})", sessionId, *(own ?: emptySet()).ifEmpty { setOf(Ids.newId()) }.toTypedArray())
                    access.seesOffering(o.branchId, o.teacherId) -> rows("and session_id = ? order by created_at", sessionId)
                    else -> throw NotFoundException("TutoringSession", sessionId)
                }
            }
            own != null -> if (own.isEmpty()) emptyList() else rows("and learner_id in (${own.joinToString(",") { "?" }}) order by created_at desc limit 500", *own.toTypedArray())
            mine == true -> emptyList()
            else -> {
                val since = calendar.now().minus(Duration.ofDays(90))
                rows("and created_at >= ? order by created_at desc limit 2000", ts(since)).filter { r ->
                    store.offering(r.offeringId)?.let { access.seesOffering(it.branchId, it.teacherId) } ?: false
                }.take(500)
            }
        }
        return dtos(list)
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): BookingDto {
        val b = booking(id)
        val own = access.ownLearners()
        val o = store.offering(b.offeringId)!!
        if (own != null) { if (b.learnerId !in own) throw NotFoundException("Booking", id) } else if (!access.seesOffering(o.branchId, o.teacherId)) throw NotFoundException("Booking", id)
        return dto(b)
    }

    fun dto(b: BookingRow): BookingDto = dtos(listOf(b)).single()

    private fun names(list: List<BookingRow>): Map<UUID, String> {
        val out = HashMap<UUID, String>()
        list.filter { it.learnerType == "EXTERNAL" }.map { it.learnerId }.distinct().forEach { id -> access.external(id)?.let { out[id] = it.fullName } }
        val students = list.filter { it.learnerType == "STUDENT" }.map { it.learnerId }.distinct()
        if (students.isNotEmpty()) people.studentSummaries(students).forEach { out[it.id] = it.fullName.ar }
        return out
    }

    fun dtos(list: List<BookingRow>): List<BookingDto> {
        if (list.isEmpty()) return emptyList()
        val names = names(list)
        val offerings = list.map { it.offeringId }.distinct().associateWith { store.offering(it)!! }
        val sessions = list.map { it.sessionId }.distinct().associateWith { store.session(it)!! }
        val paid = list.mapNotNull { it.invoiceId }.distinct().associateWith { finance.isPaid(it) }
        val sizes = list.map { it.packageId }.distinct().associateWith { p -> jdbc.queryForObject("select count(*) from booking.booking where package_id = ?", Int::class.java, p) ?: 1 }
        return list.map { b ->
            val s = sessions[b.sessionId]!!
            val o = offerings[b.offeringId]!!
            val position = if (b.status == "WAITLISTED") (jdbc.queryForObject(
                "select count(*) from booking.booking where session_id = ? and status = 'WAITLISTED' and deleted_at is null and (waitlisted_at, created_at, id) < (?, ?, ?)",
                Int::class.java, b.sessionId, ts(b.waitlistedAt!!), ts(b.createdAt), b.id,
            ) ?: 0) + 1 else null
            val live = b.status == "CONFIRMED" || b.status == "ATTENDED"
            BookingDto(
                b.id, b.sessionId, b.offeringId, b.learnerId, b.learnerType, names[b.learnerId], b.status, b.payAt, b.holdExpiresAt, position, b.invoiceId,
                MoneyDto(b.priceMinor, b.currency), b.invoiceId?.let { paid[it] } ?: (b.priceMinor == 0L), if (live) signer.sign(CheckInSigner.Claims(tenant(), b.id)) else null,
                if (b.status == "CANCELLED") MoneyDto(b.refundMinor, b.currency) else null, b.cancelReason, o.title, s.startsAt, s.endsAt,
                s.onlineUrl.takeIf { live }, sizes[b.packageId] ?: 1,
            )
        }
    }

    // ───────────────────────── notifications ─────────────────────────

    /** Accounts to tell about a learner's booking: the learner (and guardian) for external learners; student and guardians otherwise. */
    fun learnerUsers(learnerId: UUID, type: String): Set<UUID> = if (type == "EXTERNAL") {
        access.external(learnerId)?.let { setOfNotNull(it.userId, it.guardianUserId) }.orEmpty()
    } else {
        (listOfNotNull(people.studentUsers(listOf(learnerId))[learnerId]) + people.guardianUsers(listOf(learnerId))[learnerId].orEmpty()).toSet()
    }

    private fun notify(b: BookingRow, o: OfferingRow, s: SessionRow, event: String, extra: Map<String, String>) {
        val users = learnerUsers(b.learnerId, b.learnerType)
        if (users.isEmpty()) return
        runCatching {
            notifications.notify(
                NotificationRequest(
                    users, event, NotificationCategory.TUTORING,
                    mapOf("offering.title" to o.title.ar, "session.startsAt" to calendar.label(s.startsAt, "ar")) + extra,
                    "$event:${b.packageId}:${b.sessionId}:${calendar.now().epochSecond / 60}", deepLink = "taallam://tutoring/bookings/${b.id}",
                    payload = mapOf("bookingId" to b.id.toString(), "sessionId" to s.id.toString()),
                ),
            )
        }.onFailure { log.warn("Tutoring notification {} failed", event, it) }
    }
}

/** Finance tells us an invoice is paid: confirm its seats. */
@Component
class TutoringPaymentListener(
    private val service: BookingService,
    private val consumed: ConsumedEvents,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
) {
    @EventListener(condition = "#message.eventType == 'finance.invoice-paid'")
    fun on(message: OutboxMessage) {
        val invoiceId = UUID.fromString(json.readTree(message.payload).get("invoiceId").asString())
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("booking.invoice-paid", message.eventId)) return@asSystem
            service.invoicePaid(invoiceId)
        }
    }
}

/** Every minute: expire holds, promote waitlists, close finished sessions, in each tenant that uses tutoring. */
@Component
class TutoringSweeper(private val service: BookingService, private val tenancy: TenancyApi, private val tx: TenantTransactions) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.tutoring.sweep-ms:60000}", initialDelayString = "\${taallam.tutoring.sweep-initial-ms:30000}")
    fun run() {
        tenancy.activeTenantIds().forEach { t ->
            runCatching { tx.asSystem(t) { service.sweep() } }.onFailure { log.warn("Tutoring sweep failed for tenant {}", t, it) }
        }
    }
}
