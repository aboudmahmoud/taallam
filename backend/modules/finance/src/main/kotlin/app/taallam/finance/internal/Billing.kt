package app.taallam.finance.internal

import app.taallam.finance.ChargeRequest
import app.taallam.finance.FinanceApi
import app.taallam.finance.InvoicePaid
import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.Money
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.time.LocalDate
import java.util.UUID

data class InvoiceLineDto(val feeItemId: UUID, val description: LocalizedText? = null, val amount: MoneyDto, val discount: MoneyDto? = null)

/** Contract schema Invoice. */
data class InvoiceDto(
    val id: UUID? = null,
    val number: String? = null,
    val studentId: UUID,
    val issuedOn: LocalDate? = null,
    val dueOn: LocalDate,
    val lines: List<InvoiceLineDto>,
    val total: MoneyDto? = null,
    val paid: MoneyDto? = null,
    val balance: MoneyDto? = null,
    val status: InvoiceStatus? = null,
)

data class LedgerEntryDto(
    val id: UUID, val entryDate: LocalDate, val kind: LedgerKind, val description: LocalizedText, val debit: MoneyDto, val credit: MoneyDto,
    val runningBalance: MoneyDto, val sourceId: UUID,
)

data class NextDue(val dueOn: LocalDate, val amount: MoneyDto)

data class StudentLedgerDto(val studentId: UUID, val currency: String, val balance: MoneyDto, val overdue: MoneyDto, val nextDue: NextDue?, val entries: List<LedgerEntryDto>)

data class NewLine(val feeItemId: UUID, val description: LocalizedText, val amountMinor: Long)

data class Page<T>(val items: List<T>, val nextCursor: String?)

/** Invoices, discounts and the student ledger (M19, R19.2–R19.5). */
@Service
@Transactional
class Billing(
    private val invoices: InvoiceRepository,
    private val lines: InvoiceLineRepository,
    private val items: FeeItemRepository,
    private val rules: DiscountRuleRepository,
    private val grants: DiscountGrantRepository,
    private val sequences: NumberSequences,
    private val ledger: Ledger,
    private val access: FinanceAccess,
    private val calendar: FinanceCalendar,
    private val outbox: OutboxWriter,
    private val audit: AuditTrail,
) : FinanceApi {

    fun createInvoice(
        studentId: UUID, branchId: UUID, dueOn: LocalDate, newLines: List<NewLine>, currency: String, source: InvoiceSource, sourceKey: String?,
        issuedOn: LocalDate? = null,
    ): Invoice {
        // No default expression touching fields: Kotlin evaluates defaults on the Spring proxy, whose fields are null.
        val issued = issuedOn ?: calendar.today()
        if (newLines.isEmpty()) throw DomainException("invoice-empty", "An invoice needs at least one line")
        if (newLines.any { it.amountMinor <= 0 }) throw DomainException("invalid-amount", "Line amounts must be positive")
        CurrencyCode(currency)
        val number = "INV-${issued.year}-${sequences.next("INV:${issued.year}").toString().padStart(6, '0')}"
        val invoice = Invoice(studentId, branchId, number, issued, dueOn, currency, source, sourceKey).apply {
            totalMinor = newLines.sumOf { it.amountMinor }
            refreshStatus(calendar.today())
        }
        invoices.save(invoice)
        lines.saveAll(newLines.map { InvoiceLine(invoice.id, it.feeItemId, it.description, it.amountMinor) })
        val kind = if (source == InvoiceSource.LATE_FEE) LedgerKind.LATE_FEE else LedgerKind.INVOICE
        ledger.debit(studentId, kind, invoice.id, LocalizedText("فاتورة $number", "Invoice $number"), invoice.totalMinor, currency, issued)
        return invoice
    }

    // ---- ad-hoc invoices (R19.4) and charges from other modules ----

    fun createAdHoc(b: InvoiceDto): InvoiceDto {
        val branch = access.requireStudent(b.studentId)
        val currency = b.lines.map { it.amount.currency }.distinct().singleOrNull()
            ?: throw DomainException("currency-mismatch", "All lines must use one currency")
        val known = items.findAllById(b.lines.map { it.feeItemId }).filter { !it.isDeleted }.associateBy { it.id }
        val newLines = b.lines.map { l ->
            val item = known[l.feeItemId] ?: throw NotFoundException("FeeItem", l.feeItemId)
            NewLine(item.id, l.description ?: item.name, l.amount.amountMinor)
        }
        val invoice = createInvoice(b.studentId, branch, b.dueOn, newLines, currency, InvoiceSource.AD_HOC, null, b.issuedOn ?: calendar.today())
        audit.record("finance.invoice.create", "Invoice", invoice.id, after = mapOf("number" to invoice.number, "total" to invoice.totalMinor))
        applyApprovedGrants(b.studentId)
        return dto(invoices.findById(invoice.id).get())
    }

    override fun charge(request: ChargeRequest): UUID {
        invoices.findBySourceKey(request.sourceKey)?.let { return it.id }
        val kind = runCatching { FeeKind.valueOf(request.feeKind) }.getOrElse { throw DomainException("invalid-fee-kind", "Unknown fee kind ${request.feeKind}") }
        val item = items.findFirstByKindAndDeletedAtIsNull(kind)
            ?: items.save(FeeItem("SYS-${kind.name}", LocalizedText(kind.arabic(), kind.name.lowercase().replaceFirstChar { it.uppercase() }), kind, optional = true, taxable = false))
        val branch = access.requireStudent(request.studentId)
        val source = when (kind) { FeeKind.APPEAL -> InvoiceSource.APPEAL; FeeKind.TUTORING -> InvoiceSource.TUTORING; else -> InvoiceSource.AD_HOC }
        return createInvoice(request.studentId, branch, request.dueOn, listOf(NewLine(item.id, request.description, request.amountMinor)), request.currency, source, request.sourceKey).id
    }

    @Transactional(readOnly = true)
    override fun isPaid(invoiceId: UUID): Boolean = invoices.findById(invoiceId).map { it.status == InvoiceStatus.PAID }.orElse(false)

    @Transactional(readOnly = true)
    fun list(studentId: UUID?, status: InvoiceStatus?, cursor: String?, limit: Int?): Page<InvoiceDto> {
        val size = (limit ?: 50).coerceIn(1, 200)
        val base = if (studentId != null) {
            access.requireStudent(studentId)
            invoices.findAllByStudentIdAndDeletedAtIsNullOrderByDueOnAscCreatedAtAsc(studentId)
        } else {
            invoices.issuedUntil(LocalDate.of(9999, 12, 31)).filter { access.visible(it.studentId, it.branchId) }
        }
        val filtered = base.filter { status == null || it.status == status }.sortedBy { it.id }
        val after = cursor?.let { runCatching { UUID.fromString(it) }.getOrElse { throw DomainException("invalid-cursor", "Malformed cursor") } }
        val page = filtered.filter { after == null || it.id > after }.take(size + 1)
        val shown = page.take(size)
        return Page(dtos(shown), if (page.size > size) shown.last().id.toString() else null)
    }

    @Transactional(readOnly = true)
    fun ledgerOf(studentId: UUID): StudentLedgerDto {
        access.requireStudent(studentId)
        val currency = calendar.currency()
        var running = 0L
        val entries = ledger.entries(studentId).map { e ->
            running += e.debitMinor - e.creditMinor
            LedgerEntryDto(e.id, e.entryDate, e.kind, e.description, MoneyDto.of(e.debitMinor, e.currency), MoneyDto.of(e.creditMinor, e.currency), MoneyDto.of(running, e.currency), e.sourceId)
        }
        val today = calendar.today()
        val unpaid = invoices.findAllByStudentIdAndDeletedAtIsNullOrderByDueOnAscCreatedAtAsc(studentId).filter { it.status in UNPAID }
        val overdue = unpaid.filter { it.dueOn.isBefore(today) }.sumOf { it.balanceMinor }
        val next = unpaid.firstOrNull { !it.dueOn.isBefore(today) }?.let { NextDue(it.dueOn, MoneyDto.of(it.balanceMinor, it.currency)) }
        val cur = entries.lastOrNull()?.runningBalance?.currency ?: currency
        return StudentLedgerDto(studentId, cur, MoneyDto.of(running, cur), MoneyDto.of(overdue, cur), next, entries)
    }

    // ---- discounts (R19.3) ----

    /** Discount a grant is worth: a percent of the student's targeted, not-yet-discounted invoice lines, or a fixed amount. */
    fun grantAmount(rule: DiscountRule, studentId: UUID): Money {
        val currency = rule.currency ?: calendar.currency()
        if (rule.valueType == ValueType.FIXED) return Money.of(rule.value, CurrencyCode(currency))
        val base = targetLines(rule, studentId).sumOf { (_, l) -> l.amountMinor }
        return Money(base, CurrencyCode(currency)).percent(rule.value)
    }

    /** Applies what is left of each approved grant to the student's unpaid invoices (also after new invoices are issued). */
    fun applyApprovedGrants(studentId: UUID) {
        val ruleById = rules.findAllById(grants.findAllByStudentIdAndStatusAndDeletedAtIsNull(studentId, GrantStatus.APPROVED).map { it.ruleId }).associateBy { it.id }
        grants.findAllByStudentIdAndStatusAndDeletedAtIsNull(studentId, GrantStatus.APPROVED)
            .filter { it.appliedMinor < it.amountMinor }
            .forEach { g -> ruleById[g.ruleId]?.let { apply(g, it) } }
    }

    /**
     * Spreads the unapplied part of [grant] over the targeted unpaid lines: first across invoices in proportion to what each
     * can still absorb (never past its balance), then across that invoice's lines (ADR-0010 largest remainder, no lost piastre).
     */
    fun apply(grant: DiscountGrant, rule: DiscountRule) {
        val remaining = grant.amountMinor - grant.appliedMinor
        if (remaining <= 0) return
        val targets = targetLines(rule, grant.studentId).filter { (inv, _) -> inv.currency == grant.currency }
        if (targets.isEmpty()) return
        val byInvoice = targets.groupBy({ it.first }, { it.second })
        val locked = invoices.lockAll(byInvoice.keys.map { it.id }).associateBy { it.id }
        val caps = byInvoice.mapNotNull { (inv, ls) ->
            val fresh = locked[inv.id] ?: return@mapNotNull null
            val cap = minOf(fresh.balanceMinor, ls.sumOf { it.amountMinor - it.discountMinor })
            if (cap > 0) Triple(fresh, ls, cap) else null
        }
        val capacity = caps.sumOf { it.third }
        if (capacity == 0L) return
        val toApply = minOf(remaining, capacity)
        val currency = CurrencyCode(grant.currency)
        val perInvoice = Money(toApply, currency).allocate(caps.map { BigDecimal.valueOf(it.third) })
        val today = calendar.today()
        caps.zip(perInvoice).forEach { (t, share) ->
            val (invoice, ls, _) = t
            if (share.isZero) return@forEach
            val open = ls.filter { it.amountMinor > it.discountMinor }
            Money(share.amountMinor, currency).allocate(open.map { BigDecimal.valueOf(it.amountMinor - it.discountMinor) }).zip(open).forEach { (m, l) ->
                l.discountMinor += m.amountMinor
            }
            lines.saveAll(open)
            invoice.discountMinor += share.amountMinor
            invoice.refreshStatus(today)
            invoices.save(invoice)
            ledger.credit(invoice.studentId, LedgerKind.DISCOUNT, grant.id, LocalizedText("خصم على ${invoice.number}", "Discount on ${invoice.number}"), share.amountMinor, invoice.currency)
            if (invoice.status == InvoiceStatus.PAID) outbox.append(InvoicePaid(currentTenant(), invoice.id, invoice.studentId))
        }
        grant.appliedMinor += toApply
        grants.save(grant)
    }

    private fun targetLines(rule: DiscountRule, studentId: UUID): List<Pair<Invoice, InvoiceLine>> {
        val open = invoices.findAllByStudentIdAndDeletedAtIsNullOrderByDueOnAscCreatedAtAsc(studentId)
            .filter { it.status in UNPAID && it.source != InvoiceSource.LATE_FEE }
        if (open.isEmpty()) return emptyList()
        val byId = open.associateBy { it.id }
        return lines.findAllByInvoiceIdInAndDeletedAtIsNull(byId.keys)
            .filter { rule.feeItemIds.isEmpty() || it.feeItemId in rule.feeItemIds }
            .map { byId.getValue(it.invoiceId) to it }
    }

    // ---- views ----

    fun dto(i: Invoice): InvoiceDto = dtos(listOf(i)).single()

    fun dtos(list: List<Invoice>): List<InvoiceDto> {
        if (list.isEmpty()) return emptyList()
        val byInvoice = lines.findAllByInvoiceIdInAndDeletedAtIsNull(list.map { it.id }).groupBy { it.invoiceId }
        return list.map { i ->
            InvoiceDto(
                i.id, i.number, i.studentId, i.issuedOn, i.dueOn,
                byInvoice[i.id].orEmpty().map { InvoiceLineDto(it.feeItemId, it.description, MoneyDto.of(it.amountMinor, i.currency), MoneyDto.of(it.discountMinor, i.currency)) },
                MoneyDto.of(i.totalMinor, i.currency), MoneyDto.of(i.paidMinor, i.currency), MoneyDto.of(i.balanceMinor, i.currency), i.status,
            )
        }
    }

}

fun FeeKind.arabic(): String = when (this) {
    FeeKind.TUITION -> "مصروفات دراسية"
    FeeKind.REGISTRATION -> "رسوم تسجيل"
    FeeKind.BOOKS -> "كتب"
    FeeKind.UNIFORM -> "زي مدرسي"
    FeeKind.BUS -> "باص"
    FeeKind.ACTIVITY -> "أنشطة"
    FeeKind.LATE_FEE -> "غرامة تأخير"
    FeeKind.APPEAL -> "رسوم تظلم"
    FeeKind.TUTORING -> "دروس"
    FeeKind.EVENT -> "فعالية"
    FeeKind.OTHER -> "أخرى"
}
