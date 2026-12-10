package app.taallam.finance.internal

import app.taallam.finance.CounterReceipt
import app.taallam.finance.CounterSaleRequest
import app.taallam.finance.CounterSales
import app.taallam.kernel.ConflictException
import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Propagation
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.sql.Timestamp
import java.time.Instant
import java.util.UUID

data class CounterSaleRow(val id: UUID, val branchId: UUID, val cashierId: UUID, val studentId: UUID?, val method: String, val amountMinor: Long, val at: Instant)

@Service
@Transactional(propagation = Propagation.MANDATORY)
class CounterSalesService(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val shifts: CashierShiftRepository,
    private val sequences: NumberSequences,
    private val calendar: FinanceCalendar,
    private val tenancy: TenancyApi,
    private val audit: AuditTrail,
) : CounterSales {
    override fun record(request: CounterSaleRequest): CounterReceipt {
        jdbc.query("select id, number from finance.counter_sale where source_key = ?", { rs, _ -> CounterReceipt(rs.getObject(1, UUID::class.java), rs.getString(2)) }, request.sourceKey)
            .firstOrNull()?.let { return it }
        val method = runCatching { PaymentMethod.valueOf(request.method) }.getOrNull()?.takeIf { it != PaymentMethod.ONLINE && it != PaymentMethod.KIOSK }
            ?: throw DomainException("invalid-method", "The counter takes cash, card, transfer, wallet or cheque")
        if (request.amountMinor <= 0) throw DomainException("invalid-amount", "The amount must be positive")
        CurrencyCode(request.currency)
        if (method in setOf(PaymentMethod.TRANSFER, PaymentMethod.CHEQUE, PaymentMethod.CARD) && request.reference.isNullOrBlank()) {
            throw DomainException("reference-required", "A $method payment needs its reference")
        }
        val user = TaallamContext.require().requireUser()
        val shift = shifts.findByCashierIdAndBranchIdAndStatusAndDeletedAtIsNull(user, request.branchId, ShiftStatus.OPEN)
        if (shift == null && method == PaymentMethod.CASH) throw DomainException("shift-required", "Open a cashier shift before collecting cash")
        val year = calendar.today().year
        val code = tenancy.branches().firstOrNull { it.id == request.branchId }?.code ?: request.branchId.toString().take(8)
        val number = "S-$code-$year-${sequences.next("SALE:${request.branchId}:$year").toString().padStart(6, '0')}"
        val id = Ids.newId()
        jdbc.update(
            """insert into finance.counter_sale (id, tenant_id, branch_id, shift_id, cashier_id, student_id, method, amount_minor, currency, reference, description, source_key, number, at)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)""",
            id, currentTenant(), request.branchId, shift?.id, user, request.studentId, method.name, request.amountMinor, request.currency, request.reference?.trim(),
            json.writeValueAsString(request.description), request.sourceKey, number, Timestamp.from(calendar.now()),
        )
        audit.record("finance.counter-sale.record", "CounterSale", id, after = mapOf("number" to number, "amount" to request.amountMinor, "method" to method.name))
        return CounterReceipt(id, number)
    }

    override fun void(id: UUID, reason: String) {
        val (shiftId, method) = jdbc.query(
            "select shift_id, method, voided_at from finance.counter_sale where id = ? for update",
            { rs, _ ->
                if (rs.getTimestamp(3) != null) throw ConflictException("already-voided", "The sale was already cancelled")
                rs.getObject(1, UUID::class.java) to rs.getString(2)
            },
            id,
        ).firstOrNull() ?: throw NotFoundException("CounterSale", id)
        // Once the drawer was counted, its total cannot change.
        if (method == "CASH" && shifts.lock(shiftId!!)?.status != ShiftStatus.OPEN) throw DomainException("shift-closed", "The shift that took this cash is closed")
        jdbc.update("update finance.counter_sale set voided_at = ?, voided_by = ?, void_reason = ? where id = ?", Timestamp.from(calendar.now()), TaallamContext.require().requireUser(), reason.trim().take(300), id)
        audit.record("finance.counter-sale.void", "CounterSale", id, after = mapOf("reason" to reason))
    }

    /** Amounts a shift took per method, without cancelled sales. */
    @Transactional(readOnly = true)
    fun totals(shiftId: UUID): Map<String, Long> = jdbc.query(
        "select method, sum(amount_minor) from finance.counter_sale where shift_id = ? and voided_at is null group by method", { rs, _ -> rs.getString(1) to rs.getLong(2) }, shiftId,
    ).toMap()

    @Transactional(readOnly = true)
    fun between(from: Instant, to: Instant): List<CounterSaleRow> = jdbc.query(
        "select id, branch_id, cashier_id, student_id, method, amount_minor, at from finance.counter_sale where at >= ? and at < ? and voided_at is null order by at",
        { rs, _ ->
            CounterSaleRow(
                rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), rs.getObject(4, UUID::class.java),
                rs.getString(5), rs.getLong(6), rs.getTimestamp(7).toInstant(),
            )
        },
        Timestamp.from(from), Timestamp.from(to),
    )
}
