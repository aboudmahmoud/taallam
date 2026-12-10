package app.taallam.finance.internal

import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

/** Who may see which student's money (docs/02-permission-matrix.md §3): branch staff, guardians of their children only. */
@Component
class FinanceAccess(private val people: PeopleApi, private val externals: List<app.taallam.finance.ExternalPayers>) {
    /** Branch of [studentId] (an enrolled student or an external payer); 404 when the caller's scope does not cover it. */
    fun requireStudent(studentId: UUID): UUID {
        val branch = people.studentBranches(listOf(studentId))[studentId] ?: external(studentId)?.branchId ?: throw NotFoundException("Student", studentId)
        if (!visible(studentId, branch)) throw NotFoundException("Student", studentId)
        return branch
    }

    fun visible(studentId: UUID, branchId: UUID): Boolean {
        val f = DataScope.students { emptySet() }
        if (f.isNothing || f.classIds != null) return false
        return (f.branchIds == null || branchId in f.branchIds!!) && (f.studentIds == null || studentId in f.studentIds!!)
    }

    /** The external payer with this id, if another module owns one. */
    fun external(id: UUID): app.taallam.finance.ExternalPayer? = externals.firstNotNullOfOrNull { it.find(listOf(id))[id] }

    /** Branch filter for lists (null = all branches); student-scoped callers (guardians) are filtered by [visible]. */
    fun branches(): Set<UUID>? = DataScope.branches()

    fun requireBranch(branchId: UUID) = DataScope.requireBranch(branchId)
}

/** Tenant-local calendar and currency (TenantSettings). */
@Component
class FinanceCalendar(private val tenancy: TenancyApi, private val clock: Clock) {
    fun zone(): ZoneId = runCatching { ZoneId.of(settings()?.timeZone ?: "Africa/Cairo") }.getOrDefault(ZoneId.of("Africa/Cairo"))
    fun today(): LocalDate = LocalDate.now(clock.withZone(zone()))
    fun now(): Instant = clock.instant()
    fun currency(): String = settings()?.currency ?: "EGP"
    fun dayStart(day: LocalDate): Instant = day.atStartOfDay(zone()).toInstant()
    fun localDate(at: Instant): LocalDate = at.atZone(zone()).toLocalDate()
    private fun settings() = TaallamContext.tenantIdOrNull()?.let { tenancy.tenantInfo(it)?.settings }
}

/**
 * Gap-free counters (ADR-0015): `insert … on conflict do update` takes a row lock held to commit, so concurrent
 * callers queue and a rolled-back transaction leaves no hole. Must run inside the caller's tenant transaction.
 */
@Component
class NumberSequences(private val jdbc: JdbcTemplate) {
    fun next(scope: String): Long = reserve(scope, 1).first

    fun reserve(scope: String, count: Int): LongRange {
        require(count > 0)
        val end = jdbc.queryForObject(
            """insert into finance.number_sequence(tenant_id, scope, next_value) values (platform.current_tenant(), ?, ? + 1)
               on conflict (tenant_id, scope) do update set next_value = finance.number_sequence.next_value + ?
               returning next_value""",
            Long::class.java, scope, count.toLong(), count.toLong(),
        )!!
        return (end - count) until end
    }
}

data class LedgerRow(
    val id: UUID, val entryDate: LocalDate, val kind: LedgerKind, val sourceId: UUID, val description: LocalizedText,
    val debitMinor: Long, val creditMinor: Long, val currency: String, val createdAt: Instant,
)

/** Append-only student ledger (the database grants no update or delete on it). */
@Component
class Ledger(private val jdbc: JdbcTemplate, private val json: JsonMapper, private val calendar: FinanceCalendar) {
    fun debit(studentId: UUID, kind: LedgerKind, sourceId: UUID, description: LocalizedText, minor: Long, currency: String, on: LocalDate = calendar.today()) =
        append(studentId, kind, sourceId, description, minor, 0, currency, on)

    fun credit(studentId: UUID, kind: LedgerKind, sourceId: UUID, description: LocalizedText, minor: Long, currency: String, on: LocalDate = calendar.today()) =
        append(studentId, kind, sourceId, description, 0, minor, currency, on)

    private fun append(studentId: UUID, kind: LedgerKind, sourceId: UUID, description: LocalizedText, debit: Long, credit: Long, currency: String, on: LocalDate) {
        if (debit == 0L && credit == 0L) return
        val ctx = TaallamContext.require()
        jdbc.update(
            """insert into finance.ledger_entry(id, tenant_id, student_id, entry_date, kind, source_id, description, debit_minor, credit_minor, currency, created_at, created_by)
               values (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?)""",
            Ids.newId(), ctx.requireTenant(), studentId, on, kind.name, sourceId, json.writeValueAsString(description), debit, credit, currency,
            Timestamp.from(calendar.now()), ctx.userId,
        )
    }

    fun entries(studentId: UUID): List<LedgerRow> = jdbc.query(
        """select id, entry_date, kind, source_id, description::text as d, debit_minor, credit_minor, currency, created_at
           from finance.ledger_entry where student_id = ? order by entry_date, created_at, id""",
        { rs, _ ->
            LedgerRow(
                rs.getObject("id", UUID::class.java), rs.getDate("entry_date").toLocalDate(), LedgerKind.valueOf(rs.getString("kind")),
                rs.getObject("source_id", UUID::class.java), json.readValue(rs.getString("d"), LocalizedText::class.java),
                rs.getLong("debit_minor"), rs.getLong("credit_minor"), rs.getString("currency"), rs.getTimestamp("created_at").toInstant(),
            )
        },
        studentId,
    )
}

fun currentTenant(): UUID = TaallamContext.require().requireTenant()
