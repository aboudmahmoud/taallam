package app.taallam.booking.internal

import app.taallam.finance.FinanceApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.YearMonth
import java.util.UUID

data class SettlementStatusBody(val status: String)

/**
 * Teacher settlements (R26.4): for a month, each teacher's share of the money taken for the seats of their finished
 * sessions. A seat counts when it was attended or a no-show and its invoice is paid (or the seat was free); cancelled
 * seats never count. Drafts are recomputed on each run; approved or paid settlements are left as they are.
 */
@Service
class SettlementService(
    private val jdbc: JdbcTemplate,
    private val store: TutoringStore,
    private val access: TutoringAccess,
    private val calendar: TutoringCalendar,
    private val finance: FinanceApi,
    private val people: PeopleApi,
    private val jobs: JobService,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
) {
    private fun period(p: String): YearMonth {
        if (!Regex("^[0-9]{4}-[0-9]{2}$").matches(p)) throw DomainException("invalid-period", "Use a month as yyyy-MM")
        return runCatching { YearMonth.parse(p) }.getOrElse { throw DomainException("invalid-period", "Use a month as yyyy-MM") }
    }

    fun start(p: String): JobView {
        val month = period(p)
        if (access.caller() !is Caller.Staff) throw NotFoundException("Settlement", p)
        val branches = (access.caller() as Caller.Staff).branches
        return jobs.start("tutoring.settlements") { _ -> JobOutcome(result = tx.newTransaction { mapOf("settlements" to generate(month, branches)) }) }
    }

    /** Computes the month's settlements for the teachers of offerings in [branches] (null = all); returns how many were written. */
    fun generate(month: YearMonth, branches: Set<UUID>?): Int {
        val (from, to) = calendar.monthRange(month)
        val now = calendar.now()
        val sessions = store.sessions("and status <> 'CANCELLED' and starts_at >= ? and starts_at < ? and ends_at <= ?", ts(from), ts(to), ts(now))
        val offerings = sessions.map { it.offeringId }.distinct().associateWith { store.offering(it)!! }
            .filterValues { branches == null || it.branchId in branches }
        val bySession = sessions.filter { it.offeringId in offerings }.groupBy { offerings[it.offeringId]!!.teacherId }
        val paid = HashMap<UUID, Boolean>()
        var written = 0
        val user = TaallamContext.require().userId
        bySession.forEach { (teacher, list) ->
            val existing = jdbc.query("select id, status from booking.settlement where teacher_id = ? and period = ?", { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getString(2) }, teacher, month.toString()).firstOrNull()
            if (existing != null && existing.second != "DRAFT") return@forEach
            existing?.let { jdbc.update("delete from booking.settlement where id = ?", it.first) }
            val lines = list.map { s ->
                val seats = jdbc.query(
                    "select invoice_id, price_minor, share_minor, status from booking.booking where session_id = ? and status in ('ATTENDED', 'NO_SHOW') and deleted_at is null",
                    { rs, _ -> Triple(rs.getObject(1, UUID::class.java), rs.getLong(2) to rs.getLong(3), rs.getString(4)) }, s.id,
                ).filter { (invoice, _, _) -> invoice == null || paid.getOrPut(invoice) { finance.isPaid(invoice) } }
                Triple(s, seats.count { it.third == "ATTENDED" }, seats.sumOf { it.second.first } to seats.sumOf { it.second.second })
            }
            val currency = offerings[list.first().offeringId]!!.currency
            val id = Ids.newId()
            val ts = ts(now)
            jdbc.update(
                "insert into booking.settlement(id, tenant_id, teacher_id, period, gross_minor, share_minor, currency, created_at, created_by, updated_at, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                id, tenant(), teacher, month.toString(), lines.sumOf { it.third.first }, lines.sumOf { it.third.second }, currency, ts, user, ts, user,
            )
            lines.forEach { (s, attendees, money) ->
                jdbc.update(
                    "insert into booking.settlement_line(settlement_id, tenant_id, session_id, attendees, revenue_minor, share_minor) values (?, ?, ?, ?, ?, ?)",
                    id, tenant(), s.id, attendees, money.first, money.second,
                )
            }
            audit.record("tutoring.settlement.generate", "TeacherSettlement", id, after = mapOf("period" to month.toString(), "share" to lines.sumOf { it.third.second }))
            written++
        }
        return written
    }

    @Transactional(readOnly = true)
    fun list(p: String?, teacherId: UUID?): List<SettlementDto> {
        p?.let { period(it) }
        val c = access.caller()
        val teacher = when (c) {
            is Caller.Teacher -> if (teacherId != null && teacherId != c.staffId) return emptyList() else c.staffId
            is Caller.Staff -> teacherId
            is Caller.Learners -> return emptyList()
        }
        val rows = jdbc.query(
            "select id, teacher_id, period, gross_minor, share_minor, currency, status from booking.settlement where deleted_at is null and (?::text is null or period = ?) and (?::uuid is null or teacher_id = ?) order by period desc, teacher_id",
            { rs, _ -> listOf(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getString(3), rs.getLong(4), rs.getLong(5), rs.getString(6).trim(), rs.getString(7)) },
            p, p, teacher, teacher,
        )
        // Branch staff see the settlements of teachers who teach offerings in their branches.
        val allowed = if (c is Caller.Staff && c.branches != null) {
            store.offerings("").filter { it.branchId in c.branches }.map { it.teacherId }.toSet()
        } else null
        val visible = rows.filter { allowed == null || it[1] as UUID in allowed }
        val names = people.staff(visible.map { it[1] as UUID }.toSet())
        return visible.map { r ->
            val id = r[0] as UUID
            val cur = r[5] as String
            val lines = jdbc.query(
                "select l.session_id, s.starts_at, l.attendees, l.revenue_minor, l.share_minor from booking.settlement_line l left join booking.session s on s.id = l.session_id where l.settlement_id = ? order by s.starts_at",
                { rs, _ -> SettlementLineDto(rs.getObject(1, UUID::class.java), rs.getTimestamp(2)?.toInstant(), rs.getInt(3), MoneyDto(rs.getLong(4), cur), MoneyDto(rs.getLong(5), cur)) },
                id,
            )
            SettlementDto(id, r[1] as UUID, names[r[1] as UUID]?.fullName?.ar, r[2] as String, MoneyDto(r[3] as Long, cur), MoneyDto(r[4] as Long, cur), r[6] as String, lines)
        }
    }

    /** DRAFT → APPROVED → PAID; each step is recorded. */
    @Transactional
    fun setStatus(id: UUID, b: SettlementStatusBody): SettlementDto {
        val row = jdbc.query("select status, teacher_id, period from booking.settlement where id = ? and deleted_at is null for update", { rs, _ -> Triple(rs.getString(1), rs.getObject(2, UUID::class.java), rs.getString(3)) }, id)
            .firstOrNull() ?: throw NotFoundException("TeacherSettlement", id)
        val c = access.caller()
        if (c !is Caller.Staff) throw NotFoundException("TeacherSettlement", id)
        if (c.branches != null && store.offerings("and teacher_id = ?", row.second).none { it.branchId in c.branches }) throw NotFoundException("TeacherSettlement", id)
        val next = when (row.first to b.status) {
            "DRAFT" to "APPROVED" -> "approved_by = ?, approved_at = ?"
            "APPROVED" to "PAID" -> "paid_at = ?, updated_by = ?"
            else -> throw ConflictException("invalid-transition", "A ${row.first.lowercase()} settlement cannot become ${b.status.lowercase()}")
        }
        val now = ts(calendar.now())
        val user = TaallamContext.require().requireUser()
        if (b.status == "APPROVED") {
            jdbc.update("update booking.settlement set status = 'APPROVED', $next, version = version + 1, updated_at = ?, updated_by = ? where id = ?", user, now, now, user, id)
        } else {
            jdbc.update("update booking.settlement set status = 'PAID', $next, version = version + 1, updated_at = ? where id = ?", now, user, now, id)
        }
        audit.record("tutoring.settlement.${b.status.lowercase()}", "TeacherSettlement", id)
        return list(row.third, row.second).first { it.id == id }
    }
}
