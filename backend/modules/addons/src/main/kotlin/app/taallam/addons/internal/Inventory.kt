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
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.imports.ImportChecks
import app.taallam.platform.imports.ImportColumn
import app.taallam.platform.imports.ImportCommitted
import app.taallam.platform.imports.ImportError
import app.taallam.platform.imports.ImportHandler
import app.taallam.platform.imports.ImportRow
import app.taallam.platform.imports.ImportRowOutcome
import app.taallam.platform.imports.ImportSession
import app.taallam.platform.security.Authz
import org.springframework.dao.DuplicateKeyException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class ProductDto(
    val id: UUID? = null, val sku: String, val barcode: String? = null, val name: LocalizedText, val category: String? = null, val price: Amount,
    val stock: Int? = null, val reorderLevel: Int? = null, val allergens: List<String> = emptyList(),
)

data class MovementBody(val productId: UUID, val kind: String, val quantity: Int, val note: String? = null)
data class SaleLineDto(val productId: UUID, val quantity: Int, val unitPrice: Amount? = null, val name: LocalizedText? = null)

data class PosSaleDto(
    val id: UUID? = null, val branchId: UUID? = null, val studentId: UUID? = null, val lines: List<SaleLineDto>, val method: String, val reference: String? = null,
    val chargeToLedger: Boolean = false, val total: Amount? = null, val receiptNumber: String? = null, val invoiceId: UUID? = null, val at: Instant? = null, val voided: Boolean = false,
)

data class ReasonBody(val reason: String)

/** A sale about to be recorded: products with their current price. */
internal data class Priced(val product: ProductDto, val quantity: Int) {
    val total: Long get() = Math.multiplyExact(product.price.amountMinor, quantity.toLong())
}

/** Products and stock. Every change of stock is a movement; stock never goes below zero, whoever sells at the same time. */
@Service
@Transactional
class StockService(private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val audit: AuditTrail) {
    private fun read(where: String, vararg args: Any): List<ProductDto> = jdbc.query(
        "select id, sku, barcode, name::text as name, category, price_minor, currency, stock, reorder_level, allergens::text as allergens from addon_inventory.product where deleted_at is null $where order by sku",
        { rs, _ ->
            ProductDto(
                rs.uuid("id"), rs.getString("sku"), rs.getString("barcode"), json.text(rs.getString("name")), rs.getString("category"), Amount(rs.getLong("price_minor"), rs.getString("currency").trim()),
                rs.getInt("stock"), rs.getInt("reorder_level"), json.strings(rs.getString("allergens")),
            )
        },
        *args,
    )

    @Transactional(readOnly = true)
    fun list(): List<ProductDto> = read("")

    fun get(id: UUID): ProductDto = read("and id = ?", id).firstOrNull() ?: throw NotFoundException("Product", id)

    fun bySku(sku: String): ProductDto? = read("and sku = ?", sku.trim()).firstOrNull()

    fun save(id: UUID?, b: ProductDto): ProductDto {
        val sku = b.sku.trim()
        if (sku.isEmpty() || sku.length > 60) throw DomainException("sku-required", "Enter the product code")
        if (b.price.amountMinor < 0 || b.price.currency != access.currency()) throw DomainException("invalid-amount", "The price is zero or more in ${access.currency()}")
        val category = b.category ?: "OTHER"
        if (category !in CATEGORIES) throw DomainException("invalid-category", "Unknown category $category")
        if ((b.reorderLevel ?: 0) < 0) throw DomainException("invalid-reorder-level", "The reorder level is zero or more")
        val allergens = b.allergens.map { it.trim() }.filter { it.isNotEmpty() }.distinct()
        val barcode = b.barcode?.trim()?.takeIf { it.isNotEmpty() }
        val pid = id ?: Ids.newId()
        val now = ts(access.now())
        try {
            if (id == null) {
                jdbc.update(
                    """insert into addon_inventory.product (id, tenant_id, sku, barcode, name, category, price_minor, currency, reorder_level, allergens, created_at, created_by, updated_at)
                       values (?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)""",
                    pid, tenant(), sku, barcode, json.writeValueAsString(b.name), category, b.price.amountMinor, b.price.currency, b.reorderLevel ?: 0, json.writeValueAsString(allergens), now, user(), now,
                )
            } else {
                get(id)
                jdbc.update(
                    "update addon_inventory.product set sku = ?, barcode = ?, name = ?::jsonb, category = ?, price_minor = ?, reorder_level = ?, allergens = ?::jsonb, updated_at = ? where id = ?",
                    sku, barcode, json.writeValueAsString(b.name), category, b.price.amountMinor, b.reorderLevel ?: 0, json.writeValueAsString(allergens), now, id,
                )
            }
        } catch (e: DuplicateKeyException) {
            throw ConflictException("product-exists", "Another product has this code or barcode")
        }
        audit.record(if (id == null) "inventory.product.create" else "inventory.product.update", "Product", pid, after = mapOf("sku" to sku, "price" to b.price.amountMinor))
        return get(pid)
    }

    fun delete(id: UUID) {
        get(id)
        jdbc.update("update addon_inventory.product set deleted_at = ? where id = ?", ts(access.now()), id)
        audit.record("inventory.product.delete", "Product", id)
    }

    /** RECEIPT and RETURN add; ADJUSTMENT corrects a count in either direction and needs a note. */
    fun move(b: MovementBody): ProductDto {
        when (b.kind) {
            "RECEIPT", "RETURN" -> if (b.quantity <= 0) throw DomainException("invalid-quantity", "The quantity must be positive")
            "ADJUSTMENT" -> {
                if (b.quantity == 0) throw DomainException("invalid-quantity", "The quantity cannot be zero")
                if (b.note.isNullOrBlank()) throw DomainException("note-required", "Say why the count changed")
            }
            else -> throw DomainException("invalid-kind", "Unknown movement ${b.kind}")
        }
        get(b.productId)
        change(b.productId, b.kind, b.quantity, b.note, null)
        audit.record("inventory.stock.${b.kind.lowercase()}", "Product", b.productId, after = mapOf("quantity" to b.quantity, "note" to b.note))
        return get(b.productId)
    }

    fun change(productId: UUID, kind: String, quantity: Int, note: String?, saleId: UUID?) {
        val changed = jdbc.update("update addon_inventory.product set stock = stock + ?, updated_at = ? where id = ? and stock + ? >= 0", quantity, ts(access.now()), productId, quantity)
        if (changed == 0) throw DomainException("out-of-stock", "Not enough in stock", mapOf("productId" to productId))
        jdbc.update(
            "insert into addon_inventory.stock_movement (id, tenant_id, product_id, kind, quantity, note, sale_id, at, by_user) values (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            Ids.newId(), tenant(), productId, kind, quantity, note?.trim()?.take(300), saleId, ts(access.now()), user(),
        )
    }

    /** Products of a sale at today's price; when the till showed another price, the sale stops so nobody pays a price they did not see. */
    internal fun price(lines: List<SaleLineDto>): List<Priced> {
        if (lines.isEmpty() || lines.size > 100) throw DomainException("lines-required", "A sale has 1 to 100 lines")
        if (lines.any { it.quantity !in 1..1000 }) throw DomainException("invalid-quantity", "Quantities are 1 to 1000")
        return lines.groupBy { it.productId }.map { (id, l) ->
            val p = get(id)
            if (l.any { it.unitPrice != null && it.unitPrice != p.price }) throw DomainException("price-changed", "The price has changed", mapOf("productId" to id, "price" to p.price))
            Priced(p, l.sumOf { it.quantity })
        }
    }

    private companion object {
        val CATEGORIES = setOf("BOOK", "UNIFORM", "STATIONERY", "FOOD", "OTHER")
    }
}

/** Point of sale (M34): a paid sale goes through the cashier's shift with a receipt; a sale on account becomes an invoice for the student. */
@Service
@Transactional
class PosService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val stock: StockService, private val counter: CounterSales,
    private val finance: FinanceApi, private val charges: ChargeAdjustments, private val audit: AuditTrail,
) {
    /** Records the sale row and takes the goods from stock; payment is the caller's part. Products are locked in one order, so two tills never deadlock. */
    internal fun begin(key: String, channel: String, branchId: UUID, studentId: UUID?, method: String, lines: List<Priced>): UUID {
        val id = Ids.newId()
        try {
            jdbc.update(
                "insert into addon_inventory.sale (id, tenant_id, branch_id, student_id, channel, method, total_minor, currency, idempotency_key, at, by_user) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                id, tenant(), branchId, studentId, channel, method, lines.sumOf { it.total }, access.currency(), key, ts(access.now()), user(),
            )
        } catch (e: DuplicateKeyException) {
            throw ConflictException("sale-in-progress", "This sale is already being recorded")
        }
        lines.sortedBy { it.product.id }.forEach {
            stock.change(it.product.id!!, "SALE", -it.quantity, null, id)
            jdbc.update("insert into addon_inventory.sale_line (id, tenant_id, sale_id, product_id, quantity, unit_minor) values (?, ?, ?, ?, ?, ?)", Ids.newId(), tenant(), id, it.product.id, it.quantity, it.product.price.amountMinor)
        }
        return id
    }

    /** The sale recorded under [key] by this user, if the request is a retry. */
    internal fun previous(key: String?, channel: String): Pair<String, PosSaleDto?> {
        val k = key?.trim()?.takeIf { it.isNotEmpty() && it.length <= 200 } ?: throw DomainException("idempotency-key-required", "Send an Idempotency-Key header")
        val row = jdbc.query("select id, by_user, channel from addon_inventory.sale where idempotency_key = ?", { rs, _ -> Triple(rs.uuid("id")!!, rs.uuid("by_user")!!, rs.getString("channel")) }, k).firstOrNull() ?: return k to null
        if (row.second != user() || row.third != channel) throw ConflictException("idempotency-key-reused", "This Idempotency-Key was used for another sale")
        return k to get(row.first)
    }

    fun sell(b: PosSaleDto, idempotencyKey: String?): PosSaleDto {
        val (key, done) = previous(idempotencyKey, "SHOP")
        if (done != null) return done
        val branch = if (b.studentId != null) access.requireStudent(b.studentId).also { access.requireBranch(it) } else access.branch(b.branchId)
        if (b.chargeToLedger && b.studentId == null) throw DomainException("student-required", "A sale on account needs the student")
        val lines = stock.price(b.lines)
        val total = lines.sumOf { it.total }
        if (total == 0L) throw DomainException("invalid-amount", "The total is zero")
        if (b.total != null && b.total != Amount(total, access.currency())) throw DomainException("price-changed", "The total has changed", mapOf("total" to Amount(total, access.currency())))
        val id = begin(key, "SHOP", branch, b.studentId, if (b.chargeToLedger) "ACCOUNT" else b.method, lines)
        val text = describe(lines)
        if (b.chargeToLedger) {
            val kind = lines.map { it.product.category }.distinct().singleOrNull()?.let { mapOf("BOOK" to "BOOKS", "UNIFORM" to "UNIFORM")[it] } ?: "OTHER"
            val invoice = finance.charge(ChargeRequest(b.studentId!!, kind, text, total, access.currency(), access.today().plusDays(14), "pos-sale:$id"))
            jdbc.update("update addon_inventory.sale set invoice_id = ? where id = ?", invoice, id)
        } else {
            val receipt = counter.record(CounterSaleRequest(branch, total, access.currency(), b.method, b.reference, text, b.studentId, "pos-sale:$id"))
            jdbc.update("update addon_inventory.sale set counter_sale_id = ?, receipt_number = ? where id = ?", receipt.id, receipt.number, id)
        }
        audit.record("inventory.sale.create", "Sale", id, after = mapOf("total" to total, "method" to b.method, "onAccount" to b.chargeToLedger))
        return get(id)
    }

    internal fun describe(lines: List<Priced>): LocalizedText {
        fun join(separator: String, name: (LocalizedText) -> String) = lines.joinToString(separator) { name(it.product.name) + if (it.quantity > 1) " ×${it.quantity}" else "" }.take(300)
        return LocalizedText(join("، ") { it.ar }, join(", ") { it.en ?: it.ar })
    }

    /** Cancels a shop sale: the goods return to stock and the money is given back (shift still open) or the unpaid invoice is cancelled. */
    fun void(id: UUID, reason: String): PosSaleDto {
        if (reason.isBlank()) throw DomainException("reason-required", "Say why the sale is cancelled")
        data class Row(val branch: UUID, val channel: String, val voided: Boolean, val counter: UUID?, val invoice: UUID?)
        val s = jdbc.query("select branch_id, channel, voided_at, counter_sale_id, invoice_id from addon_inventory.sale where id = ? for update", { rs, _ ->
            Row(rs.uuid("branch_id")!!, rs.getString("channel"), rs.getTimestamp("voided_at") != null, rs.uuid("counter_sale_id"), rs.uuid("invoice_id"))
        }, id).firstOrNull()?.takeIf { it.channel == "SHOP" && access.inBranch(it.branch) } ?: throw NotFoundException("Sale", id)
        if (s.voided) throw ConflictException("already-voided", "The sale was already cancelled")
        s.counter?.let { counter.void(it, reason) }
        if (s.invoice != null && !charges.cancelCharge(s.invoice, reason)) throw DomainException("sale-paid", "The invoice was paid. Refund the payment instead")
        restock(id)
        audit.record("inventory.sale.void", "Sale", id, after = mapOf("reason" to reason))
        return get(id)
    }

    internal fun restock(saleId: UUID) {
        jdbc.query("select product_id, quantity from addon_inventory.sale_line where sale_id = ? order by product_id", { rs, _ -> rs.uuid("product_id")!! to rs.getInt("quantity") }, saleId)
            .forEach { (product, quantity) -> stock.change(product, "VOID", quantity, null, saleId) }
        jdbc.update("update addon_inventory.sale set voided_at = ? where id = ?", ts(access.now()), saleId)
    }

    @Transactional(readOnly = true)
    fun list(day: LocalDate?): List<PosSaleDto> {
        val d = day ?: access.today()
        return read("where channel = 'SHOP' and at >= ? and at < ? order by at desc limit 500", ts(d.atStartOfDay(access.zone()).toInstant()), ts(d.plusDays(1).atStartOfDay(access.zone()).toInstant()))
            .filter { access.inBranch(it.branchId!!) }
    }

    internal fun get(id: UUID): PosSaleDto = read("where id = ?", id).single()

    private fun read(tail: String, vararg args: Any): List<PosSaleDto> {
        val sales = jdbc.query("select id, branch_id, student_id, method, total_minor, currency, receipt_number, invoice_id, at, voided_at from addon_inventory.sale $tail", { rs, _ ->
            PosSaleDto(
                rs.uuid("id"), rs.uuid("branch_id"), rs.uuid("student_id"), emptyList(), rs.getString("method"), null, rs.getString("method") == "ACCOUNT",
                Amount(rs.getLong("total_minor"), rs.getString("currency").trim()), rs.getString("receipt_number"), rs.uuid("invoice_id"), rs.at("at"), rs.getTimestamp("voided_at") != null,
            )
        }, *args)
        if (sales.isEmpty()) return sales
        val currency = access.currency()
        val lines = jdbc.query(
            "select l.sale_id, l.product_id, l.quantity, l.unit_minor, p.name::text as name from addon_inventory.sale_line l join addon_inventory.product p on p.id = l.product_id where l.sale_id in (${marks(sales.size)})",
            { rs, _ -> rs.uuid("sale_id")!! to SaleLineDto(rs.uuid("product_id")!!, rs.getInt("quantity"), Amount(rs.getLong("unit_minor"), currency), json.text(rs.getString("name"))) },
            *sales.map { it.id }.toTypedArray(),
        ).groupBy({ it.first }, { it.second })
        return sales.map { it.copy(lines = lines[it.id].orEmpty()) }
    }
}

/** Import entity PRODUCTS: new products with their opening stock, or an update of a product with the same SKU (stock unchanged). */
@Component
class ProductImport(private val stock: StockService, private val access: AddonAccess, private val flags: app.taallam.platform.security.FeatureFlags) : ImportHandler {
    override val entity = "PRODUCTS"
    override val columns = listOf(
        ImportColumn("sku", LocalizedText("كود الصنف", "SKU"), true, "UNI-M-12"), ImportColumn("name_ar", LocalizedText("الاسم بالعربية", "Arabic name"), true, "زي مدرسي مقاس 12"),
        ImportColumn("name_en", LocalizedText("الاسم بالإنجليزية", "English name"), false, "Uniform size 12"), ImportColumn("category", LocalizedText("النوع", "Category"), false, "UNIFORM"),
        ImportColumn("price", LocalizedText("السعر", "Price"), true, "350.00"), ImportColumn("barcode", LocalizedText("الباركود", "Barcode"), false, "6221000000000"),
        ImportColumn("stock", LocalizedText("الرصيد الافتتاحي", "Opening stock"), false, "40"), ImportColumn("reorder_level", LocalizedText("حد إعادة الطلب", "Reorder level"), false, "10"),
        ImportColumn("allergens", LocalizedText("مسببات الحساسية", "Allergens"), false, "حليب، مكسرات"),
    )

    override fun open(options: Map<String, Any?>): ImportSession {
        if (!flags.isEnabled("inventory")) throw app.taallam.platform.security.FeatureDisabledProblem("inventory")
        Authz.require("addons:inventory:manage")
        val seen = HashSet<String>()
        val digits = app.taallam.kernel.CurrencyCode(access.currency()).minorDigits
        fun minor(text: String): Long? = runCatching { BigDecimal(text.trim()).movePointRight(digits).longValueExact() }.getOrNull()?.takeIf { it >= 0 }
        return object : ImportSession {
            override fun validate(row: ImportRow): List<ImportError> {
                val errors = ImportChecks.required(row, listOf("sku", "name_ar", "price")).toMutableList()
                row["sku"]?.let { if (!seen.add(it)) errors += ImportError("sku", "duplicate", "Code $it is in the file twice") }
                row["price"]?.let { if (minor(it) == null) errors += ImportError("price", "invalid", "The price is not a valid amount") }
                row["category"]?.let { if (it !in setOf("BOOK", "UNIFORM", "STATIONERY", "FOOD", "OTHER")) errors += ImportError("category", "invalid", "Unknown category $it") }
                listOf("stock", "reorder_level").forEach { c -> row[c]?.let { if ((it.toIntOrNull() ?: -1) < 0) errors += ImportError(c, "invalid", "Enter a whole number, zero or more") } }
                return errors
            }

            override fun commit(row: ImportRow): ImportCommitted {
                val old = stock.bySku(row["sku"]!!)
                val saved = stock.save(
                    old?.id,
                    ProductDto(
                        sku = row["sku"]!!, barcode = row["barcode"], name = LocalizedText(row["name_ar"]!!, row["name_en"]), category = row["category"],
                        price = Amount(minor(row["price"]!!)!!, access.currency()), reorderLevel = row["reorder_level"]?.toInt(), allergens = row["allergens"]?.split('،', ',').orEmpty(),
                    ),
                )
                val opening = row["stock"]?.toInt() ?: 0
                if (old == null && opening > 0) stock.change(saved.id!!, "RECEIPT", opening, "Opening stock", null)
                return ImportCommitted(if (old == null) ImportRowOutcome.CREATED else ImportRowOutcome.UPDATED, saved.id)
            }
        }
    }
}
