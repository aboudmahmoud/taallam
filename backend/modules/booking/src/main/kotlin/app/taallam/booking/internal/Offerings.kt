package app.taallam.booking.internal

import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.FeatureFlags
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.context.RequestContext
import app.taallam.platform.context.AccessScope
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.sql.ResultSet
import java.time.Duration
import java.time.Instant
import java.util.UUID

data class OfferingRow(
    val id: UUID, val branchId: UUID, val subjectId: UUID, val gradeNodeId: UUID?, val teacherId: UUID, val title: LocalizedText, val description: LocalizedText?,
    val pricing: String, val priceMinor: Long, val currency: String, val capacity: Int, val sharePct: BigDecimal, val openToExternal: Boolean,
    val fullRefundHours: Int, val partialRefundHours: Int, val partialRefundPct: BigDecimal, val status: String, val version: Long,
)

data class SessionRow(val id: UUID, val offeringId: UUID, val startsAt: Instant, val endsAt: Instant, val roomId: UUID?, val onlineUrl: String?, val status: String)

/** Reads and seat counts shared by offerings, bookings and settlements. */
@Service
class TutoringStore(private val jdbc: JdbcTemplate, private val json: JsonMapper) {
    private val offeringCols = """id, branch_id, subject_id, grade_node_id, teacher_id, title::text, description::text, pricing, price_minor, currency, capacity,
        teacher_share_pct, open_to_external, full_refund_hours, partial_refund_hours, partial_refund_pct, status, version"""

    private fun text(s: String?): LocalizedText? = s?.let { json.readValue(it, LocalizedText::class.java) }

    fun textJson(t: LocalizedText?): String? = t?.let { json.writeValueAsString(it) }

    private fun offering(rs: ResultSet) = OfferingRow(
        rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getObject(4, UUID::class.java),
        rs.getObject(5, UUID::class.java), text(rs.getString(6))!!, text(rs.getString(7)), rs.getString(8), rs.getLong(9), rs.getString(10).trim(), rs.getInt(11),
        rs.getBigDecimal(12), rs.getBoolean(13), rs.getInt(14), rs.getInt(15), rs.getBigDecimal(16), rs.getString(17), rs.getLong(18),
    )

    private fun session(rs: ResultSet) = SessionRow(
        rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getTimestamp(3).toInstant(), rs.getTimestamp(4).toInstant(),
        rs.getObject(5, UUID::class.java), rs.getString(6), rs.getString(7),
    )

    fun offering(id: UUID): OfferingRow? =
        jdbc.query("select $offeringCols from booking.offering where id = ? and deleted_at is null", { rs, _ -> offering(rs) }, id).firstOrNull()

    fun offerings(where: String, vararg args: Any?): List<OfferingRow> =
        jdbc.query("select $offeringCols from booking.offering where deleted_at is null $where order by created_at", { rs, _ -> offering(rs) }, *args)

    private val sessionCols = "id, offering_id, starts_at, ends_at, room_id, online_url, status"

    fun session(id: UUID): SessionRow? = jdbc.query("select $sessionCols from booking.session where id = ? and deleted_at is null", { rs, _ -> session(rs) }, id).firstOrNull()

    /** Locks the session row: every change to its seats (book, cancel, promote, expire) runs under this lock. */
    fun lockSession(id: UUID): SessionRow? =
        jdbc.query("select $sessionCols from booking.session where id = ? and deleted_at is null for update", { rs, _ -> session(rs) }, id).firstOrNull()

    fun sessions(where: String, vararg args: Any?): List<SessionRow> =
        jdbc.query("select $sessionCols from booking.session where deleted_at is null $where order by starts_at, id", { rs, _ -> session(rs) }, *args)

    /** Seats taken: confirmed, attended or no-show seats and holds that have not run out yet. */
    fun taken(sessionId: UUID, now: Instant): Int = jdbc.queryForObject(
        "select count(*) from booking.booking where session_id = ? and deleted_at is null and (status in ('CONFIRMED', 'ATTENDED', 'NO_SHOW') or (status = 'HELD' and hold_expires_at > ?))",
        Int::class.java, sessionId, ts(now),
    ) ?: 0

    fun waitlisted(sessionId: UUID): Int =
        jdbc.queryForObject("select count(*) from booking.booking where session_id = ? and status = 'WAITLISTED' and deleted_at is null", Int::class.java, sessionId) ?: 0

    fun seatCounts(sessionIds: Collection<UUID>, now: Instant): Map<UUID, Pair<Int, Int>> {
        if (sessionIds.isEmpty()) return emptyMap()
        val marks = sessionIds.joinToString(",") { "?" }
        val out = HashMap<UUID, Pair<Int, Int>>()
        jdbc.query(
            """select session_id,
                      count(*) filter (where status in ('CONFIRMED', 'ATTENDED', 'NO_SHOW') or (status = 'HELD' and hold_expires_at > ?)),
                      count(*) filter (where status = 'WAITLISTED')
               from booking.booking where deleted_at is null and session_id in ($marks) group by session_id""",
            { rs -> out[rs.getObject(1, UUID::class.java)] = rs.getInt(2) to rs.getInt(3) },
            ts(now), *sessionIds.toTypedArray(),
        )
        return out
    }
}

@Service
@Transactional
class OfferingService(
    private val jdbc: JdbcTemplate,
    private val store: TutoringStore,
    private val access: TutoringAccess,
    private val people: PeopleApi,
    private val calendar: TutoringCalendar,
    private val tenancy: TenancyApi,
    private val flags: FeatureFlags,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
) {
    companion object {
        val MAX_SESSION: Duration = Duration.ofHours(6)
        const val CATALOG_DAYS = 30L
    }

    private fun validate(b: OfferingDto) {
        if (b.pricing !in setOf("PER_SESSION", "MONTHLY")) throw DomainException("invalid-pricing", "pricing is PER_SESSION or MONTHLY")
        if (b.capacity < 1 || b.capacity > 500) throw DomainException("invalid-capacity", "Capacity must be between 1 and 500")
        if (b.price.amountMinor < 0) throw DomainException("invalid-amount", "The price cannot be negative")
        if (!Regex("^[A-Z]{3}$").matches(b.price.currency)) throw DomainException("invalid-currency", "Use an ISO 4217 currency code")
        val pct = b.teacherSharePct ?: 50.0
        if (pct < 0 || pct > 100) throw DomainException("invalid-share", "The teacher's share is between 0 and 100 percent")
        val p = policy(b.cancellationPolicy)
        if (p.first < p.second || p.second < 0) throw DomainException("invalid-policy", "Full-refund hours must be at least the partial-refund hours")
        if (p.third < 0 || p.third > 100) throw DomainException("invalid-policy", "The partial refund is between 0 and 100 percent")
        if (b.title.ar.length > 200) throw DomainException("invalid-title", "The title is too long")
        if (people.staff(listOf(b.teacherId))[b.teacherId] == null) throw NotFoundException("Staff", b.teacherId)
    }

    private fun policy(p: CancellationPolicyDto?) = Triple(p?.fullRefundHoursBefore ?: 24, p?.partialRefundHoursBefore ?: 6, p?.partialRefundPct ?: 50.0)

    fun create(b: OfferingDto): OfferingDto {
        access.requireStaffOf(b.branchId)
        if (tenancy.branches().none { it.id == b.branchId }) throw NotFoundException("Branch", b.branchId)
        validate(b)
        val id = Ids.newId()
        val now = ts(calendar.now())
        val user = TaallamContext.require().userId
        val p = policy(b.cancellationPolicy)
        jdbc.update(
            """insert into booking.offering(id, tenant_id, branch_id, subject_id, grade_node_id, teacher_id, title, description, pricing, price_minor, currency, capacity,
                 teacher_share_pct, open_to_external, full_refund_hours, partial_refund_hours, partial_refund_pct, created_at, created_by, updated_at, updated_by)
               values (?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            id, tenant(), b.branchId, b.subjectId, b.gradeNodeId, b.teacherId, store.textJson(b.title), store.textJson(b.description), b.pricing, b.price.amountMinor,
            b.price.currency, b.capacity, BigDecimal.valueOf(b.teacherSharePct ?: 50.0), b.openToExternal ?: false, p.first, p.second, BigDecimal.valueOf(p.third),
            now, user, now, user,
        )
        audit.record("tutoring.offering.create", "TutoringOffering", id, after = mapOf("title" to b.title.ar, "capacity" to b.capacity, "price" to b.price.amountMinor))
        return get(id)
    }

    fun update(id: UUID, b: OfferingDto, onCapacityGrown: (UUID) -> Unit): OfferingDto {
        val o = store.offering(id) ?: throw NotFoundException("TutoringOffering", id)
        access.requireStaffOf(o.branchId)
        if (b.branchId != o.branchId) throw DomainException("branch-fixed", "An offering cannot move to another branch")
        validate(b)
        val now = calendar.now()
        val upcoming = store.sessions("and offering_id = ? and status = 'SCHEDULED' and ends_at > ?", id, ts(now))
        val most = upcoming.maxOfOrNull { store.taken(it.id, now) } ?: 0
        if (b.capacity < most) throw DomainException("capacity-below-bookings", "$most seats are already taken in an upcoming session", mapOf("taken" to most))
        val p = policy(b.cancellationPolicy)
        val status = b.status ?: o.status
        if (status !in setOf("ACTIVE", "ARCHIVED")) throw DomainException("invalid-status", "status is ACTIVE or ARCHIVED")
        jdbc.update(
            """update booking.offering set subject_id = ?, grade_node_id = ?, teacher_id = ?, title = ?::jsonb, description = ?::jsonb, pricing = ?, price_minor = ?, currency = ?,
                 capacity = ?, teacher_share_pct = ?, open_to_external = ?, full_refund_hours = ?, partial_refund_hours = ?, partial_refund_pct = ?, status = ?,
                 version = version + 1, updated_at = ?, updated_by = ? where id = ?""",
            b.subjectId, b.gradeNodeId, b.teacherId, store.textJson(b.title), store.textJson(b.description), b.pricing, b.price.amountMinor, b.price.currency,
            b.capacity, BigDecimal.valueOf(b.teacherSharePct ?: o.sharePct.toDouble()), b.openToExternal ?: o.openToExternal, p.first, p.second, BigDecimal.valueOf(p.third),
            status, ts(now), TaallamContext.require().userId, id,
        )
        audit.record("tutoring.offering.update", "TutoringOffering", id, before = mapOf("capacity" to o.capacity, "price" to o.priceMinor), after = mapOf("capacity" to b.capacity, "price" to b.price.amountMinor))
        if (b.capacity > o.capacity) upcoming.forEach { onCapacityGrown(it.id) }
        return get(id)
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): OfferingDto {
        val o = store.offering(id) ?: throw NotFoundException("TutoringOffering", id)
        if (!visible(o)) throw NotFoundException("TutoringOffering", id)
        return dtos(listOf(o), calendar.now(), calendar.now().plus(Duration.ofDays(CATALOG_DAYS)), staffView = access.seesOffering(o.branchId, o.teacherId)).single()
    }

    private fun visible(o: OfferingRow): Boolean = when (val c = access.caller()) {
        is Caller.Staff -> c.branches == null || o.branchId in c.branches
        is Caller.Teacher -> o.teacherId == c.staffId || o.status == "ACTIVE"
        is Caller.Learners -> o.status == "ACTIVE" && (o.openToExternal || c.ids.none { access.external(it) != null })
    }

    @Transactional(readOnly = true)
    fun list(): List<OfferingDto> {
        val now = calendar.now()
        val all = when (val c = access.caller()) {
            is Caller.Staff -> store.offerings("").filter { c.branches == null || it.branchId in c.branches }
            else -> store.offerings("").filter { visible(it) }
        }
        return all.groupBy { access.seesOffering(it.branchId, it.teacherId) }
            .flatMap { (staff, list) -> dtos(list, now, now.plus(Duration.ofDays(CATALOG_DAYS)), staff) }
    }

    @Transactional(propagation = org.springframework.transaction.annotation.Propagation.NOT_SUPPORTED)
    /** Public catalog (R26.1): open offerings with their upcoming sessions and seats left. No meeting links, no learners. */
    fun catalog(tenantCode: String, subjectId: UUID?, gradeNodeId: UUID?, teacherId: UUID?, from: java.time.LocalDate?, to: java.time.LocalDate?): List<OfferingDto> {
        val tenantId = tenancy.findTenantIdByCode(tenantCode) ?: throw NotFoundException("Tenant", tenantCode)
        return tx.inContext(RequestContext(tenantId = tenantId, scope = AccessScope.None)) {
            if (!flags.isEnabled("tutoring")) throw NotFoundException("Tenant", tenantCode)
            val now = calendar.now()
            val start = from?.atStartOfDay(calendar.zone())?.toInstant()?.coerceAtLeast(now) ?: now
            val end = to?.plusDays(1)?.atStartOfDay(calendar.zone())?.toInstant() ?: now.plus(Duration.ofDays(CATALOG_DAYS))
            if (!end.isAfter(start)) throw DomainException("invalid-range", "to must be after from")
            if (Duration.between(start, end) > Duration.ofDays(120)) throw DomainException("invalid-range", "Ask for at most 120 days")
            val offerings = store.offerings("and status = 'ACTIVE' and open_to_external")
                .filter { (subjectId == null || it.subjectId == subjectId) && (gradeNodeId == null || it.gradeNodeId == gradeNodeId) && (teacherId == null || it.teacherId == teacherId) }
            dtos(offerings, start, end, staffView = false).filter { !it.upcomingSessions.isNullOrEmpty() }
        }
    }

    fun dtos(list: List<OfferingRow>, from: Instant, to: Instant, staffView: Boolean): List<OfferingDto> {
        if (list.isEmpty()) return emptyList()
        val marks = list.joinToString(",") { "?" }
        val sessions = store.sessions("and offering_id in ($marks) and status = 'SCHEDULED' and starts_at >= ? and starts_at < ?", *list.map { it.id }.toTypedArray(), ts(from), ts(to))
            .groupBy { it.offeringId }
        val counts = store.seatCounts(sessions.values.flatten().map { it.id }, calendar.now())
        val teachers = people.staff(list.map { it.teacherId }.toSet())
        return list.map { o ->
            OfferingDto(
                o.id, o.branchId, o.subjectId, o.gradeNodeId, o.teacherId, teachers[o.teacherId]?.fullName?.ar, o.title, o.description, o.pricing,
                MoneyDto(o.priceMinor, o.currency), o.capacity, o.sharePct.toDouble().takeIf { staffView }, o.openToExternal,
                CancellationPolicyDto(o.fullRefundHours, o.partialRefundHours, o.partialRefundPct.toDouble()),
                sessions[o.id].orEmpty().take(40).map { s ->
                    val (taken, waiting) = counts[s.id] ?: (0 to 0)
                    SessionDto(s.id, o.id, s.startsAt, s.endsAt, s.roomId, s.onlineUrl.takeIf { staffView }, (o.capacity - taken).coerceAtLeast(0), waiting, s.status)
                },
                o.status,
            )
        }
    }

    /** Schedules sessions (R26.1); a teacher or room double-booked against another tutoring session is a 409 schedule-conflict. */
    fun schedule(offeringId: UUID, list: List<SessionDto>): List<SessionDto> {
        val o = store.offering(offeringId) ?: throw NotFoundException("TutoringOffering", offeringId)
        access.requireStaffOf(o.branchId)
        if (o.status != "ACTIVE") throw DomainException("offering-archived", "The offering is archived")
        if (list.isEmpty() || list.size > 100) throw DomainException("invalid-sessions", "Send between 1 and 100 sessions")
        val now = calendar.now()
        list.forEach { s ->
            if (!s.endsAt.isAfter(s.startsAt)) throw DomainException("invalid-session", "A session must end after it starts")
            if (Duration.between(s.startsAt, s.endsAt) > MAX_SESSION) throw DomainException("invalid-session", "A session lasts at most 6 hours")
            if (!s.startsAt.isAfter(now)) throw DomainException("session-in-past", "Sessions are scheduled in the future")
            s.onlineUrl?.let { if (!it.startsWith("https://")) throw DomainException("invalid-online-url", "The online link must be https") }
        }
        val conflicts = mutableListOf<Map<String, Any?>>()
        val teacherSessions = store.sessions(
            "and status = 'SCHEDULED' and offering_id in (select id from booking.offering where teacher_id = ? and deleted_at is null) and ends_at > ? and starts_at < ?",
            o.teacherId, ts(list.minOf { it.startsAt }), ts(list.maxOf { it.endsAt }),
        )
        val roomIds = list.mapNotNull { it.roomId }.toSet()
        val roomSessions = if (roomIds.isEmpty()) emptyList() else store.sessions(
            "and status = 'SCHEDULED' and room_id in (${roomIds.joinToString(",") { "?" }}) and ends_at > ? and starts_at < ?",
            *roomIds.toTypedArray(), ts(list.minOf { it.startsAt }), ts(list.maxOf { it.endsAt }),
        )
        fun overlaps(a: Instant, b: Instant, c: Instant, d: Instant) = a.isBefore(d) && c.isBefore(b)
        list.forEachIndexed { i, s ->
            val date = s.startsAt.atZone(calendar.zone()).toLocalDate()
            teacherSessions.firstOrNull { overlaps(s.startsAt, s.endsAt, it.startsAt, it.endsAt) }?.let {
                conflicts += conflict("TEACHER", date, o.teacherId, it.id, "The teacher has another tutoring session at this time")
            }
            if (s.roomId != null) roomSessions.firstOrNull { it.roomId == s.roomId && overlaps(s.startsAt, s.endsAt, it.startsAt, it.endsAt) }?.let {
                conflicts += conflict("ROOM", date, s.roomId, it.id, "The room is taken at this time")
            }
            list.subList(0, i).firstOrNull { overlaps(s.startsAt, s.endsAt, it.startsAt, it.endsAt) }?.let {
                conflicts += conflict("TEACHER", date, o.teacherId, null, "Two of the new sessions overlap")
            }
        }
        if (conflicts.isNotEmpty()) throw ConflictException("schedule-conflict", conflicts.first()["message"] as String, mapOf("conflicts" to conflicts))
        val user = TaallamContext.require().userId
        val created = list.map { s ->
            val id = Ids.newId()
            jdbc.update(
                """insert into booking.session(id, tenant_id, offering_id, starts_at, ends_at, room_id, online_url, created_at, created_by, updated_at, updated_by)
                   values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                id, tenant(), offeringId, ts(s.startsAt), ts(s.endsAt), s.roomId, s.onlineUrl, ts(now), user, ts(now), user,
            )
            SessionDto(id, offeringId, s.startsAt, s.endsAt, s.roomId, s.onlineUrl, o.capacity, 0, "SCHEDULED")
        }
        audit.record("tutoring.sessions.schedule", "TutoringOffering", offeringId, after = mapOf("sessions" to created.size))
        return created
    }

    private fun conflict(kind: String, date: java.time.LocalDate, resource: UUID?, existing: UUID?, message: String) = mapOf(
        "kind" to kind, "severity" to "ERROR", "periodSlotId" to null, "date" to date, "resourceId" to resource, "existingEntryId" to existing, "message" to message,
    )
}
