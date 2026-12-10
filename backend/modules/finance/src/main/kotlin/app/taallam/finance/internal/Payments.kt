package app.taallam.finance.internal

import app.taallam.finance.InvoicePaid
import app.taallam.finance.PaymentPosted
import app.taallam.finance.PaymentReversed
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class AllocationDto(val invoiceId: UUID, val amount: MoneyDto)

/** Contract schemas PaymentWrite / Payment. */
data class PaymentDto(
    val studentId: UUID,
    val method: PaymentMethod,
    val amount: MoneyDto,
    val payerGuardianId: UUID? = null,
    val shiftId: UUID? = null,
    val reference: String? = null,
    val allocations: List<AllocationDto>? = null,
    val offlineReceiptNumber: String? = null,
    val collectedAt: Instant? = null,
    val id: UUID? = null,
    val status: PaymentStatus? = null,
    val receiptId: UUID? = null,
    val receiptNumber: String? = null,
    val postedAt: Instant? = null,
    val cashierId: UUID? = null,
)

data class ReversalBody(val kind: ReversalKind, val amount: MoneyDto? = null, val reason: String)

data class ReversalDto(
    val id: UUID, val paymentId: UUID, val kind: ReversalKind, val amount: MoneyDto, val reason: String, val status: ReversalStatus,
    val requestedBy: UUID, val approvedBy: UUID?,
)

data class OpenShiftBody(val branchId: UUID, val openingFloat: MoneyDto)
data class Denomination(val valueMinor: Long, val count: Int)
data class CloseShiftBody(val denominations: List<Denomination>, val note: String? = null)

data class ShiftDto(
    val id: UUID, val branchId: UUID, val cashierId: UUID, val openedAt: Instant, val closedAt: Instant?, val openingFloat: MoneyDto,
    val expectedCash: MoneyDto, val countedCash: MoneyDto?, val variance: MoneyDto?, val totalsByMethod: Map<String, MoneyDto>, val status: ShiftStatus,
)

data class BlockBody(val shiftId: UUID, val deviceId: String, val size: Int)
data class BlockDto(val prefix: String, val from: Long, val to: Long)

/** Collection, receipts, cashier shifts and reversals (M20, R20.1–R20.6). */
@Service
@Transactional
class PaymentService(
    private val payments: PaymentRepository,
    private val allocations: PaymentAllocationRepository,
    private val invoices: InvoiceRepository,
    private val receipts: ReceiptRepository,
    private val blocks: ReceiptBlockRepository,
    private val shifts: CashierShiftRepository,
    private val reversals: PaymentReversalRepository,
    private val sequences: NumberSequences,
    private val ledger: Ledger,
    private val access: FinanceAccess,
    private val calendar: FinanceCalendar,
    private val tenancy: TenancyApi,
    private val outbox: OutboxWriter,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
    private val counter: CounterSalesService,
) {
    // ---- collection ----

    /**
     * Records a payment at the counter and posts it with a receipt (R20.1). Retries carrying the same Idempotency-Key return
     * the first result; amounts go to the given invoices or, when omitted, to the oldest due first (R20.2).
     */
    fun record(b: PaymentDto, idempotencyKey: String?): PaymentDto {
        val key = idempotencyKey?.trim()?.takeIf { it.isNotEmpty() } ?: throw DomainException("idempotency-key-required", "Send an Idempotency-Key header")
        payments.findByIdempotencyKey(key)?.let { existing ->
            if (existing.studentId != b.studentId || existing.amountMinor != b.amount.amountMinor) {
                throw ConflictException("idempotency-key-reused", "This Idempotency-Key was used for another payment")
            }
            return dto(existing)
        }
        if (b.method == PaymentMethod.ONLINE || b.method == PaymentMethod.KIOSK) throw DomainException("invalid-method", "Online payments start at /payments/online")
        if (b.amount.amountMinor <= 0) throw DomainException("invalid-amount", "The amount must be positive")
        if (b.method in setOf(PaymentMethod.TRANSFER, PaymentMethod.CHEQUE, PaymentMethod.CARD) && b.reference.isNullOrBlank()) {
            throw DomainException("reference-required", "A ${b.method} payment needs its reference")
        }
        val branch = access.requireStudent(b.studentId)
        val user = TaallamContext.require().requireUser()
        val now = calendar.now()
        val collectedAt = b.collectedAt ?: now
        if (collectedAt.isAfter(now.plusSeconds(300))) throw DomainException("collected-in-future", "collectedAt is in the future")
        val shift = resolveShift(b.shiftId, branch, user, b.method == PaymentMethod.CASH || b.offlineReceiptNumber != null)
        val open = invoices.lockOpenOfStudent(b.studentId)
        val plan = planAllocations(b, open)
        val payment = Payment(b.studentId, branch, b.method, b.amount.amountMinor, b.amount.currency, collectedAt, key).apply {
            payerGuardianId = b.payerGuardianId
            shiftId = shift?.id
            cashierId = user
            reference = b.reference?.trim()
            invoiceIds = plan.map { it.first.id }
        }
        payments.save(payment)
        post(payment, plan, b.offlineReceiptNumber, shift)
        audit.record("finance.payment.record", "Payment", payment.id, after = mapOf("amount" to payment.amountMinor, "method" to payment.method.name))
        return dto(payment)
    }

    private fun resolveShift(shiftId: UUID?, branch: UUID, user: UUID, required: Boolean): CashierShift? {
        val shift = if (shiftId != null) {
            shifts.findById(shiftId).filter { !it.isDeleted && it.cashierId == user }.orElseThrow { NotFoundException("CashierShift", shiftId) }
        } else {
            shifts.findByCashierIdAndBranchIdAndStatusAndDeletedAtIsNull(user, branch, ShiftStatus.OPEN)
        }
        if (shift == null) {
            if (required) throw DomainException("shift-required", "Open a cashier shift before collecting cash")
            return null
        }
        if (shift.status != ShiftStatus.OPEN) throw DomainException("shift-closed", "The cashier shift is closed")
        if (shift.branchId != branch) throw DomainException("shift-branch-mismatch", "The shift belongs to another branch")
        return shift
    }

    private fun planAllocations(b: PaymentDto, open: List<Invoice>): List<Pair<Invoice, Long>> {
        val wrongCurrency = open.firstOrNull { it.currency != b.amount.currency }
        if (wrongCurrency != null && open.all { it.currency != b.amount.currency }) {
            throw DomainException("currency-mismatch", "Invoices are in ${wrongCurrency.currency}")
        }
        val candidates = open.filter { it.currency == b.amount.currency && it.balanceMinor > 0 }
        if (b.allocations.isNullOrEmpty()) {
            val outstanding = candidates.sumOf { it.balanceMinor }
            if (b.amount.amountMinor > outstanding) {
                throw DomainException("overpayment", "The amount exceeds the outstanding balance", mapOf("outstanding" to MoneyDto.of(outstanding, b.amount.currency)))
            }
            var left = b.amount.amountMinor
            return candidates.mapNotNull { inv ->
                if (left == 0L) return@mapNotNull null
                val take = minOf(left, inv.balanceMinor)
                left -= take
                inv to take
            }
        }
        val byId = candidates.associateBy { it.id }
        if (b.allocations.map { it.invoiceId }.toSet().size != b.allocations.size) throw DomainException("duplicate-allocation", "An invoice appears twice")
        val plan = b.allocations.map { a ->
            val inv = byId[a.invoiceId] ?: throw DomainException("invoice-not-payable", "Invoice ${a.invoiceId} is not open for this student", mapOf("invoiceId" to a.invoiceId))
            if (a.amount.currency != b.amount.currency || a.amount.amountMinor <= 0) throw DomainException("invalid-allocation", "Allocation amounts must be positive in ${b.amount.currency}")
            if (a.amount.amountMinor > inv.balanceMinor) {
                throw DomainException("allocation-exceeds-balance", "Allocation exceeds the balance of ${inv.number}", mapOf("invoiceId" to inv.id, "balance" to MoneyDto.of(inv.balanceMinor, inv.currency)))
            }
            inv to a.amount.amountMinor
        }
        if (plan.sumOf { it.second } != b.amount.amountMinor) throw DomainException("allocation-mismatch", "Allocations must add up to the amount")
        return plan
    }

    /** Applies allocations, issues the receipt, writes the ledger and publishes finance.payment-posted. */
    fun post(payment: Payment, plan: List<Pair<Invoice, Long>>, offlineNumber: String?, shift: CashierShift?): Receipt {
        val today = calendar.today()
        plan.forEach { (inv, amount) ->
            allocations.save(PaymentAllocation(payment.id, inv.id, amount))
            inv.paidMinor += amount
            inv.refreshStatus(today)
            invoices.save(inv)
            if (inv.status == InvoiceStatus.PAID) outbox.append(InvoicePaid(currentTenant(), inv.id, inv.studentId))
        }
        payment.status = PaymentStatus.POSTED
        payment.postedAt = calendar.now()
        payments.save(payment)
        val receipt = issueReceipt(payment, offlineNumber, shift)
        ledger.credit(payment.studentId, LedgerKind.PAYMENT, payment.id, LocalizedText("سداد – إيصال ${receipt.number}", "Payment – receipt ${receipt.number}"), payment.amountMinor, payment.currency, calendar.localDate(payment.collectedAt))
        outbox.append(PaymentPosted(currentTenant(), payment.id, payment.studentId, payment.amountMinor, payment.currency, receipt.number, plan.map { it.first.id }, payment.method.name))
        return receipt
    }

    /**
     * Online receipts take the next number of the branch's yearly sequence under a row lock, so numbers are gap-free and
     * unique even with concurrent cashiers (AT-4.3). Offline receipts use a number from a block reserved for the shift.
     */
    private fun issueReceipt(payment: Payment, offlineNumber: String?, shift: CashierShift?): Receipt {
        val year = calendar.localDate(payment.postedAt!!).year
        if (offlineNumber != null) {
            val number = offlineNumber.trim()
            val block = blocks.findAllByShiftIdAndDeletedAtIsNull(shift?.id ?: throw DomainException("shift-required", "Offline receipts belong to a shift"))
                .firstOrNull { number.startsWith(it.prefix) && number.removePrefix(it.prefix).toLongOrNull()?.let { n -> n in it.fromNo..it.toNo } == true }
                ?: throw DomainException("receipt-number-not-reserved", "Receipt $number is not in a block reserved for this shift", mapOf("number" to number))
            if (receipts.existsByNumber(number)) throw ConflictException("receipt-number-used", "Receipt $number was already used", mapOf("number" to number))
            return receipts.save(Receipt(payment.id, block.branchId, year, null, number, offline = true))
        }
        val seq = sequences.next("RCPT:${payment.branchId}:$year")
        val number = "R-${branchCode(payment.branchId)}-$year-${seq.toString().padStart(6, '0')}"
        return receipts.save(Receipt(payment.id, payment.branchId, year, seq, number, offline = false))
    }

    private fun branchCode(branchId: UUID): String = tenancy.branches().firstOrNull { it.id == branchId }?.code ?: branchId.toString().take(8)

    fun reserveBlock(b: BlockBody): BlockDto {
        if (b.size !in 1..100) throw DomainException("invalid-size", "Block size must be 1–100")
        val device = b.deviceId.trim()
        if (device.isEmpty() || device.length > 64) throw DomainException("invalid-device", "deviceId must be 1–64 characters")
        val user = TaallamContext.require().requireUser()
        val shift = shifts.findById(b.shiftId).filter { !it.isDeleted && it.cashierId == user }.orElseThrow { NotFoundException("CashierShift", b.shiftId) }
        if (shift.status != ShiftStatus.OPEN) throw DomainException("shift-closed", "The cashier shift is closed")
        val year = calendar.today().year
        val range = sequences.reserve("RBLK:${shift.branchId}:$year", b.size)
        val prefix = "O-${branchCode(shift.branchId)}-$year-"
        blocks.save(ReceiptBlock(shift.id, shift.branchId, device, prefix, range.first, range.last))
        audit.record("finance.receipt-block.reserve", "CashierShift", shift.id, after = mapOf("from" to range.first, "to" to range.last, "device" to device))
        return BlockDto(prefix, range.first, range.last)
    }

    // ---- listing ----

    @Transactional(readOnly = true)
    fun list(studentId: UUID?, shiftId: UUID?, from: LocalDate?, to: LocalDate?, cursor: String?, limit: Int?): Page<PaymentDto> {
        studentId?.let { access.requireStudent(it) }
        val size = (limit ?: 50).coerceIn(1, 200)
        val start = calendar.dayStart(from ?: LocalDate.of(2000, 1, 1))
        val end = calendar.dayStart((to ?: LocalDate.of(9999, 1, 1)).plusDays(1))
        val after = cursor?.let { runCatching { UUID.fromString(it) }.getOrElse { throw DomainException("invalid-cursor", "Malformed cursor") } }
        val where = mutableListOf("deleted_at is null", "collected_at >= ?", "collected_at < ?")
        val args = mutableListOf<Any>(java.sql.Timestamp.from(start), java.sql.Timestamp.from(end))
        studentId?.let { where += "student_id = ?"; args += it }
        shiftId?.let { where += "shift_id = ?"; args += it }
        after?.let { where += "id < ?"; args += it }
        access.branches()?.let { bs -> if (bs.isEmpty()) return Page(emptyList(), null); where += "branch_id in (${bs.joinToString { "?" }})"; args.addAll(bs) }
        val ids = jdbc.queryForList(
            "select id from finance.payment where ${where.joinToString(" and ")} order by id desc limit ${size * 4 + 1}", UUID::class.java, *args.toTypedArray(),
        )
        val found = payments.findAllById(ids.filterNotNull()).associateBy { it.id }
        val visible = ids.mapNotNull { found[it] }.filter { access.visible(it.studentId, it.branchId) }
        val shown = visible.take(size)
        val more = visible.size > size || ids.size > size * 4
        return Page(dtos(shown), if (more && shown.isNotEmpty()) shown.last().id.toString() else null)
    }

    // ---- shifts (R20.4) ----

    fun openShift(b: OpenShiftBody): ShiftDto {
        access.requireBranch(b.branchId)
        if (b.openingFloat.amountMinor < 0) throw DomainException("invalid-amount", "The opening float cannot be negative")
        val user = TaallamContext.require().requireUser()
        shifts.findByCashierIdAndBranchIdAndStatusAndDeletedAtIsNull(user, b.branchId, ShiftStatus.OPEN)?.let {
            throw ConflictException("shift-already-open", "You already have an open shift", mapOf("shiftId" to it.id))
        }
        val s = shifts.save(CashierShift(b.branchId, user, calendar.now(), b.openingFloat.amountMinor, b.openingFloat.currency))
        audit.record("finance.shift.open", "CashierShift", s.id, after = mapOf("float" to s.openingFloatMinor))
        return shiftDto(s)
    }

    /** Closes with the counted denominations; expected = float + cash in − cash refunded; variance = counted − expected. */
    fun closeShift(id: UUID, b: CloseShiftBody): ShiftDto {
        val user = TaallamContext.require().requireUser()
        val s = shifts.lock(id)?.takeIf { !it.isDeleted && it.cashierId == user } ?: throw NotFoundException("CashierShift", id)
        if (s.status != ShiftStatus.OPEN) throw ConflictException("shift-closed", "The shift is already closed")
        if (b.denominations.any { it.valueMinor <= 0 || it.count < 0 }) throw DomainException("invalid-denomination", "Denominations need a positive value and a non-negative count")
        val counted = b.denominations.sumOf { Math.multiplyExact(it.valueMinor, it.count.toLong()) }
        val expected = expectedCash(s)
        s.countedDenominations = b.denominations.map { mapOf("valueMinor" to it.valueMinor, "count" to it.count) }
        s.countedMinor = counted
        s.expectedMinor = expected
        s.varianceMinor = counted - expected
        s.note = b.note
        s.closedAt = calendar.now()
        s.status = ShiftStatus.CLOSED
        shifts.save(s)
        audit.record("finance.shift.close", "CashierShift", s.id, after = mapOf("expected" to expected, "counted" to counted, "variance" to s.varianceMinor))
        return shiftDto(s)
    }

    @Transactional(readOnly = true)
    fun listShifts(from: LocalDate?, to: LocalDate?, branchId: UUID?): List<ShiftDto> {
        branchId?.let { access.requireBranch(it) }
        val today = calendar.today()
        val list = shifts.openedBetween(calendar.dayStart(from ?: today.minusDays(30)), calendar.dayStart((to ?: today).plusDays(1)))
            .filter { branchId == null || it.branchId == branchId }
            .filter { s -> access.branches()?.contains(s.branchId) ?: true }
        return list.map { shiftDto(it) }
    }

    @Transactional(readOnly = true)
    fun currentShift(branchId: UUID): ShiftDto? =
        shifts.findByCashierIdAndBranchIdAndStatusAndDeletedAtIsNull(TaallamContext.require().requireUser(), branchId, ShiftStatus.OPEN)?.let { shiftDto(it) }

    private fun expectedCash(s: CashierShift): Long {
        val cashIn = payments.findAllByShiftIdAndDeletedAtIsNull(s.id).filter { it.method == PaymentMethod.CASH && it.status in SETTLED }.sumOf { it.amountMinor }
        return s.openingFloatMinor + cashIn + (counter.totals(s.id)["CASH"] ?: 0L) - cashOut(s)
    }

    private fun cashOut(s: CashierShift): Long = jdbc.queryForObject(
        """select coalesce(sum(r.amount_minor), 0) from finance.payment_reversal r join finance.payment p on p.id = r.payment_id
           where r.shift_id = ? and r.status = 'POSTED' and p.method = 'CASH'""",
        Long::class.java, s.id,
    ) ?: 0L

    fun shiftDto(s: CashierShift): ShiftDto {
        val ps = payments.findAllByShiftIdAndDeletedAtIsNull(s.id).filter { it.status in SETTLED }
        val byMethod = ps.groupBy { it.method.name }.mapValues { (_, l) -> l.sumOf { it.amountMinor - it.refundedMinor } }.toMutableMap()
        counter.totals(s.id).forEach { (m, v) -> byMethod.merge(m, v, Long::plus) }
        val totals = byMethod.mapValues { MoneyDto.of(it.value, s.currency) }
        val expected = s.expectedMinor ?: expectedCash(s)
        return ShiftDto(
            s.id, s.branchId, s.cashierId, s.openedAt, s.closedAt, MoneyDto.of(s.openingFloatMinor, s.currency), MoneyDto.of(expected, s.currency),
            s.countedMinor?.let { MoneyDto.of(it, s.currency) }, s.varianceMinor?.let { MoneyDto.of(it, s.currency) }, totals, s.status,
        )
    }

    // ---- reversals (R20.5): requested by one person, approved by another ----

    fun requestReversal(paymentId: UUID, b: ReversalBody): ReversalDto {
        val p = payments.lock(paymentId)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Payment", paymentId)
        access.requireStudent(p.studentId)
        if (b.reason.trim().length < 5) throw DomainException("reason-required", "Give a reason of at least 5 characters")
        if (p.status != PaymentStatus.POSTED && p.status != PaymentStatus.PARTIALLY_REFUNDED) throw DomainException("not-reversible", "Only posted payments can be reversed")
        val left = p.amountMinor - p.refundedMinor
        val amount = when (b.kind) {
            ReversalKind.VOID -> {
                if (p.refundedMinor > 0) throw DomainException("not-voidable", "A partly refunded payment cannot be voided")
                if (b.amount != null && b.amount.amountMinor != p.amountMinor) throw DomainException("void-is-full", "A void reverses the full amount")
                p.amountMinor
            }
            ReversalKind.REFUND -> {
                val a = b.amount ?: throw DomainException("amount-required", "A refund needs an amount")
                if (a.currency != p.currency || a.amountMinor <= 0 || a.amountMinor > left) {
                    throw DomainException("invalid-amount", "The refund must be positive and at most ${MoneyDto.of(left, p.currency)}", mapOf("refundable" to MoneyDto.of(left, p.currency)))
                }
                a.amountMinor
            }
        }
        if (reversals.findAllByPaymentIdAndDeletedAtIsNull(p.id).any { it.status == ReversalStatus.REQUESTED }) {
            throw ConflictException("reversal-pending", "A reversal of this payment is already waiting for approval")
        }
        val r = reversals.save(PaymentReversal(p.id, b.kind, amount, p.currency, b.reason.trim(), TaallamContext.require().requireUser()))
        audit.record("finance.payment.reversal-request", "Payment", p.id, after = mapOf("kind" to b.kind.name, "amount" to amount))
        return r.dto()
    }

    @Transactional(readOnly = true)
    fun listReversals(status: ReversalStatus?): List<ReversalDto> {
        val list = reversals.findAllByDeletedAtIsNullOrderByCreatedAtDesc().filter { status == null || it.status == status }
        val byPayment = payments.findAllById(list.map { it.paymentId }.toSet()).associateBy { it.id }
        return list.filter { r -> byPayment[r.paymentId]?.let { access.visible(it.studentId, it.branchId) } ?: false }.map { it.dto() }
    }

    fun reviewReversal(id: UUID, b: ReviewDecision): ReversalDto {
        val r = reversals.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("PaymentReversal", id) }
        val p = payments.lock(r.paymentId)!!
        access.requireStudent(p.studentId)
        if (r.status != ReversalStatus.REQUESTED) throw ConflictException("already-reviewed", "The reversal was already ${r.status}")
        val user = TaallamContext.require().requireUser()
        if (r.requestedBy == user) throw DomainException("self-approval", "The requester cannot approve their own reversal")
        r.approvedBy = user
        r.decidedAt = calendar.now()
        r.reviewComment = b.comment
        when (b.decision) {
            "REJECT", "RETURN" -> r.status = ReversalStatus.REJECTED
            "APPROVE" -> {
                if (r.amountMinor > p.amountMinor - p.refundedMinor) throw DomainException("not-reversible", "The payment no longer has that much to reverse")
                undoAllocations(p, r.amountMinor)
                p.refundedMinor += r.amountMinor
                p.status = if (p.refundedMinor == p.amountMinor) PaymentStatus.REVERSED else PaymentStatus.PARTIALLY_REFUNDED
                payments.save(p)
                r.shiftId = cashShiftFor(p, r.requestedBy)
                r.status = ReversalStatus.POSTED
                val label = if (r.kind == ReversalKind.VOID) LocalizedText("إلغاء سداد", "Payment void") else LocalizedText("استرداد", "Refund")
                ledger.debit(p.studentId, LedgerKind.REVERSAL, r.id, label, r.amountMinor, r.currency)
                outbox.append(PaymentReversed(currentTenant(), p.id, r.id, r.kind.name, r.amountMinor, r.currency, p.invoiceIds))
            }
            else -> throw DomainException("invalid-decision", "Unknown decision ${b.decision}")
        }
        reversals.save(r)
        audit.record("finance.payment.reversal-review", "PaymentReversal", r.id, after = mapOf("status" to r.status.name))
        return r.dto()
    }

    /** Cash refunded leaves a drawer: the payment's shift while open, else the requester's open shift in that branch. */
    private fun cashShiftFor(p: Payment, requester: UUID): UUID? {
        if (p.method != PaymentMethod.CASH) return null
        p.shiftId?.let { id -> shifts.findById(id).orElse(null)?.takeIf { it.status == ShiftStatus.OPEN }?.let { return it.id } }
        return shifts.findByCashierIdAndBranchIdAndStatusAndDeletedAtIsNull(requester, p.branchId, ShiftStatus.OPEN)?.id
    }

    /** Takes money back from the most recently allocated invoices first, reopening them. */
    private fun undoAllocations(p: Payment, amount: Long) {
        var left = amount
        val allocs = allocations.findAllByPaymentIdAndDeletedAtIsNull(p.id).sortedByDescending { it.createdAt }
        val invs = invoices.lockAll(allocs.map { it.invoiceId }).associateBy { it.id }
        val today = calendar.today()
        for (a in allocs) {
            if (left == 0L) break
            val take = minOf(left, a.amountMinor - a.reversedMinor)
            if (take <= 0) continue
            a.reversedMinor += take
            allocations.save(a)
            invs.getValue(a.invoiceId).apply { paidMinor -= take; refreshStatus(today) }.also { invoices.save(it) }
            left -= take
        }
    }

    // ---- views ----

    @Transactional(readOnly = true)
    fun get(id: UUID): PaymentDto {
        val p = payments.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("Payment", id) }
        if (!access.visible(p.studentId, p.branchId)) throw NotFoundException("Payment", id)
        return dto(p)
    }

    fun dto(p: Payment): PaymentDto = dtos(listOf(p)).single()

    fun dtos(list: List<Payment>): List<PaymentDto> {
        if (list.isEmpty()) return emptyList()
        val ids = list.map { it.id }
        val allocs = allocations.findAllByPaymentIdInAndDeletedAtIsNull(ids).groupBy { it.paymentId }
        val recs = receipts.findAllByPaymentIdIn(ids).associateBy { it.paymentId }
        return list.map { p ->
            PaymentDto(
                p.studentId, p.method, MoneyDto.of(p.amountMinor, p.currency), p.payerGuardianId, p.shiftId, p.reference,
                allocs[p.id].orEmpty().map { AllocationDto(it.invoiceId, MoneyDto.of(it.amountMinor - it.reversedMinor, p.currency)) },
                recs[p.id]?.takeIf { it.offline }?.number, p.collectedAt, p.id, p.status, recs[p.id]?.id, recs[p.id]?.number, p.postedAt, p.cashierId,
            )
        }
    }
}

private fun PaymentReversal.dto() = ReversalDto(id, paymentId, kind, MoneyDto.of(amountMinor, currency), reason, status, requestedBy, approvedBy)
