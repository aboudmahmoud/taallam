package app.taallam.finance.internal

import app.taallam.academic.AcademicApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.LocalizedText
import app.taallam.people.PeopleApi
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.reporting.Dataset
import app.taallam.platform.reporting.DatasetField.Companion.codes
import app.taallam.platform.reporting.DatasetQuery
import app.taallam.platform.reporting.FieldType
import app.taallam.platform.reporting.field
import app.taallam.platform.search.SearchHit
import app.taallam.platform.search.SearchProvider
import app.taallam.platform.search.inLocale
import app.taallam.platform.security.Authz
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.namedparam.MapSqlParameterSource
import org.springframework.jdbc.core.namedparam.NamedParameterJdbcTemplate
import org.springframework.stereotype.Component
import java.sql.Timestamp
import java.util.UUID

/** The rows of `x` (an invoice or a payment) the caller may see, as [FinanceAccess.visible] decides; null when none. */
private fun scopeSql(p: MapSqlParameterSource): String? {
    val f = DataScope.students { emptySet() }
    if (f.isNothing || f.classIds != null) return null
    val parts = listOfNotNull(
        f.branchIds?.let { p.addValue("branches", it); "x.branch_id in (:branches)" },
        f.studentIds?.let { p.addValue("students", it); "x.student_id in (:students)" },
    )
    return parts.joinToString(" and ").ifEmpty { "true" }
}

/** Invoices and receipts by number (R22.1). Their holders are found through the student search. */
@Component
class FinanceSearch(jdbc: JdbcTemplate, private val people: PeopleApi) : SearchProvider {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val types = setOf("INVOICE", "RECEIPT")

    override fun search(type: String, q: String, limit: Int): List<SearchHit> {
        if (!Authz.has(if (type == "INVOICE") "finance:invoice:view" else "finance:payment:view")) return emptyList()
        val p = MapSqlParameterSource().addValue("q", q).addValue("limit", limit)
        val scope = scopeSql(p) ?: return emptyList()
        val from = if (type == "INVOICE") "finance.invoice x where x.deleted_at is null" else "finance.payment x join finance.receipt r on r.payment_id = x.id and r.deleted_at is null where x.deleted_at is null"
        val (id, number, amount) = if (type == "INVOICE") Triple("x.id", "x.number", "x.total_minor") else Triple("r.id", "r.number", "x.amount_minor")
        data class Found(val id: UUID, val number: String, val student: UUID, val amount: Long, val currency: String, val score: Double)
        val found = named.query(
            """select $id id, $number number, x.student_id, $amount amount, x.currency, case when platform.search_text($number) = platform.search_text(:q) then 1.0 else 0.5 end score
               from $from and $scope and platform.search_vector($number) @@ platform.search_query(:q) order by score desc, x.created_at desc limit :limit""",
            p,
        ) { rs, _ -> Found(rs.getObject("id", UUID::class.java), rs.getString("number"), rs.getObject("student_id", UUID::class.java), rs.getLong("amount"), rs.getString("currency"), rs.getDouble("score")) }
        val names = people.studentSummaries(found.map { it.student }.distinct()).associateBy { it.id }
        val locale = TaallamContext.require().locale
        return found.map { f ->
            SearchHit(type, f.id, f.number, listOfNotNull(names[f.student]?.fullName?.inLocale(locale), "${Signatures.major(f.amount)} ${f.currency}").joinToString(" · "), "/finance?studentId=${f.student}", f.score)
        }
    }
}

/** Names of students and their classes for money rows; external payers have a name and no class. */
@Component
class FinanceNames(private val people: PeopleApi, private val academic: AcademicApi, private val access: FinanceAccess) {
    data class Holder(val code: String?, val name: Any?, val className: LocalizedText?)

    fun holders(ids: Set<UUID>): Map<UUID, Holder> {
        val students = people.studentSummaries(ids.toList()).associateBy { it.id }
        val current = people.currentClasses(students.keys)
        val classes = academic.classes(current.values.toSet())
        return ids.associateWith { id -> students[id]?.let { Holder(it.studentCode, it.fullName, classes[current[id]]?.name) } ?: Holder(null, access.external(id)?.displayName, null) }
    }
}

@Component
class InvoicesDataset(jdbc: JdbcTemplate, private val names: FinanceNames, private val tenancy: TenancyApi) : Dataset {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val key = "invoices"
    override val label = LocalizedText("الفواتير", "Invoices")
    override val permission = "finance:invoice:view"
    override val dateField = "issuedOn"
    override val fields = listOf(
        field("number", "رقم الفاتورة", "Invoice no."), field("studentCode", "كود الطالب", "Student code"), field("student", "الطالب", "Student"),
        field("class", "الفصل", "Class"), field("branch", "الفرع", "Branch"), field("issuedOn", "تاريخ الإصدار", "Issued on", FieldType.DATE),
        field("dueOn", "تاريخ الاستحقاق", "Due on", FieldType.DATE), field("total", "الإجمالي", "Total", FieldType.MONEY), field("discount", "الخصم", "Discount", FieldType.MONEY),
        field("paid", "المدفوع", "Paid", FieldType.MONEY), field("balance", "المتبقي", "Balance", FieldType.MONEY),
        field("status", "الحالة", "Status", FieldType.ENUM, codes(
            Triple("OPEN", "مفتوحة", "Open"), Triple("PARTIAL", "مدفوعة جزئيًا", "Partly paid"), Triple("PAID", "مدفوعة", "Paid"),
            Triple("OVERDUE", "متأخرة", "Overdue"), Triple("VOID", "ملغاة", "Void"))),
        field("source", "المصدر", "Source", FieldType.ENUM, codes(
            Triple("ASSIGNMENT", "مصروفات دراسية", "Tuition plan"), Triple("AD_HOC", "بند إضافي", "Extra item"), Triple("LATE_FEE", "غرامة تأخير", "Late fee"),
            Triple("APPEAL", "تظلم", "Appeal"), Triple("TUTORING", "حصص خاصة", "Tutoring"))),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val p = MapSqlParameterSource().addValue("from", query.from).addValue("to", query.to).addValue("limit", query.maxRows + 1)
        val scope = scopeSql(p) ?: return emptyList()
        val branches = tenancy.branches().associate { it.id to it.name }
        val raw = named.query(
            "select * from finance.invoice x where x.deleted_at is null and x.issued_on between :from and :to and $scope order by x.issued_on, x.number limit :limit", p,
        ) { rs, _ ->
            val (total, discount, paid) = Triple(rs.getLong("total_minor"), rs.getLong("discount_minor"), rs.getLong("paid_minor"))
            rs.getObject("student_id", UUID::class.java) to mapOf(
                "number" to rs.getString("number"), "branch" to branches[rs.getObject("branch_id", UUID::class.java)], "issuedOn" to rs.getDate("issued_on").toLocalDate(),
                "dueOn" to rs.getDate("due_on").toLocalDate(), "total" to total, "discount" to discount, "paid" to paid,
                "balance" to if (rs.getString("status") == "VOID") 0L else total - discount - paid, "status" to rs.getString("status"), "source" to rs.getString("source"),
            )
        }
        val holders = names.holders(raw.map { it.first }.toSet())
        return raw.map { (student, r) -> holders.getValue(student).let { h -> r + mapOf("studentCode" to h.code, "student" to h.name, "class" to h.className) } }
    }
}

@Component
class PaymentsDataset(jdbc: JdbcTemplate, private val names: FinanceNames, private val tenancy: TenancyApi, private val identity: IdentityApi, private val calendar: FinanceCalendar) : Dataset {
    private val named = NamedParameterJdbcTemplate(jdbc)
    override val key = "payments"
    override val label = LocalizedText("التحصيلات", "Payments")
    override val permission = "finance:payment:view"
    override val dateField = "paidOn"
    override val fields = listOf(
        field("receipt", "رقم الإيصال", "Receipt no."), field("paidOn", "تاريخ السداد", "Paid on", FieldType.DATE), field("studentCode", "كود الطالب", "Student code"),
        field("student", "الطالب", "Student"), field("class", "الفصل", "Class"), field("branch", "الفرع", "Branch"),
        field("method", "طريقة السداد", "Method", FieldType.ENUM, codes(
            Triple("CASH", "نقدي", "Cash"), Triple("TRANSFER", "تحويل بنكي", "Bank transfer"), Triple("CARD", "بطاقة", "Card"), Triple("WALLET", "محفظة إلكترونية", "Wallet"),
            Triple("ONLINE", "دفع إلكتروني", "Online"), Triple("CHEQUE", "شيك", "Cheque"), Triple("KIOSK", "فوري", "Kiosk"))),
        field("amount", "المبلغ", "Amount", FieldType.MONEY), field("refunded", "المسترد", "Refunded", FieldType.MONEY), field("net", "الصافي", "Net", FieldType.MONEY),
        field("status", "الحالة", "Status", FieldType.ENUM, codes(
            Triple("POSTED", "مسجلة", "Posted"), Triple("PARTIALLY_REFUNDED", "مستردة جزئيًا", "Partly refunded"), Triple("REVERSED", "ملغاة", "Reversed"))),
        field("cashier", "الكاشير", "Cashier"), field("reference", "المرجع", "Reference"),
    )

    override fun rows(query: DatasetQuery): List<Map<String, Any?>> {
        val p = MapSqlParameterSource().addValue("from", Timestamp.from(calendar.dayStart(query.from))).addValue("to", Timestamp.from(calendar.dayStart(query.to.plusDays(1))))
            .addValue("limit", query.maxRows + 1)
        val scope = scopeSql(p) ?: return emptyList()
        val branches = tenancy.branches().associate { it.id to it.name }
        val raw = named.query(
            """select x.*, r.number receipt_number from finance.payment x left join finance.receipt r on r.payment_id = x.id and r.deleted_at is null
               where x.deleted_at is null and x.posted_at >= :from and x.posted_at < :to and x.status in ('POSTED', 'PARTIALLY_REFUNDED', 'REVERSED') and $scope
               order by x.posted_at, x.id limit :limit""",
            p,
        ) { rs, _ ->
            val (amount, refunded) = rs.getLong("amount_minor") to if (rs.getString("status") == "REVERSED") rs.getLong("amount_minor") else rs.getLong("refunded_minor")
            Triple(
                rs.getObject("student_id", UUID::class.java), rs.getObject("cashier_id", UUID::class.java),
                mapOf(
                    "receipt" to rs.getString("receipt_number"), "paidOn" to calendar.localDate(rs.getTimestamp("posted_at").toInstant()), "branch" to branches[rs.getObject("branch_id", UUID::class.java)],
                    "method" to rs.getString("method"), "amount" to amount, "refunded" to refunded, "net" to amount - refunded, "status" to rs.getString("status"), "reference" to rs.getString("reference"),
                ),
            )
        }
        val holders = names.holders(raw.map { it.first }.toSet())
        val cashiers = raw.mapNotNull { it.second }.toSet().associateWith { identity.displayName(it) }
        return raw.map { (student, cashier, r) ->
            val h = holders.getValue(student)
            r + mapOf("studentCode" to h.code, "student" to h.name, "class" to h.className, "cashier" to cashiers[cashier])
        }
    }
}
