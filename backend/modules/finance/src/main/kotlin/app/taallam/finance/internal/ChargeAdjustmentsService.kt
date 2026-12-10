package app.taallam.finance.internal

import app.taallam.finance.ChargeAdjustments
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Propagation
import org.springframework.transaction.annotation.Transactional
import java.util.UUID

@Service
@Transactional(propagation = Propagation.MANDATORY)
class ChargeAdjustmentsService(
    private val invoices: InvoiceRepository,
    private val allocations: PaymentAllocationRepository,
    private val payments: PaymentRepository,
    private val reversals: PaymentReversalRepository,
    private val paymentService: PaymentService,
    private val ledger: Ledger,
    private val audit: AuditTrail,
) : ChargeAdjustments {

    private fun invoice(id: UUID) = invoices.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("Invoice", id) }

    override fun paidMinor(invoiceId: UUID): Long = invoice(invoiceId).paidMinor

    override fun cancelCharge(invoiceId: UUID, reason: String): Boolean {
        val inv = invoice(invoiceId)
        if (inv.status == InvoiceStatus.VOID) return true
        if (inv.paidMinor > 0) return false
        val open = inv.totalMinor - inv.discountMinor
        inv.status = InvoiceStatus.VOID
        invoices.save(inv)
        if (open > 0) ledger.credit(inv.studentId, LedgerKind.ADJUSTMENT, inv.id, LocalizedText("إلغاء فاتورة ${inv.number}", "Invoice ${inv.number} voided"), open, inv.currency)
        audit.record("finance.invoice.void", "Invoice", inv.id, after = mapOf("reason" to reason))
        return true
    }

    override fun requestRefund(invoiceId: UUID, amountMinor: Long, reason: String): List<UUID> {
        val inv = invoice(invoiceId)
        var left = minOf(amountMinor, inv.paidMinor)
        if (left <= 0) return emptyList()
        val allocs = allocations.findAllByInvoiceIdAndDeletedAtIsNull(inv.id)
        val byPayment = payments.findAllById(allocs.map { it.paymentId }.toSet()).associateBy { it.id }
        val requested = mutableListOf<UUID>()
        // Newest payments first, each refunded at most by what it put on this invoice and still holds.
        for (a in allocs.sortedByDescending { byPayment[it.paymentId]?.postedAt }) {
            if (left <= 0) break
            val p = byPayment[a.paymentId] ?: continue
            if (p.status != PaymentStatus.POSTED && p.status != PaymentStatus.PARTIALLY_REFUNDED) continue
            if (reversals.findAllByPaymentIdAndDeletedAtIsNull(p.id).any { it.status == ReversalStatus.REQUESTED }) continue
            val can = minOf(left, a.amountMinor - a.reversedMinor, p.amountMinor - p.refundedMinor)
            if (can <= 0) continue
            requested += paymentService.requestReversal(p.id, ReversalBody(ReversalKind.REFUND, MoneyDto(can, p.currency), reason)).id
            left -= can
        }
        return requested
    }
}
