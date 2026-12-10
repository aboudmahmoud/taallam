package app.taallam.addons.internal

import app.taallam.finance.ChargeAdjustments
import app.taallam.finance.ChargeRequest
import app.taallam.finance.CounterSaleRequest
import app.taallam.finance.CounterSales
import app.taallam.finance.FinanceApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.context.event.EventListener
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class WalletEntryDto(val at: Instant, val kind: String, val total: Amount, val items: List<String>)

data class WalletDto(
    val studentId: UUID, val studentName: LocalizedText?, val balance: Amount, val dailyLimit: Amount?, val spentToday: Amount, val allergies: List<String>, val blockedProductIds: List<UUID>,
    val recent: List<WalletEntryDto>,
    /** A top-up that waits for payment. */
    val pendingInvoiceId: UUID? = null,
)

data class PurchaseBody(val studentQr: String, val lines: List<SaleLineDto>)
data class PurchaseDto(val saleId: UUID, val studentId: UUID, val total: Amount, val balance: Amount)
data class CardBody(val studentQr: String)
data class TopUpBody(val amount: Amount)
data class TopUpDto(val id: UUID, val invoiceId: UUID?, val status: String)
data class DepositBody(val amount: Amount, val method: String = "CASH", val reference: String? = null)
data class DepositDto(val receiptNumber: String, val wallet: WalletDto)

/** Names of the same allergen in Arabic and English, so "peanuts" in a medical file stops a product marked "فول سوداني". */
object Allergens {
    private val GROUPS = listOf(
        listOf("peanut", "فول سوداني", "سوداني"), listOf("nut", "مكسرات", "جوز", "لوز", "بندق", "كاجو", "فستق", "almond", "hazelnut", "cashew", "walnut", "pistachio"),
        listOf("milk", "dairy", "lactose", "حليب", "لبن", "البان", "لاكتوز", "جبن", "cheese"), listOf("egg", "بيض"), listOf("gluten", "wheat", "جلوتين", "غلوتين", "قمح"),
        listOf("fish", "سمك", "اسماك"), listOf("shellfish", "shrimp", "جمبري", "قشريات", "محار"), listOf("soy", "صويا"), listOf("sesame", "سمسم", "طحينه"),
        listOf("strawberr", "فراوله"), listOf("chocolate", "cocoa", "شوكولاته", "كاكاو"), listOf("banana", "موز"),
    )

    private fun plain(s: String) = s.lowercase().replace(Regex("[\\u064B-\\u0652\\u0640]"), "").replace(Regex("[أإآ]"), "ا").replace('ة', 'ه').replace('ى', 'ي').trim()

    private fun groups(text: String): Set<Int> = plain(text).let { t ->
        GROUPS.indices.filter { i -> GROUPS[i].any { w -> plain(w) in t } }.toSet().let { found ->
            // Peanuts are not tree nuts, and shellfish are not fish, though the English words contain each other.
            buildSet {
                addAll(found)
                if (0 in found && GROUPS[1].none { w -> plain(w) in t.replace("peanut", "") }) remove(1)
                if (6 in found && GROUPS[5].none { w -> plain(w) in t.replace("shellfish", "") }) remove(5)
            }
        }
    }

    /** The allergy of the student that the product's allergens match, or null. */
    fun conflict(allergies: List<String>, allergens: List<String>): String? = allergies.firstOrNull { a ->
        val ga = groups(a)
        allergens.any { p -> plain(a).length > 1 && plain(p).length > 1 && (plain(a) in plain(p) && ga.isEmpty() || plain(p) in plain(a) && groups(p).isEmpty() || ga.intersect(groups(p)).isNotEmpty()) }
    }
}

/**
 * M34 canteen: a prepaid wallet. Families top it up (an invoice they pay like any other) and set limits; the seller scans
 * the student's card and the purchase is refused over the balance or the daily limit, or when it holds an allergen.
 */
@Service
@Transactional
class CanteenService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val people: PeopleApi, private val stock: StockService, private val pos: PosService,
    private val finance: FinanceApi, private val charges: ChargeAdjustments, private val counter: CounterSales, private val notifications: NotificationApi, private val audit: AuditTrail,
) {
    private data class Wallet(val balance: Long, val limit: Long?, val blocked: List<UUID>)

    private fun wallet(studentId: UUID, lock: Boolean): Wallet {
        if (lock) jdbc.update("insert into addon_canteen.wallet (tenant_id, student_id, currency) values (?, ?, ?) on conflict do nothing", tenant(), studentId, access.currency())
        return jdbc.query(
            "select balance_minor, daily_limit_minor, blocked_product_ids::text as blocked from addon_canteen.wallet where student_id = ?" + if (lock) " for update" else "",
            { rs, _ -> Wallet(rs.getLong("balance_minor"), (rs.getObject("daily_limit_minor") as Number?)?.toLong(), json.ids(rs.getString("blocked"))) }, studentId,
        ).firstOrNull() ?: Wallet(0, null, emptyList())
    }

    /** Adds an entry to a wallet the caller has locked. */
    private fun post(studentId: UUID, kind: String, amount: Long, sale: UUID?, topUp: UUID?, items: List<String>) {
        jdbc.update(
            "insert into addon_canteen.entry (id, tenant_id, student_id, kind, amount_minor, sale_id, top_up_id, items, at, by_user) values (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)",
            Ids.newId(), tenant(), studentId, kind, amount, sale, topUp, json.writeValueAsString(items), ts(access.now()), app.taallam.platform.context.TaallamContext.require().userId,
        )
        jdbc.update("update addon_canteen.wallet set balance_minor = balance_minor + ? where student_id = ?", amount, studentId)
    }

    private fun spentToday(studentId: UUID): Long = -jdbc.queryForObject(
        "select coalesce(sum(amount_minor), 0) from addon_canteen.entry where student_id = ? and sale_id is not null and at >= ?", Long::class.java,
        studentId, ts(access.today().atStartOfDay(access.zone()).toInstant()),
    )!!

    @Transactional(readOnly = true)
    fun get(studentId: UUID): WalletDto {
        access.requireStudent(studentId)
        return view(studentId)
    }

    private fun view(studentId: UUID): WalletDto {
        val w = wallet(studentId, false)
        val c = access.currency()
        val recent = jdbc.query("select at, kind, amount_minor, items::text as items from addon_canteen.entry where student_id = ? order by at desc limit 30", { rs, _ ->
            WalletEntryDto(rs.at("at")!!, rs.getString("kind"), Amount(rs.getLong("amount_minor"), c), json.strings(rs.getString("items")))
        }, studentId)
        val pending = jdbc.queryForList("select invoice_id from addon_canteen.top_up where student_id = ? and status = 'PENDING'", UUID::class.java, studentId).firstOrNull()
        return WalletDto(
            studentId, access.names(listOf(studentId))[studentId], Amount(w.balance, c), w.limit?.let { Amount(it, c) }, Amount(spentToday(studentId), c), people.allergies(studentId), w.blocked, recent, pending,
        )
    }

    /** What the seller sees after scanning a card: balance, limits and allergies, without the medical file itself. */
    @Transactional(readOnly = true)
    fun scan(b: CardBody): WalletDto {
        val s = people.verifyStudentCard(b.studentQr)
        access.requireStudent(s.id)
        return view(s.id).copy(recent = emptyList())
    }

    /** Merge-patch: a missing field stays, dailyLimit null removes the limit. */
    fun configure(studentId: UUID, patch: JsonNode): WalletDto {
        access.requireStudent(studentId)
        wallet(studentId, true)
        patch.get("dailyLimit")?.let { n ->
            val limit = if (n.isNull) null else json.treeToValue(n, Amount::class.java)
            if (limit != null && (limit.amountMinor < 0 || limit.currency != access.currency())) throw DomainException("invalid-amount", "The limit is zero or more in ${access.currency()}")
            jdbc.update("update addon_canteen.wallet set daily_limit_minor = ? where student_id = ?", limit?.amountMinor, studentId)
        }
        patch.get("blockedProductIds")?.let { n ->
            val ids = if (n.isNull) emptyList() else json.ids(n.toString()).distinct()
            val known = stock.list().map { it.id }.toSet()
            ids.firstOrNull { it !in known }?.let { throw NotFoundException("Product", it) }
            jdbc.update("update addon_canteen.wallet set blocked_product_ids = ?::jsonb where student_id = ?", json.writeValueAsString(ids), studentId)
        }
        audit.record("canteen.wallet.configure", "CanteenWallet", studentId)
        return view(studentId)
    }

    fun purchase(b: PurchaseBody, idempotencyKey: String?): PurchaseDto {
        val (key, done) = pos.previous(idempotencyKey, "CANTEEN")
        if (done != null) return PurchaseDto(done.id!!, done.studentId!!, done.total!!, Amount(wallet(done.studentId, false).balance, access.currency()))
        val student = people.verifyStudentCard(b.studentQr)
        val branch = access.requireStudent(student.id)
        access.requireBranch(branch)
        val lines = stock.price(b.lines)
        val total = lines.sumOf { it.total }
        if (total <= 0) throw DomainException("invalid-amount", "The total is zero")
        // The wallet is locked first: two tills charging one student take turns, so the balance and the limit hold.
        val w = wallet(student.id, true)
        val allergies = people.allergies(student.id)
        lines.forEach { l ->
            Allergens.conflict(allergies, l.product.allergens)?.let { throw DomainException("allergy-block", "The student is allergic to this product", mapOf("productId" to l.product.id, "allergy" to it)) }
            if (l.product.id in w.blocked) throw DomainException("product-blocked", "The family does not allow this product", mapOf("productId" to l.product.id))
        }
        if (w.balance < total) throw DomainException("insufficient-balance", "The balance is not enough", mapOf("balance" to Amount(w.balance, access.currency())))
        if (w.limit != null) {
            val left = w.limit - spentToday(student.id)
            if (total > left) throw DomainException("daily-limit", "The purchase is over the daily limit", mapOf("remaining" to Amount(maxOf(0, left), access.currency())))
        }
        val sale = pos.begin(key, "CANTEEN", branch, student.id, "WALLET", lines)
        post(student.id, "PURCHASE", -total, sale, null, lines.map { it.product.name.ar + if (it.quantity > 1) " ×${it.quantity}" else "" })
        val after = w.balance - total
        if (after < total) lowBalance(student.id, student.fullName, after)
        audit.record("canteen.purchase", "Sale", sale, after = mapOf("studentId" to student.id, "total" to total))
        return PurchaseDto(sale, student.id, Amount(total, access.currency()), Amount(after, access.currency()))
    }

    /** Once a day at most, when the rest does not cover another purchase like this one. */
    private fun lowBalance(studentId: UUID, name: LocalizedText, balance: Long) {
        val users = people.guardianUsers(listOf(studentId))[studentId].orEmpty()
        if (users.isEmpty()) return
        notifications.notify(
            NotificationRequest(
                users, "canteen.low-balance", NotificationCategory.SYSTEM, mapOf("student.name" to name.ar, "balance" to Amount(balance, access.currency()).display()),
                dedupKey = "canteen-low:$studentId:${access.today()}", deepLink = "taallam://canteen/$studentId",
            ),
        )
    }

    /** Takes back a purchase made today by mistake. */
    fun voidPurchase(saleId: UUID, reason: String): PurchaseDto {
        if (reason.isBlank()) throw DomainException("reason-required", "Say why the purchase is cancelled")
        data class Row(val branch: UUID, val student: UUID, val total: Long, val at: Instant, val voided: Boolean)
        val s = jdbc.query("select branch_id, student_id, total_minor, at, voided_at from addon_inventory.sale where id = ? and channel = 'CANTEEN' for update", { rs, _ ->
            Row(rs.uuid("branch_id")!!, rs.uuid("student_id")!!, rs.getLong("total_minor"), rs.at("at")!!, rs.getTimestamp("voided_at") != null)
        }, saleId).firstOrNull()?.takeIf { access.inBranch(it.branch) } ?: throw NotFoundException("Sale", saleId)
        if (s.voided) throw ConflictException("already-voided", "The purchase was already cancelled")
        if (LocalDate.ofInstant(s.at, access.zone()) != access.today()) throw DomainException("sale-too-old", "Only today's purchases can be cancelled")
        val w = wallet(s.student, true)
        pos.restock(saleId)
        post(s.student, "REVERSAL", s.total, saleId, null, emptyList())
        audit.record("canteen.purchase.void", "Sale", saleId, after = mapOf("reason" to reason))
        return PurchaseDto(saleId, s.student, Amount(s.total, access.currency()), Amount(w.balance + s.total, access.currency()))
    }

    private fun amount(a: Amount): Long {
        if (a.currency != access.currency() || a.amountMinor !in 1..10_000_000) throw DomainException("invalid-amount", "Enter an amount in ${access.currency()}")
        return a.amountMinor
    }

    /** A family's top-up: an invoice they pay online or at the counter. A new one replaces an earlier one nobody paid. */
    fun topUp(studentId: UUID, b: TopUpBody): TopUpDto {
        access.requireStudent(studentId)
        val value = amount(b.amount)
        wallet(studentId, true)
        jdbc.query("select id, invoice_id from addon_canteen.top_up where student_id = ? and status = 'PENDING'", { rs, _ -> rs.uuid("id")!! to rs.uuid("invoice_id")!! }, studentId).forEach { (id, invoice) ->
            if (!charges.cancelCharge(invoice, "Replaced by a new top-up")) throw ConflictException("top-up-part-paid", "An earlier top-up is partly paid. Finish paying it first", mapOf("invoiceId" to invoice))
            jdbc.update("update addon_canteen.top_up set status = 'CANCELLED' where id = ?", id)
        }
        val id = Ids.newId()
        val invoice = finance.charge(ChargeRequest(studentId, "OTHER", LocalizedText("شحن رصيد المقصف", "Canteen top-up"), value, access.currency(), access.today().plusDays(7), "canteen-top-up:$id"))
        jdbc.update(
            "insert into addon_canteen.top_up (id, tenant_id, student_id, amount_minor, invoice_id, status, created_at, created_by) values (?, ?, ?, ?, ?, 'PENDING', ?, ?)",
            id, tenant(), studentId, value, invoice, ts(access.now()), user(),
        )
        audit.record("canteen.top-up.request", "CanteenTopUp", id, after = mapOf("amount" to value))
        return TopUpDto(id, invoice, "PENDING")
    }

    /** Money handed over at the canteen: credited at once, with a receipt. */
    fun deposit(studentId: UUID, b: DepositBody, idempotencyKey: String?): DepositDto {
        val key = idempotencyKey?.trim()?.takeIf { it.isNotEmpty() && it.length <= 150 } ?: throw DomainException("idempotency-key-required", "Send an Idempotency-Key header")
        val branch = access.requireStudent(studentId)
        access.requireBranch(branch)
        val value = amount(b.amount)
        wallet(studentId, true)
        val receipt = counter.record(
            CounterSaleRequest(branch, value, access.currency(), b.method, b.reference, LocalizedText("شحن رصيد المقصف", "Canteen top-up"), studentId, "canteen-deposit:$studentId:$key"),
        )
        val known = jdbc.queryForObject("select count(*) from addon_canteen.top_up where counter_sale_id = ?", Int::class.java, receipt.id)!! > 0
        if (!known) {
            val id = Ids.newId()
            jdbc.update(
                "insert into addon_canteen.top_up (id, tenant_id, student_id, amount_minor, counter_sale_id, status, created_at, created_by) values (?, ?, ?, ?, ?, 'CREDITED', ?, ?)",
                id, tenant(), studentId, value, receipt.id, ts(access.now()), user(),
            )
            post(studentId, "TOP_UP", value, null, id, emptyList())
            audit.record("canteen.deposit", "CanteenTopUp", id, after = mapOf("amount" to value, "receipt" to receipt.number))
        }
        return DepositDto(receipt.number, view(studentId))
    }

    /** Brings the wallet in line with a top-up invoice after a payment or a refund: it holds what is really paid. */
    internal fun invoiceChanged(invoiceId: UUID) {
        val (id, student, total) = jdbc.query("select id, student_id, amount_minor from addon_canteen.top_up where invoice_id = ?", { rs, _ ->
            Triple(rs.uuid("id")!!, rs.uuid("student_id")!!, rs.getLong("amount_minor"))
        }, invoiceId).firstOrNull() ?: return
        wallet(student, true)
        val credited = jdbc.queryForObject("select coalesce(sum(amount_minor), 0) from addon_canteen.entry where top_up_id = ?", Long::class.java, id)!!
        val paid = minOf(total, charges.paidMinor(invoiceId))
        // A first credit waits for the whole amount; after that a refund takes back exactly what was returned.
        val target = if (finance.isPaid(invoiceId)) total else minOf(credited, paid)
        if (target == credited) return
        post(student, if (target > credited) "TOP_UP" else "REVERSAL", target - credited, null, id, emptyList())
        jdbc.update("update addon_canteen.top_up set status = ? where id = ?", if (target > 0) "CREDITED" else "REVERSED", id)
    }

    /** Cancels top-ups nobody paid for three days, so a family is never reminded of one it gave up on. */
    internal fun sweep() {
        jdbc.query("select id, student_id, invoice_id from addon_canteen.top_up where status = 'PENDING' and created_at < ?", { rs, _ -> Triple(rs.uuid("id")!!, rs.uuid("student_id")!!, rs.uuid("invoice_id")!!) }, ts(access.now().minus(Duration.ofDays(3))))
            .forEach { (id, student, invoice) ->
                wallet(student, true)
                if (charges.cancelCharge(invoice, "Top-up not paid")) jdbc.update("update addon_canteen.top_up set status = 'CANCELLED' where id = ? and status = 'PENDING'", id)
            }
    }
}

/** Finance tells us a top-up was paid, or its payment taken back. */
@Component
class CanteenPaymentListener(private val service: CanteenService, private val consumed: ConsumedEvents, private val tx: TenantTransactions, private val json: JsonMapper) {
    @EventListener(condition = "#message.eventType == 'finance.invoice-paid' or #message.eventType == 'finance.payment-reversed'")
    fun on(message: OutboxMessage) {
        val p = json.readTree(message.payload)
        val invoices = if (message.eventType == "finance.invoice-paid") listOf(p.get("invoiceId").asString()) else p.get("invoiceIds")?.values().orEmpty().map { it.asString() }
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("addons.canteen", message.eventId)) return@asSystem
            invoices.forEach { service.invoiceChanged(UUID.fromString(it)) }
        }
    }
}

@Component
class CanteenSweeper(private val service: CanteenService, private val tenancy: TenancyApi, private val tx: TenantTransactions) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.addons.canteen.sweep-ms:3600000}", initialDelayString = "\${taallam.addons.canteen.sweep-initial-ms:300000}")
    fun run() {
        tenancy.activeTenantIds().forEach { t -> runCatching { tx.asSystem(t) { service.sweep() } }.onFailure { log.warn("Canteen sweep failed for tenant {}", t, it) } }
    }
}
