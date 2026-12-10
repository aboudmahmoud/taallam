package app.taallam.finance.internal

import app.taallam.attendance.AttendanceApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.Money
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.math.RoundingMode
import java.time.LocalDate
import java.time.YearMonth
import java.time.format.DateTimeParseException
import java.util.UUID

data class ExchangeRateDto(val base: String, val quote: String, val rate: String, val validFrom: LocalDate)

data class ExpenseDto(
    val id: UUID? = null, val branchId: UUID, val categoryId: UUID, val amount: MoneyDto, val spentOn: LocalDate, val description: String? = null,
    val attachmentFileId: UUID? = null, val status: ExpenseStatus? = null,
)

data class ExpenseCategoryDto(val id: UUID? = null, val name: LocalizedText)

data class PayrollBody(val period: String, val branchId: UUID? = null)
data class PayrollAction(val action: String, val comment: String? = null)

data class PayrollLineDto(
    val staffId: UUID, val base: MoneyDto, val sessions: Int, val sessionsPay: MoneyDto, val tutoringShare: MoneyDto, val deductions: MoneyDto, val net: MoneyDto,
)

data class PayrollRunDto(val id: UUID, val period: String, val status: PayrollStatus, val total: MoneyDto, val lines: List<PayrollLineDto>, val branchId: UUID?)

/** Expenses (R22.1), payroll (R22.2) and exchange rates (R22.4). */
@Service
@Transactional
class BackOfficeService(
    private val rates: ExchangeRateRepository,
    private val categories: ExpenseCategoryRepository,
    private val expenses: ExpenseRepository,
    private val runs: PayrollRunRepository,
    private val runLines: PayrollLineRepository,
    private val people: PeopleApi,
    private val attendance: AttendanceApi,
    private val leave: org.springframework.beans.factory.ObjectProvider<app.taallam.finance.StaffLeave>,
    private val access: FinanceAccess,
    private val calendar: FinanceCalendar,
    private val audit: AuditTrail,
) {
    // ---- exchange rates ----

    @Transactional(readOnly = true)
    fun listRates(): List<ExchangeRateDto> = rates.findAllByDeletedAtIsNullOrderByValidFromDesc().map { ExchangeRateDto(it.base, it.quote, it.rate.toPlainString(), it.validFrom) }

    fun createRate(b: ExchangeRateDto) {
        val base = CurrencyCode(b.base.uppercase()).code
        val quote = CurrencyCode(b.quote.uppercase()).code
        if (base == quote) throw DomainException("same-currency", "Base and quote must differ")
        val rate = runCatching { BigDecimal(b.rate) }.getOrElse { throw DomainException("invalid-rate", "Rate must be a decimal string") }
        if (rate <= BigDecimal.ZERO || rate.scale() > 8) throw DomainException("invalid-rate", "Rate must be positive with at most 8 decimals")
        rates.findByBaseAndQuoteAndValidFrom(base, quote, b.validFrom)?.let { throw ConflictException("rate-exists", "A rate for $base/$quote from ${b.validFrom} exists") }
        val r = rates.save(ExchangeRate(base, quote, rate, b.validFrom))
        audit.record("finance.exchange-rate.create", "ExchangeRate", r.id, after = mapOf("pair" to "$base/$quote", "rate" to rate.toPlainString()))
    }

    /** Converts with the rate in force on [on] (latest validFrom ≤ on), half-even to the quote currency's minor unit. */
    @Transactional(readOnly = true)
    fun convert(amount: Money, quote: String, on: LocalDate): Money {
        if (amount.currency.code == quote) return amount
        val r = rates.findAllByDeletedAtIsNullOrderByValidFromDesc().firstOrNull { it.base == amount.currency.code && it.quote == quote && !it.validFrom.isAfter(on) }
            ?: throw DomainException("rate-missing", "No ${amount.currency}/$quote rate on $on")
        val target = CurrencyCode(quote)
        return Money.of(amount.toDecimal().multiply(r.rate).setScale(target.minorDigits, RoundingMode.HALF_EVEN), target)
    }

    // ---- expenses ----

    @Transactional(readOnly = true)
    fun listCategories(): List<ExpenseCategoryDto> = categories.findAllByDeletedAtIsNull().map { ExpenseCategoryDto(it.id, it.name) }

    fun createCategory(b: ExpenseCategoryDto): ExpenseCategoryDto = categories.save(ExpenseCategory(b.name)).let { ExpenseCategoryDto(it.id, it.name) }

    @Transactional(readOnly = true)
    fun listExpenses(from: LocalDate?, to: LocalDate?): List<ExpenseDto> {
        val today = calendar.today()
        val allowed = access.branches()
        return expenses.between(from ?: today.withDayOfMonth(1), to ?: today).filter { allowed == null || it.branchId in allowed }.map { it.dto() }
    }

    fun createExpense(b: ExpenseDto): ExpenseDto {
        access.requireBranch(b.branchId)
        categories.findById(b.categoryId).filter { !it.isDeleted }.orElseThrow { NotFoundException("ExpenseCategory", b.categoryId) }
        if (b.amount.amountMinor <= 0) throw DomainException("invalid-amount", "The amount must be positive")
        CurrencyCode(b.amount.currency)
        if (b.spentOn.isAfter(calendar.today())) throw DomainException("spent-in-future", "spentOn is in the future")
        val ctx = TaallamContext.require()
        val e = Expense(b.branchId, b.categoryId, b.amount.amountMinor, b.amount.currency, b.spentOn, b.description?.trim(), b.attachmentFileId, ctx.userId)
        expenses.save(e)
        audit.record("finance.expense.create", "Expense", e.id, after = mapOf("amount" to e.amountMinor, "status" to e.status.name))
        return e.dto()
    }

    /** Approval by someone other than the submitter. */
    fun reviewExpense(id: UUID, b: ReviewDecision): ExpenseDto {
        val e = expenses.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("Expense", id) }
        access.requireBranch(e.branchId)
        if (e.status != ExpenseStatus.PENDING) throw ConflictException("already-reviewed", "The expense was already ${e.status}")
        val user = TaallamContext.require().requireUser()
        if (e.submittedBy == user) throw DomainException("self-approval", "The submitter cannot approve their own expense")
        e.status = when (b.decision) {
            "APPROVE" -> ExpenseStatus.APPROVED
            "REJECT", "RETURN" -> ExpenseStatus.REJECTED
            else -> throw DomainException("invalid-decision", "Unknown decision ${b.decision}")
        }
        e.approvedBy = user
        e.decidedAt = calendar.now()
        expenses.save(e)
        audit.record("finance.expense.review", "Expense", e.id, after = mapOf("status" to e.status.name, "comment" to b.comment))
        return e.dto()
    }

    // ---- payroll ----

    @Transactional(readOnly = true)
    fun listRuns(): List<PayrollRunDto> = runs.findAllByDeletedAtIsNullOrderByPeriodDesc()
        .filter { r -> r.branchId == null || (access.branches()?.contains(r.branchId) ?: true) }.map { dto(it) }

    /**
     * Drafts a month's payroll from contracts in force at the month's end: monthly base, sessions taken × per-session rate,
     * and a deduction of base/30 per recorded absence day (ON_LEAVE is paid). With the HR add-on, approved unpaid leave is
     * deducted the same way and an absence inside approved paid leave is not. Amounts round half-even per line.
     */
    fun prepare(b: PayrollBody): PayrollRunDto {
        val month = try { YearMonth.parse(b.period) } catch (e: DateTimeParseException) { throw DomainException("invalid-period", "Period must be YYYY-MM") }
        b.branchId?.let { access.requireBranch(it) }
        val existing = runs.findAllByDeletedAtIsNullOrderByPeriodDesc().firstOrNull { it.period == b.period && it.branchId == b.branchId }
        if (existing != null) throw ConflictException("payroll-exists", "A payroll run for ${b.period} exists", mapOf("runId" to existing.id))
        val from = month.atDay(1)
        val to = month.atEndOfMonth()
        val terms = people.payTerms(to, b.branchId)
        val currency = calendar.currency()
        val sessions = attendance.sessionsTaught(from, to)
        val recorded = attendance.staffAbsences(from, to)
        val approved = leave.ifAvailable?.approved(from, to).orEmpty().groupBy { it.staffId }
        val absences = (recorded.keys + approved.keys).associateWith { id ->
            val (paid, unpaid) = approved[id].orEmpty().partition { it.paid }
            (recorded[id].orEmpty() - paid.flatMap { it.days }.toSet() + unpaid.flatMap { it.days }).size
        }
        val run = runs.save(PayrollRun(b.branchId, b.period, currency, TaallamContext.require().userId))
        val lines = terms.filter { it.currency == currency }.map { t ->
            val base = if (t.payBasis == "PER_SESSION") 0L else t.monthlyMinor ?: 0L
            val count = if (t.payBasis == "MONTHLY") 0 else sessions[t.staffId] ?: 0
            val sessionsPay = Math.multiplyExact(count.toLong(), t.perSessionMinor ?: 0L)
            val absent = absences[t.staffId] ?: 0
            val deductions = minOf(
                base,
                BigDecimal.valueOf(base).multiply(BigDecimal(absent)).divide(BigDecimal(30), 0, RoundingMode.HALF_EVEN).toLong(),
            )
            PayrollLine(run.id, t.staffId, base, count, sessionsPay, deductions, base + sessionsPay - deductions, absent)
        }
        runLines.saveAll(lines)
        run.totalMinor = lines.sumOf { it.netMinor }
        runs.save(run)
        audit.record("finance.payroll.prepare", "PayrollRun", run.id, after = mapOf("period" to b.period, "total" to run.totalMinor, "lines" to lines.size))
        return dto(run)
    }

    /** APPROVE (by someone other than the preparer), POST (approved → posted, final), RETURN (approved → draft). */
    fun transition(id: UUID, b: PayrollAction): PayrollRunDto {
        val run = runs.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("PayrollRun", id) }
        run.branchId?.let { access.requireBranch(it) }
        val user = TaallamContext.require().requireUser()
        when (b.action) {
            "APPROVE" -> {
                if (run.status != PayrollStatus.DRAFT) throw ConflictException("invalid-transition", "Only a draft can be approved")
                if (run.preparedBy == user) throw DomainException("self-approval", "The preparer cannot approve the payroll")
                run.status = PayrollStatus.APPROVED
                run.approvedBy = user
            }
            "POST" -> {
                if (run.status != PayrollStatus.APPROVED) throw ConflictException("invalid-transition", "Only an approved payroll can be posted")
                run.status = PayrollStatus.POSTED
                run.postedAt = calendar.now()
            }
            "RETURN" -> {
                if (run.status != PayrollStatus.APPROVED) throw ConflictException("invalid-transition", "Only an approved payroll can be returned")
                run.status = PayrollStatus.DRAFT
                run.approvedBy = null
            }
            else -> throw DomainException("invalid-action", "Unknown action ${b.action}")
        }
        runs.save(run)
        audit.record("finance.payroll.${b.action.lowercase()}", "PayrollRun", run.id, after = mapOf("status" to run.status.name, "comment" to b.comment))
        return dto(run)
    }

    fun dto(r: PayrollRun): PayrollRunDto = PayrollRunDto(
        r.id, r.period, r.status, MoneyDto.of(r.totalMinor, r.currency),
        runLines.findAllByRunIdAndDeletedAtIsNull(r.id).map {
            PayrollLineDto(
                it.staffId, MoneyDto.of(it.baseMinor, r.currency), it.sessions, MoneyDto.of(it.sessionsMinor, r.currency), MoneyDto.of(it.tutoringMinor, r.currency),
                MoneyDto.of(it.deductionsMinor, r.currency), MoneyDto.of(it.netMinor, r.currency),
            )
        },
        r.branchId,
    )
}

private fun Expense.dto() = ExpenseDto(id, branchId, categoryId, MoneyDto.of(amountMinor, currency), spentOn, description, attachmentFileId, status)
