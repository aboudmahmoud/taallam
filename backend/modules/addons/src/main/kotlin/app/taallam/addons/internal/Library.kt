package app.taallam.addons.internal

import app.taallam.finance.ChargeRequest
import app.taallam.finance.FinanceApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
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
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import java.util.UUID

data class CopyDto(val barcode: String, val status: String? = null)
data class LibraryItemDto(val id: UUID? = null, val title: String, val authors: List<String> = emptyList(), val isbn: String? = null, val language: String? = null, val copies: List<CopyDto> = emptyList())
data class LibraryPage(val items: List<LibraryItemDto>, val nextCursor: String?)
data class LoanBody(val itemCopyBarcode: String, val borrowerId: UUID, val dueOn: LocalDate)

data class LoanDto(
    val id: UUID, val itemTitle: String, val barcode: String, val borrowerId: UUID, val borrowerName: LocalizedText?, val borrowerType: String, val loanedOn: LocalDate, val dueOn: LocalDate,
    val returnedOn: LocalDate?, val overdueDays: Long, val fine: Amount?, val invoiceId: UUID?,
)

data class LibrarySettingsDto(val finePerDay: Amount, val maxLoans: Int)
data class CopyStatusBody(val status: String)

/** M34 library: catalogue, loans by copy barcode, and a fine invoiced to a student who returns late. */
@Service
@Transactional
class LibraryService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val people: PeopleApi, private val finance: FinanceApi, private val audit: AuditTrail,
) {
    @Transactional(readOnly = true)
    fun items(q: String?, cursor: String?, limit: Int?): LibraryPage {
        val size = (limit ?: 50).coerceIn(1, 200)
        val args = ArrayList<Any>()
        val where = StringBuilder("deleted_at is null")
        q?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }?.let { where.append(" and search_text like ?"); args += "%" + it.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_") + "%" }
        cursor?.let { c -> where.append(" and id > ?"); args += runCatching { UUID.fromString(c) }.getOrElse { throw DomainException("invalid-cursor", "Malformed cursor") } }
        args += size + 1
        val found = read("where $where order by id limit ?", *args.toTypedArray())
        return LibraryPage(found.take(size), if (found.size > size) found[size - 1].id.toString() else null)
    }

    private fun read(tail: String, vararg args: Any): List<LibraryItemDto> {
        val list = jdbc.query("select id, title, authors::text as authors, isbn, language from addon_library.item $tail", { rs, _ ->
            LibraryItemDto(rs.uuid("id"), rs.getString("title"), json.strings(rs.getString("authors")), rs.getString("isbn"), rs.getString("language"))
        }, *args)
        if (list.isEmpty()) return list
        val copies = jdbc.query("select item_id, barcode, status from addon_library.copy where item_id in (${marks(list.size)}) order by barcode", { rs, _ ->
            rs.uuid("item_id")!! to CopyDto(rs.getString("barcode"), rs.getString("status"))
        }, *list.map { it.id }.toTypedArray()).groupBy({ it.first }, { it.second })
        return list.map { it.copy(copies = copies[it.id].orEmpty()) }
    }

    fun save(id: UUID?, b: LibraryItemDto): LibraryItemDto {
        if (b.title.isBlank() || b.title.length > 300) throw DomainException("title-required", "Enter the title")
        if (b.language != null && b.language !in setOf("ar", "en")) throw DomainException("invalid-language", "Language is ar or en")
        val codes = b.copies.map { it.barcode.trim() }
        if (codes.any { it.isEmpty() || it.length > 60 } || codes.toSet().size != codes.size) throw DomainException("invalid-barcode", "Each copy needs its own barcode")
        val item = id ?: Ids.newId()
        val authors = b.authors.map { it.trim() }.filter { it.isNotEmpty() }
        val isbn = b.isbn?.trim()?.takeIf { it.isNotEmpty() }
        val search = (listOf(b.title) + authors + listOfNotNull(isbn) + codes).joinToString(" ").lowercase().take(4000)
        if (id == null) {
            jdbc.update(
                "insert into addon_library.item (id, tenant_id, title, authors, isbn, language, search_text, created_at, created_by) values (?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?)",
                item, tenant(), b.title.trim(), json.writeValueAsString(authors), isbn, b.language, search, ts(access.now()), user(),
            )
        } else {
            val found = jdbc.update(
                "update addon_library.item set title = ?, authors = ?::jsonb, isbn = ?, language = ?, search_text = ? where id = ? and deleted_at is null",
                b.title.trim(), json.writeValueAsString(authors), isbn, b.language, search, id,
            )
            if (found == 0) throw NotFoundException("LibraryItem", id)
        }
        val have = jdbc.queryForList("select barcode from addon_library.copy where item_id = ?", String::class.java, item).filterNotNull().toSet()
        // Copies are only added here; a copy leaves the shelves by being marked lost or damaged, so its loans keep their history.
        (codes - have).forEach { code ->
            if (barcodeUsed(code)) throw ConflictException("barcode-used", "Barcode $code is already used", mapOf("barcode" to code))
            jdbc.update("insert into addon_library.copy (id, tenant_id, item_id, barcode) values (?, ?, ?, ?)", Ids.newId(), tenant(), item, code)
        }
        audit.record(if (id == null) "library.item.create" else "library.item.update", "LibraryItem", item, after = mapOf("title" to b.title.trim(), "copies" to codes.size))
        return read("where id = ?", item).single()
    }

    fun setCopyStatus(barcode: String, status: String): LibraryItemDto {
        if (status !in setOf("AVAILABLE", "LOST", "DAMAGED")) throw DomainException("invalid-status", "A copy is available, lost or damaged")
        val (copy, item) = jdbc.query("select id, item_id from addon_library.copy where barcode = ? for update", { rs, _ -> rs.uuid("id")!! to rs.uuid("item_id")!! }, barcode.trim()).firstOrNull()
            ?: throw NotFoundException("LibraryCopy", barcode)
        if (jdbc.queryForObject("select count(*) from addon_library.loan where copy_id = ? and returned_on is null", Int::class.java, copy)!! > 0) throw ConflictException("copy-on-loan", "Return the copy first")
        jdbc.update("update addon_library.copy set status = ? where id = ?", status, copy)
        audit.record("library.copy.status", "LibraryCopy", copy, after = mapOf("status" to status))
        return read("where id = ?", item).single()
    }

    fun lend(b: LoanBody): LoanDto {
        val today = access.today()
        if (b.dueOn.isBefore(today)) throw DomainException("due-in-past", "The due date is in the past")
        val copy = jdbc.query("select id, status from addon_library.copy where barcode = ? for update", { rs, _ -> rs.uuid("id")!! to rs.getString("status") }, b.itemCopyBarcode.trim()).firstOrNull()
            ?: throw NotFoundException("LibraryCopy", b.itemCopyBarcode)
        if (copy.second != "AVAILABLE") throw ConflictException("copy-not-available", "The copy is ${copy.second}", mapOf("status" to copy.second))
        val type = when {
            people.studentBranches(listOf(b.borrowerId)).isNotEmpty() -> { access.requireStudent(b.borrowerId); "STUDENT" }
            people.staff(listOf(b.borrowerId))[b.borrowerId]?.let { access.inBranch(it.branchId) } == true -> "STAFF"
            else -> throw NotFoundException("Borrower", b.borrowerId)
        }
        val open = jdbc.queryForObject("select count(*) from addon_library.loan where borrower_id = ? and returned_on is null", Int::class.java, b.borrowerId)!!
        val max = settings().maxLoans
        if (open >= max) throw DomainException("too-many-loans", "The borrower already has $max books", mapOf("max" to max))
        val id = Ids.newId()
        jdbc.update("update addon_library.copy set status = 'ON_LOAN' where id = ?", copy.first)
        jdbc.update(
            "insert into addon_library.loan (id, tenant_id, copy_id, borrower_id, borrower_type, loaned_on, due_on, created_by) values (?, ?, ?, ?, ?, ?, ?, ?)",
            id, tenant(), copy.first, b.borrowerId, type, today, b.dueOn, user(),
        )
        audit.record("library.loan.create", "LibraryLoan", id, after = mapOf("barcode" to b.itemCopyBarcode, "borrowerId" to b.borrowerId, "dueOn" to b.dueOn))
        return read("where l.id = ?", listOf(id)).single()
    }

    /** Takes the copy back. A student's fine is days late × the daily fine, sent as an invoice due in a week; staff are not fined. */
    fun giveBack(loanId: UUID): LoanDto {
        data class Open(val copy: UUID, val borrower: UUID, val type: String, val due: LocalDate, val returned: LocalDate?)
        val l = jdbc.query("select copy_id, borrower_id, borrower_type, due_on, returned_on from addon_library.loan where id = ? for update", { rs, _ ->
            Open(rs.uuid("copy_id")!!, rs.uuid("borrower_id")!!, rs.getString("borrower_type"), rs.day("due_on")!!, rs.day("returned_on"))
        }, loanId).firstOrNull() ?: throw NotFoundException("LibraryLoan", loanId)
        if (l.returned != null) return read("where l.id = ?", listOf(loanId)).single()
        val today = access.today()
        val fine = if (l.type == "STUDENT") maxOf(0, ChronoUnit.DAYS.between(l.due, today)) * settings().finePerDay.amountMinor else 0
        var invoice: UUID? = null
        if (fine > 0) {
            val title = jdbc.queryForObject("select i.title from addon_library.copy c join addon_library.item i on i.id = c.item_id where c.id = ?", String::class.java, l.copy)
            invoice = finance.charge(ChargeRequest(l.borrower, "OTHER", LocalizedText("غرامة تأخير كتاب: $title", "Late return: $title"), fine, access.currency(), today.plusDays(7), "library-fine:$loanId"))
        }
        jdbc.update("update addon_library.copy set status = 'AVAILABLE' where id = ?", l.copy)
        jdbc.update("update addon_library.loan set returned_on = ?, fine_minor = ?, invoice_id = ? where id = ?", today, fine, invoice, loanId)
        audit.record("library.loan.return", "LibraryLoan", loanId, after = mapOf("fine" to fine))
        return read("where l.id = ?", listOf(loanId)).single()
    }

    /** Families and teachers see their own loans; who else borrowed what is for the librarian, who may filter by borrower or see what is out or late. */
    @Transactional(readOnly = true)
    fun loans(borrowerId: UUID?, overdue: Boolean, open: Boolean): List<LoanDto> {
        val mine = access.family() ?: if (Authz.has("addons:library:manage")) null else setOfNotNull(access.staffId())
        val ids = if (mine == null) listOfNotNull(borrowerId) else mine.filter { borrowerId == null || it == borrowerId }.ifEmpty { return emptyList() }
        val where = StringBuilder("where true")
        val args = ArrayList<Any>()
        if (ids.isNotEmpty()) { where.append(" and l.borrower_id in (${marks(ids.size)})"); args.addAll(ids) }
        if (open || overdue) where.append(" and l.returned_on is null")
        if (overdue) { where.append(" and l.due_on < ?"); args += access.today() }
        return read("$where order by l.returned_on is not null, l.due_on limit 500", args)
    }

    private fun read(tail: String, args: List<Any>): List<LoanDto> {
        val today = access.today()
        val currency = access.currency()
        val list = jdbc.query(
            """select l.id, i.title, c.barcode, l.borrower_id, l.borrower_type, l.loaned_on, l.due_on, l.returned_on, l.fine_minor, l.invoice_id
               from addon_library.loan l join addon_library.copy c on c.id = l.copy_id join addon_library.item i on i.id = c.item_id $tail""",
            { rs, _ ->
                val due = rs.day("due_on")!!
                val returned = rs.day("returned_on")
                val fine = rs.getLong("fine_minor")
                LoanDto(
                    rs.uuid("id")!!, rs.getString("title"), rs.getString("barcode"), rs.uuid("borrower_id")!!, null, rs.getString("borrower_type"), rs.day("loaned_on")!!, due, returned,
                    maxOf(0, ChronoUnit.DAYS.between(due, returned ?: today)), if (fine > 0) Amount(fine, currency) else null, rs.uuid("invoice_id"),
                )
            },
            *args.toTypedArray(),
        )
        val names = access.names(list.filter { it.borrowerType == "STUDENT" }.map { it.borrowerId }) + people.staff(list.filter { it.borrowerType == "STAFF" }.map { it.borrowerId }).mapValues { it.value.fullName }
        return list.map { it.copy(borrowerName = names[it.borrowerId]) }
    }

    @Transactional(readOnly = true)
    fun settings(): LibrarySettingsDto = jdbc.query("select fine_per_day_minor, max_loans from addon_library.setting", { rs, _ -> LibrarySettingsDto(Amount(rs.getLong(1), access.currency()), rs.getInt(2)) }).firstOrNull()
        ?: LibrarySettingsDto(Amount(0, access.currency()), 3)

    fun saveSettings(b: LibrarySettingsDto): LibrarySettingsDto {
        if (b.finePerDay.amountMinor < 0 || b.finePerDay.currency != access.currency()) throw DomainException("invalid-amount", "The daily fine is zero or more in ${access.currency()}")
        if (b.maxLoans !in 1..50) throw DomainException("invalid-limit", "A borrower may have 1 to 50 books")
        jdbc.update(
            "insert into addon_library.setting (tenant_id, fine_per_day_minor, max_loans) values (?, ?, ?) on conflict (tenant_id) do update set fine_per_day_minor = excluded.fine_per_day_minor, max_loans = excluded.max_loans",
            tenant(), b.finePerDay.amountMinor, b.maxLoans,
        )
        audit.record("library.settings.update", "LibrarySettings", null, after = mapOf("finePerDay" to b.finePerDay.amountMinor, "maxLoans" to b.maxLoans))
        return settings()
    }

    fun barcodeUsed(code: String): Boolean = jdbc.queryForObject("select count(*) from addon_library.copy where barcode = ?", Int::class.java, code)!! > 0

    fun findByIsbnOrTitle(isbn: String?, title: String): LibraryItemDto? =
        (if (isbn != null) read("where deleted_at is null and isbn = ?", isbn) else read("where deleted_at is null and isbn is null and title = ?", title)).firstOrNull()
}

/** Import entity LIBRARY_ITEMS: one row per copy; rows with the same ISBN (or title) are copies of one item. */
@Component
class LibraryItemImport(private val library: LibraryService, private val flags: app.taallam.platform.security.FeatureFlags) : ImportHandler {
    override val entity = "LIBRARY_ITEMS"
    override val columns = listOf(
        ImportColumn("title", LocalizedText("العنوان", "Title"), true, "رياضيات ممتعة"), ImportColumn("authors", LocalizedText("المؤلفون", "Authors"), false, "أحمد علي، منى سمير"),
        ImportColumn("isbn", LocalizedText("الترقيم الدولي", "ISBN"), false, "9789770000000"), ImportColumn("language", LocalizedText("اللغة", "Language"), false, "ar"),
        ImportColumn("barcode", LocalizedText("باركود النسخة", "Copy barcode"), true, "LIB-0001"),
    )

    override fun open(options: Map<String, Any?>): ImportSession {
        if (!flags.isEnabled("library")) throw app.taallam.platform.security.FeatureDisabledProblem("library")
        Authz.require("addons:library:manage")
        val seen = HashSet<String>()
        return object : ImportSession {
            override fun validate(row: ImportRow): List<ImportError> {
                val errors = ImportChecks.required(row, listOf("title", "barcode")).toMutableList()
                row["language"]?.let { if (it !in setOf("ar", "en")) errors += ImportError("language", "invalid", "Language is ar or en") }
                row["barcode"]?.let { if (!seen.add(it) || library.barcodeUsed(it)) errors += ImportError("barcode", "duplicate", "Barcode $it is already used") }
                return errors
            }

            override fun commit(row: ImportRow): ImportCommitted {
                val title = row["title"]!!
                val old = library.findByIsbnOrTitle(row["isbn"], title)
                val copies = old?.copies.orEmpty() + CopyDto(row["barcode"]!!)
                val item = old?.copy(copies = copies)
                    ?: LibraryItemDto(title = title, authors = row["authors"]?.split('،', ',').orEmpty(), isbn = row["isbn"], language = row["language"], copies = copies)
                return ImportCommitted(if (old == null) ImportRowOutcome.CREATED else ImportRowOutcome.UPDATED, library.save(old?.id, item).id)
            }
        }
    }
}
