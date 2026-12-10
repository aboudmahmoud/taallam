package app.taallam.finance.internal

import app.taallam.academic.AcademicApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.people.PeopleApi
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import java.util.UUID

enum class ColumnType { STRING, NUMBER, MONEY, DATE, PERCENT }

data class ReportColumn(val key: String, val label: LocalizedText, val type: ColumnType)

/** Contract schema TabularReport. MONEY cells are minor units; [currency] says which. */
data class TabularReport(val columns: List<ReportColumn>, val rows: List<Map<String, Any?>>, val totals: Map<String, Any?>, val currency: String)

private fun col(key: String, ar: String, en: String, type: ColumnType = ColumnType.STRING) = ReportColumn(key, LocalizedText(ar, en), type)

/** Finance reports (M22, R22.3), each scoped to the caller's branches. */
@Service
@Transactional(readOnly = true)
class FinanceReports(
    private val payments: PaymentRepository,
    private val receipts: ReceiptRepository,
    private val reversals: PaymentReversalRepository,
    private val invoices: InvoiceRepository,
    private val lines: InvoiceLineRepository,
    private val items: FeeItemRepository,
    private val grants: DiscountGrantRepository,
    private val rules: DiscountRuleRepository,
    private val shifts: CashierShiftRepository,
    private val expenses: ExpenseRepository,
    private val categories: ExpenseCategoryRepository,
    private val runs: PayrollRunRepository,
    private val backOffice: BackOfficeService,
    private val paymentService: PaymentService,
    private val counter: CounterSalesService,
    private val people: PeopleApi,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val access: FinanceAccess,
    private val calendar: FinanceCalendar,
    private val identity: IdentityApi,
) {
    fun build(report: String, from: LocalDate?, to: LocalDate?, branchId: UUID?, groupBy: String?): TabularReport {
        branchId?.let { access.requireBranch(it) }
        val today = calendar.today()
        val start = from ?: today.withDayOfMonth(1)
        val end = to ?: today
        if (end.isBefore(start)) throw DomainException("invalid-range", "to is before from")
        val branches = access.branches()?.let { allowed -> if (branchId != null) setOf(branchId) else allowed } ?: branchId?.let { setOf(it) }
        fun inScope(b: UUID) = branches == null || b in branches
        return when (report) {
            "daily-collections" -> collections(start, end, groupBy ?: "DAY", ::inScope)
            "outstanding" -> outstanding(end, groupBy ?: "STUDENT", ::inScope)
            "aging" -> aging(end, ::inScope)
            "revenue-by-fee-type" -> revenue(start, end, ::inScope)
            "discounts" -> discounts(::inScope)
            "cashier-reconciliation" -> reconciliation(start, end, ::inScope)
            "expenses" -> expenseReport(start, end, ::inScope)
            "payroll" -> payroll(start, end, ::inScope)
            else -> throw DomainException("unknown-report", "Unknown report $report")
        }
    }

    private fun collections(from: LocalDate, to: LocalDate, groupBy: String, inScope: (UUID) -> Boolean): TabularReport {
        val list = payments.postedBetween(calendar.dayStart(from), calendar.dayStart(to.plusDays(1))).filter { inScope(it.branchId) }
        val refunds = reversals.postedBetween(calendar.dayStart(from), calendar.dayStart(to.plusDays(1)))
            .filter { r -> list.any { it.id == r.paymentId } || payments.findById(r.paymentId).map { inScope(it.branchId) }.orElse(false) }
        val byPayment = payments.findAllById(refunds.map { it.paymentId }.distinct()).associateBy { it.id }
        val keyOf: (Payment, java.time.Instant) -> String = { p, at ->
            when (groupBy) {
                "CASHIER" -> p.cashierId?.toString() ?: "ONLINE"
                "BRANCH" -> p.branchId.toString()
                "STUDENT" -> p.studentId.toString()
                else -> calendar.localDate(at).toString()
            }
        }
        data class Acc(var count: Int = 0, var gross: Long = 0, var refunded: Long = 0, val methods: MutableMap<String, Long> = sortedMapOf())
        val acc = sortedMapOf<String, Acc>()
        list.forEach { p -> acc.getOrPut(keyOf(p, p.postedAt!!)) { Acc() }.apply { count++; gross += p.amountMinor; methods.merge(p.method.name, p.amountMinor, Long::plus) } }
        counter.between(calendar.dayStart(from), calendar.dayStart(to.plusDays(1))).filter { inScope(it.branchId) }.forEach { c ->
            val k = when (groupBy) {
                "CASHIER" -> c.cashierId.toString()
                "BRANCH" -> c.branchId.toString()
                "STUDENT" -> c.studentId?.toString() ?: "COUNTER"
                else -> calendar.localDate(c.at).toString()
            }
            acc.getOrPut(k) { Acc() }.apply { count++; gross += c.amountMinor; methods.merge(c.method, c.amountMinor, Long::plus) }
        }
        refunds.forEach { r -> byPayment[r.paymentId]?.let { p -> acc.getOrPut(keyOf(p, r.decidedAt!!)) { Acc() }.refunded += r.amountMinor } }
        val labels = labelsFor(groupBy, acc.keys)
        val methods = PaymentMethod.entries.map { it.name }
        val rows = acc.map { (k, a) ->
            mapOf("key" to (labels[k] ?: k), "count" to a.count, "gross" to a.gross, "refunded" to a.refunded, "net" to a.gross - a.refunded) + methods.associateWith { a.methods[it] ?: 0L }
        }
        val columns = listOf(
            col("key", "البند", "Group"), col("count", "عدد العمليات", "Payments", ColumnType.NUMBER), col("gross", "إجمالي التحصيل", "Collected", ColumnType.MONEY),
            col("refunded", "المسترد", "Refunded", ColumnType.MONEY), col("net", "الصافي", "Net", ColumnType.MONEY),
        ) + methods.map { col(it, methodAr(it), it.lowercase().replaceFirstChar { c -> c.uppercase() }, ColumnType.MONEY) }
        return TabularReport(columns, rows, totals(rows, listOf("count", "gross", "refunded", "net") + methods), calendar.currency())
    }

    private fun outstanding(asOf: LocalDate, groupBy: String, inScope: (UUID) -> Boolean): TabularReport {
        val open = invoices.issuedUntil(asOf).filter { it.status in UNPAID && it.balanceMinor > 0 && inScope(it.branchId) }
        val classes = if (groupBy == "CLASS" || groupBy == "GRADE") people.currentClasses(open.map { it.studentId }.distinct()) else emptyMap()
        val classInfo = academic.classes(classes.values.toSet())
        val key: (Invoice) -> String = { i ->
            when (groupBy) {
                "CLASS" -> classes[i.studentId]?.toString() ?: "-"
                "GRADE" -> classes[i.studentId]?.let { classInfo[it]?.gradeNodeId?.toString() } ?: "-"
                "BRANCH" -> i.branchId.toString()
                else -> i.studentId.toString()
            }
        }
        val grouped = open.groupBy(key)
        val labels = labelsFor(groupBy, grouped.keys)
        val rows = grouped.map { (k, l) ->
            mapOf(
                "key" to (labels[k] ?: k), "invoices" to l.size, "balance" to l.sumOf { it.balanceMinor },
                "overdue" to l.filter { it.dueOn.isBefore(asOf) }.sumOf { it.balanceMinor }, "oldestDue" to l.minOf { it.dueOn }.toString(),
            )
        }.sortedByDescending { it["balance"] as Long }
        val columns = listOf(
            col("key", "البند", "Group"), col("invoices", "عدد الفواتير", "Invoices", ColumnType.NUMBER), col("balance", "المتبقي", "Outstanding", ColumnType.MONEY),
            col("overdue", "المتأخر", "Overdue", ColumnType.MONEY), col("oldestDue", "أقدم استحقاق", "Oldest due", ColumnType.DATE),
        )
        return TabularReport(columns, rows, totals(rows, listOf("invoices", "balance", "overdue")), calendar.currency())
    }

    private fun aging(asOf: LocalDate, inScope: (UUID) -> Boolean): TabularReport {
        val open = invoices.issuedUntil(asOf).filter { it.status in UNPAID && it.balanceMinor > 0 && inScope(it.branchId) }
        val buckets = listOf("current", "d1_30", "d31_60", "d61_90", "d90_plus")
        val byStudent = open.groupBy { it.studentId }
        val labels = labelsFor("STUDENT", byStudent.keys.map { it.toString() }.toSet())
        val rows = byStudent.map { (s, l) ->
            val row = buckets.associateWith { 0L }.toMutableMap<String, Any?>()
            l.forEach { i ->
                val days = ChronoUnit.DAYS.between(i.dueOn, asOf)
                val b = when { days <= 0 -> "current"; days <= 30 -> "d1_30"; days <= 60 -> "d31_60"; days <= 90 -> "d61_90"; else -> "d90_plus" }
                row[b] = (row[b] as Long) + i.balanceMinor
            }
            row["key"] = labels[s.toString()] ?: s.toString()
            row["total"] = l.sumOf { it.balanceMinor }
            row.toMap()
        }.sortedByDescending { it["total"] as Long }
        val columns = listOf(
            col("key", "الطالب", "Student"), col("current", "غير مستحق", "Not due", ColumnType.MONEY), col("d1_30", "1–30 يوم", "1–30 days", ColumnType.MONEY),
            col("d31_60", "31–60 يوم", "31–60 days", ColumnType.MONEY), col("d61_90", "61–90 يوم", "61–90 days", ColumnType.MONEY),
            col("d90_plus", "أكثر من 90 يوم", "90+ days", ColumnType.MONEY), col("total", "الإجمالي", "Total", ColumnType.MONEY),
        )
        return TabularReport(columns, rows, totals(rows, buckets + "total"), calendar.currency())
    }

    private fun revenue(from: LocalDate, to: LocalDate, inScope: (UUID) -> Boolean): TabularReport {
        val list = invoices.issuedUntil(to).filter { !it.issuedOn.isBefore(from) && inScope(it.branchId) }
        val byId = list.associateBy { it.id }
        val ls = lines.findAllByInvoiceIdInAndDeletedAtIsNull(byId.keys)
        val itemKinds = items.findAllById(ls.map { it.feeItemId }.toSet()).associateBy { it.id }
        val rows = ls.groupBy { itemKinds[it.feeItemId]?.kind ?: FeeKind.OTHER }.map { (kind, l) ->
            mapOf("key" to kind.arabic(), "kind" to kind.name, "billed" to l.sumOf { it.amountMinor }, "discounts" to l.sumOf { it.discountMinor }, "net" to l.sumOf { it.amountMinor - it.discountMinor })
        }.sortedByDescending { it["billed"] as Long }
        val columns = listOf(
            col("key", "نوع الرسوم", "Fee type"), col("billed", "المطالب به", "Billed", ColumnType.MONEY), col("discounts", "الخصومات", "Discounts", ColumnType.MONEY),
            col("net", "الصافي", "Net", ColumnType.MONEY),
        )
        return TabularReport(columns, rows, totals(rows, listOf("billed", "discounts", "net")), calendar.currency())
    }

    private fun discounts(inScope: (UUID) -> Boolean): TabularReport {
        val all = grants.findAllByDeletedAtIsNullOrderByCreatedAtDesc()
        val branches = people.studentBranches(all.map { it.studentId }.distinct())
        val list = all.filter { g -> branches[g.studentId]?.let(inScope) ?: false }
        val ruleById = rules.findAllById(list.map { it.ruleId }.toSet()).associateBy { it.id }
        val rows = list.groupBy { it.ruleId }.map { (ruleId, l) ->
            val rule = ruleById[ruleId]
            mapOf(
                "key" to (rule?.name?.ar ?: ruleId.toString()), "kind" to rule?.kind?.name, "approved" to l.count { it.status == GrantStatus.APPROVED },
                "pending" to l.count { it.status == GrantStatus.PENDING }, "rejected" to l.count { it.status == GrantStatus.REJECTED },
                "granted" to l.filter { it.status == GrantStatus.APPROVED }.sumOf { it.amountMinor }, "applied" to l.sumOf { it.appliedMinor },
            )
        }
        val columns = listOf(
            col("key", "الخصم", "Discount"), col("approved", "معتمد", "Approved", ColumnType.NUMBER), col("pending", "قيد المراجعة", "Pending", ColumnType.NUMBER),
            col("rejected", "مرفوض", "Rejected", ColumnType.NUMBER), col("granted", "قيمة المعتمد", "Granted", ColumnType.MONEY), col("applied", "المطبّق", "Applied", ColumnType.MONEY),
        )
        return TabularReport(columns, rows, totals(rows, listOf("approved", "pending", "rejected", "granted", "applied")), calendar.currency())
    }

    private fun reconciliation(from: LocalDate, to: LocalDate, inScope: (UUID) -> Boolean): TabularReport {
        val list = shifts.openedBetween(calendar.dayStart(from), calendar.dayStart(to.plusDays(1))).filter { inScope(it.branchId) }
        val rows = list.map { s ->
            val d = paymentService.shiftDto(s)
            mapOf(
                "key" to calendar.localDate(s.openedAt).toString(), "cashier" to s.cashierId.toString(), "status" to s.status.name,
                "float" to s.openingFloatMinor, "expected" to d.expectedCash.amountMinor, "counted" to d.countedCash?.amountMinor,
                "variance" to d.variance?.amountMinor, "nonCash" to d.totalsByMethod.filterKeys { it != "CASH" }.values.sumOf { it.amountMinor },
            )
        }
        val columns = listOf(
            col("key", "اليوم", "Day", ColumnType.DATE), col("cashier", "الكاشير", "Cashier"), col("status", "الحالة", "Status"),
            col("float", "العهدة الافتتاحية", "Opening float", ColumnType.MONEY), col("expected", "النقدية المتوقعة", "Expected cash", ColumnType.MONEY),
            col("counted", "النقدية الفعلية", "Counted", ColumnType.MONEY), col("variance", "الفرق", "Variance", ColumnType.MONEY),
            col("nonCash", "غير نقدي", "Non-cash", ColumnType.MONEY),
        )
        return TabularReport(columns, rows, totals(rows, listOf("float", "expected", "counted", "variance", "nonCash")), calendar.currency())
    }

    private fun expenseReport(from: LocalDate, to: LocalDate, inScope: (UUID) -> Boolean): TabularReport {
        val list = expenses.between(from, to).filter { inScope(it.branchId) && it.status != ExpenseStatus.REJECTED }
        val names = categories.findAllById(list.map { it.categoryId }.toSet()).associate { it.id to it.name.ar }
        val rows = list.groupBy { it.categoryId }.map { (c, l) ->
            mapOf("key" to (names[c] ?: c.toString()), "count" to l.size, "approved" to l.filter { it.status != ExpenseStatus.PENDING }.sumOf { it.amountMinor }, "pending" to l.filter { it.status == ExpenseStatus.PENDING }.sumOf { it.amountMinor })
        }
        val columns = listOf(
            col("key", "البند", "Category"), col("count", "العدد", "Count", ColumnType.NUMBER), col("approved", "معتمد", "Approved", ColumnType.MONEY),
            col("pending", "قيد الاعتماد", "Pending", ColumnType.MONEY),
        )
        return TabularReport(columns, rows, totals(rows, listOf("count", "approved", "pending")), calendar.currency())
    }

    private fun payroll(from: LocalDate, to: LocalDate, inScope: (UUID) -> Boolean): TabularReport {
        val periods = generateSequence(java.time.YearMonth.from(from)) { it.plusMonths(1) }.takeWhile { !it.isAfter(java.time.YearMonth.from(to)) }.map { it.toString() }.toSet()
        val list = runs.findAllByDeletedAtIsNullOrderByPeriodDesc().filter { it.period in periods && (it.branchId?.let(inScope) ?: true) }
        val rows = list.map { r ->
            val d = backOffice.dto(r)
            mapOf(
                "key" to r.period, "status" to r.status.name, "staff" to d.lines.size, "base" to d.lines.sumOf { it.base.amountMinor },
                "sessionsPay" to d.lines.sumOf { it.sessionsPay.amountMinor }, "deductions" to d.lines.sumOf { it.deductions.amountMinor }, "net" to r.totalMinor,
            )
        }
        val columns = listOf(
            col("key", "الشهر", "Period"), col("status", "الحالة", "Status"), col("staff", "عدد الموظفين", "Staff", ColumnType.NUMBER),
            col("base", "الأساسي", "Base", ColumnType.MONEY), col("sessionsPay", "الحصص", "Sessions", ColumnType.MONEY),
            col("deductions", "الخصومات", "Deductions", ColumnType.MONEY), col("net", "الصافي", "Net", ColumnType.MONEY),
        )
        return TabularReport(columns, rows, totals(rows, listOf("staff", "base", "sessionsPay", "deductions", "net")), calendar.currency())
    }

    /** Readable names for grouping keys (student code and name, class or branch name). */
    private fun labelsFor(groupBy: String, keys: Set<String>): Map<String, String> {
        val ids = keys.mapNotNull { runCatching { UUID.fromString(it) }.getOrNull() }
        return when (groupBy) {
            "STUDENT" -> people.studentSummaries(ids).associate { it.id.toString() to "${it.studentCode} – ${it.fullName.ar}" }
            "CLASS" -> academic.classes(ids).mapKeys { it.key.toString() }.mapValues { it.value.name.ar }
            "GRADE" -> ids.mapNotNull { academic.gradeNode(it) }.associate { it.id.toString() to it.name.ar }
            "BRANCH" -> tenancy.branches().filter { it.id in ids }.associate { it.id.toString() to it.name.ar }
            "CASHIER" -> identity.contacts(ids).entries.associate { it.key.toString() to it.value.displayName }
            else -> emptyMap()
        }
    }

    private fun totals(rows: List<Map<String, Any?>>, keys: List<String>): Map<String, Any?> =
        keys.associateWith { k -> rows.sumOf { (it[k] as? Number)?.toLong() ?: 0L } } + ("key" to "الإجمالي")

    private fun methodAr(m: String) = when (m) {
        "CASH" -> "نقدي"; "TRANSFER" -> "تحويل"; "CARD" -> "بطاقة"; "WALLET" -> "محفظة"; "ONLINE" -> "إلكتروني"; "CHEQUE" -> "شيك"; "KIOSK" -> "فوري"; else -> m
    }
}
