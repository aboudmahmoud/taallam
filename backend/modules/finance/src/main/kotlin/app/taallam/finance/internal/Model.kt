package app.taallam.finance.internal

import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.Money
import app.taallam.platform.persistence.JsonListConverter
import app.taallam.platform.persistence.JsonMapConverter
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.UuidListConverter
import app.taallam.platform.persistence.TenantEntity
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.data.jpa.repository.Lock
import org.springframework.data.jpa.repository.Query
import jakarta.persistence.LockModeType
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/** Contract schema Money. */
data class MoneyDto(val amountMinor: Long, val currency: String) {
    fun toMoney() = Money(amountMinor, CurrencyCode(currency))

    companion object {
        fun of(m: Money) = MoneyDto(m.amountMinor, m.currency.code)
        fun of(minor: Long, currency: String) = MoneyDto(minor, currency)
    }
}

enum class FeeKind { TUITION, REGISTRATION, BOOKS, UNIFORM, BUS, ACTIVITY, LATE_FEE, APPEAL, TUTORING, EVENT, OTHER }
enum class StructureStatus { DRAFT, ACTIVE, ARCHIVED }
enum class DiscountKind { SIBLING, STAFF_CHILD, MERIT, EARLY_PAYMENT, MANUAL }
enum class ValueType { PERCENT, FIXED }
enum class GrantStatus { PENDING, APPROVED, REJECTED }
enum class InvoiceStatus { OPEN, PARTIAL, PAID, VOID, OVERDUE }
val UNPAID = listOf(InvoiceStatus.OPEN, InvoiceStatus.PARTIAL, InvoiceStatus.OVERDUE)
enum class InvoiceSource { ASSIGNMENT, AD_HOC, LATE_FEE, APPEAL, TUTORING }
enum class PaymentMethod { CASH, TRANSFER, CARD, WALLET, ONLINE, CHEQUE, KIOSK }
enum class PaymentStatus { PENDING, POSTED, REVERSED, PARTIALLY_REFUNDED, FAILED }
val SETTLED = listOf(PaymentStatus.POSTED, PaymentStatus.PARTIALLY_REFUNDED, PaymentStatus.REVERSED)
enum class ShiftStatus { OPEN, CLOSED }
enum class ReversalKind { VOID, REFUND }
enum class ReversalStatus { REQUESTED, APPROVED, REJECTED, POSTED }
enum class LedgerKind { INVOICE, PAYMENT, DISCOUNT, REVERSAL, LATE_FEE, ADJUSTMENT }
enum class ExpenseStatus { DRAFT, PENDING, APPROVED, REJECTED, POSTED }
enum class PayrollStatus { DRAFT, APPROVED, POSTED }

@Entity
@Table(name = "setting", schema = "finance")
class FinanceSetting : TenantEntity() {
    @Column(name = "late_fee_minor", nullable = false) var lateFeeMinor: Long = 0
    @Column(name = "late_fee_grace_days", nullable = false) var lateFeeGraceDays: Int = 7
    @Column(name = "reminder_days_before", nullable = false) var reminderDaysBefore: Int = 3
    @Column(name = "receipt_footer") var receiptFooter: String? = null
}

@Entity
@Table(name = "fee_item", schema = "finance")
class FeeItem(
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var kind: FeeKind,
    @Column(nullable = false) var optional: Boolean,
    @Column(nullable = false) var taxable: Boolean,
) : TenantEntity()

@Entity
@Table(name = "fee_structure", schema = "finance")
class FeeStructure(
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "grade_node_id", nullable = false, updatable = false) val gradeNodeId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(nullable = false, updatable = false) val currency: String,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: StructureStatus,
    @Column(name = "total_minor", nullable = false) var totalMinor: Long,
) : TenantEntity()

@Entity
@Table(name = "fee_structure_line", schema = "finance")
class FeeStructureLine(
    @Column(name = "structure_id", nullable = false, updatable = false) val structureId: UUID,
    @Column(name = "fee_item_id", nullable = false, updatable = false) val feeItemId: UUID,
    @Column(name = "amount_minor", nullable = false) var amountMinor: Long,
) : TenantEntity()

@Entity
@Table(name = "installment_plan", schema = "finance")
class InstallmentPlan(
    @Column(name = "structure_id", nullable = false, updatable = false) val structureId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(name = "is_default", nullable = false) var isDefault: Boolean,
) : TenantEntity()

@Entity
@Table(name = "installment", schema = "finance")
class Installment(
    @Column(name = "plan_id", nullable = false, updatable = false) val planId: UUID,
    @Column(nullable = false, updatable = false) val ordinal: Int,
    @Column(name = "due_on", nullable = false) var dueOn: LocalDate,
    @Column(name = "share_pct", nullable = false) var sharePct: BigDecimal,
) : TenantEntity()

@Entity
@Table(name = "fee_assignment", schema = "finance")
class FeeAssignment(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "structure_id", nullable = false, updatable = false) val structureId: UUID,
    @Column(name = "plan_id", nullable = false, updatable = false) val planId: UUID,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "optional_items", nullable = false, columnDefinition = "jsonb") var optionalItems: List<UUID>,
    @Column(nullable = false) var status: String = "ACTIVE",
) : TenantEntity()

@Entity
@Table(name = "discount_rule", schema = "finance")
class DiscountRule(
    @Enumerated(EnumType.STRING) @Column(nullable = false) var kind: DiscountKind,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Enumerated(EnumType.STRING) @Column(name = "value_type", nullable = false) var valueType: ValueType,
    @Column(nullable = false) var value: BigDecimal,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb") var conditions: Map<String, Any?>,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "fee_item_ids", nullable = false, columnDefinition = "jsonb") var feeItemIds: List<UUID>,
    @Column(name = "requires_approval", nullable = false) var requiresApproval: Boolean,
    var currency: String?,
) : TenantEntity()

@Entity
@Table(name = "discount_grant", schema = "finance")
class DiscountGrant(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "rule_id", nullable = false, updatable = false) val ruleId: UUID,
    @Column(name = "amount_minor", nullable = false) var amountMinor: Long,
    @Column(nullable = false) var currency: String,
    var justification: String?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: GrantStatus,
    @Column(name = "requested_by") val requestedBy: UUID?,
) : TenantEntity() {
    @Column(name = "reviewed_by") var reviewedBy: UUID? = null
    @Column(name = "reviewed_at") var reviewedAt: Instant? = null
    @Column(name = "review_comment") var reviewComment: String? = null
    @Column(name = "applied_minor", nullable = false) var appliedMinor: Long = 0
}

@Entity
@Table(name = "invoice", schema = "finance")
class Invoice(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(nullable = false, updatable = false) val number: String,
    @Column(name = "issued_on", nullable = false) var issuedOn: LocalDate,
    @Column(name = "due_on", nullable = false) var dueOn: LocalDate,
    @Column(nullable = false, updatable = false) val currency: String,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val source: InvoiceSource,
    @Column(name = "source_key", updatable = false) val sourceKey: String?,
) : TenantEntity() {
    @Column(name = "assignment_id") var assignmentId: UUID? = null
    @Column(name = "installment_id") var installmentId: UUID? = null
    @Column(name = "total_minor", nullable = false) var totalMinor: Long = 0
    @Column(name = "discount_minor", nullable = false) var discountMinor: Long = 0
    @Column(name = "paid_minor", nullable = false) var paidMinor: Long = 0
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: InvoiceStatus = InvoiceStatus.OPEN
    @Column(name = "overdue_notified_at") var overdueNotifiedAt: Instant? = null
    @Column(name = "reminded_at") var remindedAt: Instant? = null

    val balanceMinor: Long get() = if (status == InvoiceStatus.VOID) 0 else totalMinor - discountMinor - paidMinor

    /** Recomputes the status after a payment, discount or reversal; [today] decides OVERDUE for unpaid balances. */
    fun refreshStatus(today: LocalDate) {
        if (status == InvoiceStatus.VOID) return
        status = when {
            balanceMinor == 0L -> InvoiceStatus.PAID
            dueOn.isBefore(today) -> InvoiceStatus.OVERDUE
            paidMinor > 0 || discountMinor > 0 -> InvoiceStatus.PARTIAL
            else -> InvoiceStatus.OPEN
        }
    }
}

@Entity
@Table(name = "invoice_line", schema = "finance")
class InvoiceLine(
    @Column(name = "invoice_id", nullable = false, updatable = false) val invoiceId: UUID,
    @Column(name = "fee_item_id", nullable = false, updatable = false) val feeItemId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var description: LocalizedText,
    @Column(name = "amount_minor", nullable = false) var amountMinor: Long,
) : TenantEntity() {
    @Column(name = "discount_minor", nullable = false) var discountMinor: Long = 0
}

@Entity
@Table(name = "cashier_shift", schema = "finance")
class CashierShift(
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "cashier_id", nullable = false, updatable = false) val cashierId: UUID,
    @Column(name = "opened_at", nullable = false, updatable = false) val openedAt: Instant,
    @Column(name = "opening_float_minor", nullable = false, updatable = false) val openingFloatMinor: Long,
    @Column(nullable = false, updatable = false) val currency: String,
) : TenantEntity() {
    @Column(name = "closed_at") var closedAt: Instant? = null
    @Convert(converter = JsonListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "counted_denominations", columnDefinition = "jsonb") var countedDenominations: List<Map<String, Any?>>? = null
    @Column(name = "counted_minor") var countedMinor: Long? = null
    @Column(name = "expected_minor") var expectedMinor: Long? = null
    @Column(name = "variance_minor") var varianceMinor: Long? = null
    var note: String? = null
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: ShiftStatus = ShiftStatus.OPEN
}

@Entity
@Table(name = "payment", schema = "finance")
class Payment(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val method: PaymentMethod,
    @Column(name = "amount_minor", nullable = false, updatable = false) val amountMinor: Long,
    @Column(nullable = false, updatable = false) val currency: String,
    @Column(name = "collected_at", nullable = false, updatable = false) val collectedAt: Instant,
    @Column(name = "idempotency_key", updatable = false) val idempotencyKey: String?,
) : TenantEntity() {
    @Column(name = "payer_guardian_id") var payerGuardianId: UUID? = null
    @Column(name = "shift_id") var shiftId: UUID? = null
    @Column(name = "cashier_id") var cashierId: UUID? = null
    var reference: String? = null
    var gateway: String? = null
    @Column(name = "gateway_txn_id") var gatewayTxnId: String? = null
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: PaymentStatus = PaymentStatus.PENDING
    @Column(name = "posted_at") var postedAt: Instant? = null
    @Column(name = "refunded_minor", nullable = false) var refundedMinor: Long = 0
    @Column(name = "checkout_expires_at") var checkoutExpiresAt: Instant? = null
    @Column(name = "checkout_url") var checkoutUrl: String? = null
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "invoice_ids", nullable = false, columnDefinition = "jsonb") var invoiceIds: List<UUID> = emptyList()
}

@Entity
@Table(name = "payment_allocation", schema = "finance")
class PaymentAllocation(
    @Column(name = "payment_id", nullable = false, updatable = false) val paymentId: UUID,
    @Column(name = "invoice_id", nullable = false, updatable = false) val invoiceId: UUID,
    @Column(name = "amount_minor", nullable = false, updatable = false) val amountMinor: Long,
) : TenantEntity() {
    @Column(name = "reversed_minor", nullable = false) var reversedMinor: Long = 0
}

@Entity
@Table(name = "receipt", schema = "finance")
class Receipt(
    @Column(name = "payment_id", nullable = false, updatable = false) val paymentId: UUID,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(nullable = false, updatable = false) val year: Int,
    @Column(updatable = false) val seq: Long?,
    @Column(nullable = false, updatable = false) val number: String,
    @Column(nullable = false, updatable = false) val offline: Boolean,
) : TenantEntity()

@Entity
@Table(name = "receipt_block", schema = "finance")
class ReceiptBlock(
    @Column(name = "shift_id", nullable = false, updatable = false) val shiftId: UUID,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "device_id", nullable = false, updatable = false) val deviceId: String,
    @Column(nullable = false, updatable = false) val prefix: String,
    @Column(name = "from_no", nullable = false, updatable = false) val fromNo: Long,
    @Column(name = "to_no", nullable = false, updatable = false) val toNo: Long,
) : TenantEntity()

@Entity
@Table(name = "payment_reversal", schema = "finance")
class PaymentReversal(
    @Column(name = "payment_id", nullable = false, updatable = false) val paymentId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val kind: ReversalKind,
    @Column(name = "amount_minor", nullable = false, updatable = false) val amountMinor: Long,
    @Column(nullable = false, updatable = false) val currency: String,
    @Column(nullable = false, updatable = false) val reason: String,
    @Column(name = "requested_by", nullable = false, updatable = false) val requestedBy: UUID,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: ReversalStatus = ReversalStatus.REQUESTED
    @Column(name = "approved_by") var approvedBy: UUID? = null
    @Column(name = "decided_at") var decidedAt: Instant? = null
    @Column(name = "review_comment") var reviewComment: String? = null
    @Column(name = "shift_id") var shiftId: UUID? = null
}

@Entity
@Table(name = "exchange_rate", schema = "finance")
class ExchangeRate(
    @Column(nullable = false, updatable = false) val base: String,
    @Column(nullable = false, updatable = false) val quote: String,
    @Column(nullable = false) var rate: BigDecimal,
    @Column(name = "valid_from", nullable = false, updatable = false) val validFrom: LocalDate,
) : TenantEntity()

@Entity
@Table(name = "expense_category", schema = "finance")
class ExpenseCategory(
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
) : TenantEntity()

@Entity
@Table(name = "expense", schema = "finance")
class Expense(
    @Column(name = "branch_id", nullable = false) var branchId: UUID,
    @Column(name = "category_id", nullable = false) var categoryId: UUID,
    @Column(name = "amount_minor", nullable = false) var amountMinor: Long,
    @Column(nullable = false) var currency: String,
    @Column(name = "spent_on", nullable = false) var spentOn: LocalDate,
    var description: String?,
    @Column(name = "attachment_file_id") var attachmentFileId: UUID?,
    @Column(name = "submitted_by") val submittedBy: UUID?,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: ExpenseStatus = ExpenseStatus.PENDING
    @Column(name = "approved_by") var approvedBy: UUID? = null
    @Column(name = "decided_at") var decidedAt: Instant? = null
    @Column(name = "payroll_run_id") var payrollRunId: UUID? = null
}

@Entity
@Table(name = "payroll_run", schema = "finance")
class PayrollRun(
    @Column(name = "branch_id", updatable = false) val branchId: UUID?,
    @Column(nullable = false, updatable = false) val period: String,
    @Column(nullable = false, updatable = false) val currency: String,
    @Column(name = "prepared_by", updatable = false) val preparedBy: UUID?,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: PayrollStatus = PayrollStatus.DRAFT
    @Column(name = "total_minor", nullable = false) var totalMinor: Long = 0
    @Column(name = "approved_by") var approvedBy: UUID? = null
    @Column(name = "posted_at") var postedAt: Instant? = null
}

@Entity
@Table(name = "payroll_line", schema = "finance")
class PayrollLine(
    @Column(name = "run_id", nullable = false, updatable = false) val runId: UUID,
    @Column(name = "staff_id", nullable = false, updatable = false) val staffId: UUID,
    @Column(name = "base_minor", nullable = false) var baseMinor: Long,
    @Column(nullable = false) var sessions: Int,
    @Column(name = "sessions_minor", nullable = false) var sessionsMinor: Long,
    @Column(name = "deductions_minor", nullable = false) var deductionsMinor: Long,
    @Column(name = "net_minor", nullable = false) var netMinor: Long,
    @Column(name = "absent_days", nullable = false) var absentDays: Int,
) : TenantEntity() {
    @Column(name = "tutoring_minor", nullable = false) var tutoringMinor: Long = 0
}

interface FinanceSettingRepository : JpaRepository<FinanceSetting, UUID> {
    fun findFirstByDeletedAtIsNull(): FinanceSetting?
}

interface FeeItemRepository : JpaRepository<FeeItem, UUID> {
    fun findAllByDeletedAtIsNullOrderByCode(): List<FeeItem>
    fun findByCodeAndDeletedAtIsNull(code: String): FeeItem?
    fun findFirstByKindAndDeletedAtIsNull(kind: FeeKind): FeeItem?
}

interface FeeStructureRepository : JpaRepository<FeeStructure, UUID> {
    fun findAllByDeletedAtIsNullOrderByCreatedAt(): List<FeeStructure>
    fun findAllByAcademicYearIdAndDeletedAtIsNullOrderByCreatedAt(yearId: UUID): List<FeeStructure>
}

interface FeeStructureLineRepository : JpaRepository<FeeStructureLine, UUID> {
    fun findAllByStructureIdAndDeletedAtIsNull(structureId: UUID): List<FeeStructureLine>
    fun findAllByStructureIdInAndDeletedAtIsNull(structureIds: Collection<UUID>): List<FeeStructureLine>
}

interface InstallmentPlanRepository : JpaRepository<InstallmentPlan, UUID> {
    fun findAllByStructureIdInAndDeletedAtIsNull(structureIds: Collection<UUID>): List<InstallmentPlan>
}

interface InstallmentRepository : JpaRepository<Installment, UUID> {
    fun findAllByPlanIdInAndDeletedAtIsNullOrderByOrdinal(planIds: Collection<UUID>): List<Installment>
}

interface FeeAssignmentRepository : JpaRepository<FeeAssignment, UUID> {
    fun findByStudentIdAndStructureIdAndStatusAndDeletedAtIsNull(studentId: UUID, structureId: UUID, status: String): FeeAssignment?
}

interface DiscountRuleRepository : JpaRepository<DiscountRule, UUID> {
    fun findAllByDeletedAtIsNullOrderByCreatedAt(): List<DiscountRule>
}

interface DiscountGrantRepository : JpaRepository<DiscountGrant, UUID> {
    fun findAllByDeletedAtIsNullOrderByCreatedAtDesc(): List<DiscountGrant>
    fun findAllByStatusAndDeletedAtIsNullOrderByCreatedAtDesc(status: GrantStatus): List<DiscountGrant>
    fun findAllByStudentIdAndStatusAndDeletedAtIsNull(studentId: UUID, status: GrantStatus): List<DiscountGrant>
    fun existsByStudentIdAndRuleIdAndStatusInAndDeletedAtIsNull(studentId: UUID, ruleId: UUID, statuses: Collection<GrantStatus>): Boolean
}

interface InvoiceRepository : JpaRepository<Invoice, UUID> {
    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select i from Invoice i where i.id in :ids order by i.id")
    fun lockAll(ids: Collection<UUID>): List<Invoice>

    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select i from Invoice i where i.studentId = :studentId and i.deletedAt is null and i.status in :statuses order by i.dueOn, i.createdAt")
    fun lockOpenOfStudent(studentId: UUID, statuses: Collection<InvoiceStatus> = UNPAID): List<Invoice>

    fun findAllByStudentIdAndDeletedAtIsNullOrderByDueOnAscCreatedAtAsc(studentId: UUID): List<Invoice>
    fun findBySourceKey(sourceKey: String): Invoice?

    @Query("select i from Invoice i where i.deletedAt is null and i.status in :statuses and i.dueOn < :day order by i.dueOn")
    fun unpaidDueBefore(day: LocalDate, statuses: Collection<InvoiceStatus> = UNPAID): List<Invoice>

    @Query("select i from Invoice i where i.deletedAt is null and i.status in :statuses and i.dueOn = :day and i.remindedAt is null")
    fun unremindedDueOn(day: LocalDate, statuses: Collection<InvoiceStatus> = listOf(InvoiceStatus.OPEN, InvoiceStatus.PARTIAL)): List<Invoice>

    @Query("select i from Invoice i where i.deletedAt is null and i.status <> :void and i.issuedOn <= :to order by i.dueOn")
    fun issuedUntil(to: LocalDate, void: InvoiceStatus = InvoiceStatus.VOID): List<Invoice>
}

interface InvoiceLineRepository : JpaRepository<InvoiceLine, UUID> {
    fun findAllByInvoiceIdInAndDeletedAtIsNull(invoiceIds: Collection<UUID>): List<InvoiceLine>
}

interface CashierShiftRepository : JpaRepository<CashierShift, UUID> {
    fun findByCashierIdAndBranchIdAndStatusAndDeletedAtIsNull(cashierId: UUID, branchId: UUID, status: ShiftStatus): CashierShift?

    @Query("select s from CashierShift s where s.deletedAt is null and s.openedAt >= :from and s.openedAt < :to order by s.openedAt desc")
    fun openedBetween(from: Instant, to: Instant): List<CashierShift>

    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select s from CashierShift s where s.id = :id")
    fun lock(id: UUID): CashierShift?
}

interface PaymentRepository : JpaRepository<Payment, UUID> {
    fun findByIdempotencyKey(key: String): Payment?
    fun findAllByShiftIdAndDeletedAtIsNull(shiftId: UUID): List<Payment>

    @Lock(LockModeType.PESSIMISTIC_WRITE)
    @Query("select p from Payment p where p.id = :id")
    fun lock(id: UUID): Payment?

    @Query("select p from Payment p where p.deletedAt is null and p.status in :statuses and p.postedAt >= :from and p.postedAt < :to order by p.postedAt")
    fun postedBetween(from: Instant, to: Instant, statuses: Collection<PaymentStatus> = SETTLED): List<Payment>
}

interface PaymentAllocationRepository : JpaRepository<PaymentAllocation, UUID> {
    fun findAllByPaymentIdAndDeletedAtIsNull(paymentId: UUID): List<PaymentAllocation>
    fun findAllByPaymentIdInAndDeletedAtIsNull(paymentIds: Collection<UUID>): List<PaymentAllocation>
    fun findAllByInvoiceIdAndDeletedAtIsNull(invoiceId: UUID): List<PaymentAllocation>
}

interface ReceiptRepository : JpaRepository<Receipt, UUID> {
    fun findByPaymentId(paymentId: UUID): Receipt?
    fun findAllByPaymentIdIn(paymentIds: Collection<UUID>): List<Receipt>
    fun existsByNumber(number: String): Boolean
}

interface ReceiptBlockRepository : JpaRepository<ReceiptBlock, UUID> {
    fun findAllByShiftIdAndDeletedAtIsNull(shiftId: UUID): List<ReceiptBlock>
    fun findAllByPrefixAndDeletedAtIsNull(prefix: String): List<ReceiptBlock>
}

interface PaymentReversalRepository : JpaRepository<PaymentReversal, UUID> {
    fun findAllByDeletedAtIsNullOrderByCreatedAtDesc(): List<PaymentReversal>
    fun findAllByPaymentIdAndDeletedAtIsNull(paymentId: UUID): List<PaymentReversal>

    @Query("select r from PaymentReversal r where r.deletedAt is null and r.status = :posted and r.decidedAt >= :from and r.decidedAt < :to")
    fun postedBetween(from: Instant, to: Instant, posted: ReversalStatus = ReversalStatus.POSTED): List<PaymentReversal>
}

interface ExchangeRateRepository : JpaRepository<ExchangeRate, UUID> {
    fun findAllByDeletedAtIsNullOrderByValidFromDesc(): List<ExchangeRate>
    fun findByBaseAndQuoteAndValidFrom(base: String, quote: String, validFrom: LocalDate): ExchangeRate?
}

interface ExpenseCategoryRepository : JpaRepository<ExpenseCategory, UUID> {
    fun findAllByDeletedAtIsNull(): List<ExpenseCategory>
}

interface ExpenseRepository : JpaRepository<Expense, UUID> {
    @Query("select e from Expense e where e.deletedAt is null and e.spentOn >= :from and e.spentOn <= :to order by e.spentOn desc, e.createdAt desc")
    fun between(from: LocalDate, to: LocalDate): List<Expense>
}

interface PayrollRunRepository : JpaRepository<PayrollRun, UUID> {
    fun findAllByDeletedAtIsNullOrderByPeriodDesc(): List<PayrollRun>
}

interface PayrollLineRepository : JpaRepository<PayrollLine, UUID> {
    fun findAllByRunIdAndDeletedAtIsNull(runId: UUID): List<PayrollLine>
}
