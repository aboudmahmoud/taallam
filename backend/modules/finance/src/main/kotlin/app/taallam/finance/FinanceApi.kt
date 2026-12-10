package app.taallam.finance

import app.taallam.kernel.DomainEvent
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/** Charge another module raises against a student (exam appeal fee, tutoring session, event ticket). */
data class ChargeRequest(
    val studentId: UUID,
    val feeKind: String,
    val description: LocalizedText,
    val amountMinor: Long,
    val currency: String,
    val dueOn: LocalDate,
    /** Unique per charge, so a retried call returns the same invoice. */
    val sourceKey: String,
)

/** Public interface of the finance module (M19–M22). */
interface FinanceApi {
    /** Creates (or returns, for a repeated [ChargeRequest.sourceKey]) an invoice and returns its id. */
    fun charge(request: ChargeRequest): UUID

    /** Whether the invoice is fully paid (appeal workflows wait for payment). */
    fun isPaid(invoiceId: UUID): Boolean
}

data class PaymentPosted(
    override val tenantId: UUID,
    val paymentId: UUID,
    val studentId: UUID,
    val amountMinor: Long,
    val currency: String,
    val receiptNumber: String,
    val invoiceIds: List<UUID>,
    val method: String,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Payment"
    override val aggregateId = paymentId
    override val eventType = "finance.payment-posted"
}

data class InvoicePaid(
    override val tenantId: UUID,
    val invoiceId: UUID,
    val studentId: UUID,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Invoice"
    override val aggregateId = invoiceId
    override val eventType = "finance.invoice-paid"
}

data class PaymentReversed(
    override val tenantId: UUID,
    val paymentId: UUID,
    val reversalId: UUID,
    val kind: String,
    val amountMinor: Long,
    val currency: String,
    /** Invoices the payment had been allocated to. */
    val invoiceIds: List<UUID> = emptyList(),
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Payment"
    override val aggregateId = paymentId
    override val eventType = "finance.payment-reversed"
}

/** A payer who is not an enrolled student (a tutoring external learner, R26.2). */
data class ExternalPayer(val id: UUID, val branchId: UUID, val displayName: String, val userId: UUID?)

/**
 * Lets finance bill payers that another module owns. Implemented by the booking module; finance treats such a payer
 * like a student of [ExternalPayer.branchId] (same scope rules: branch staff, or the payer themself).
 */
fun interface ExternalPayers {
    fun find(ids: Collection<UUID>): Map<UUID, ExternalPayer>
}

/**
 * Money taken at the counter that is not against an invoice (a shop sale, a canteen wallet top-up). Cash needs the
 * caller's open cashier shift and counts in its expected cash; every sale has a receipt number and shows in collections.
 */
data class CounterSaleRequest(
    val branchId: UUID,
    val amountMinor: Long,
    val currency: String,
    /** CASH, CARD, TRANSFER, WALLET or CHEQUE; all but CASH and WALLET need [reference]. */
    val method: String,
    val reference: String?,
    val description: LocalizedText,
    val studentId: UUID?,
    /** Unique per sale, so a retried call returns the same receipt. */
    val sourceKey: String,
)

data class CounterReceipt(val id: UUID, val number: String)

/** Call inside a tenant transaction. */
interface CounterSales {
    fun record(request: CounterSaleRequest): CounterReceipt

    /** Cancels a sale and gives the money back, while the shift that took it is open. */
    fun void(id: UUID, reason: String)
}

/** Approved leave of one staff member, as days of the requested range. */
data class StaffLeaveDays(val staffId: UUID, val paid: Boolean, val days: Set<LocalDate>)

/** Implemented by the HR add-on: payroll deducts unpaid leave and forgives absences covered by paid leave. */
fun interface StaffLeave {
    fun approved(from: LocalDate, to: LocalDate): List<StaffLeaveDays>
}

/** Adjustments other modules make to the charges they raised (tutoring cancellations, R26.4). Call inside a tenant transaction. */
interface ChargeAdjustments {
    /** How much of the invoice has been paid (net of refunds). */
    fun paidMinor(invoiceId: UUID): Long

    /** Voids an invoice nothing was paid on; returns false (and changes nothing) when it was paid in part or in full. */
    fun cancelCharge(invoiceId: UUID, reason: String): Boolean

    /**
     * Requests a refund of up to [amountMinor] from the payments allocated to the invoice, as the current user. The refund
     * waits for a second person's approval like any reversal (R20.5). Returns the reversal ids requested.
     */
    fun requestRefund(invoiceId: UUID, amountMinor: Long, reason: String): List<UUID>
}
