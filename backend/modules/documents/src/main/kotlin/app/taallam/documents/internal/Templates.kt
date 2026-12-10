package app.taallam.documents.internal

import app.taallam.documents.BuiltInPage
import app.taallam.documents.DocumentKind
import app.taallam.documents.DocumentTemplatesApi
import app.taallam.documents.DocumentsApi
import app.taallam.files.FilesApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.RequiresPermission
import app.taallam.tenancy.TenancyApi
import org.springframework.dao.OptimisticLockingFailureException
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.sql.Timestamp
import java.time.Clock
import java.time.LocalDate
import java.time.ZoneId
import java.util.Base64
import java.util.UUID

/** Contract schema DocumentTemplate. */
data class DocumentTemplateDto(
    val id: UUID? = null,
    val kind: DocumentKind,
    val name: String? = null,
    val locale: String,
    val html: String,
    val css: String? = null,
    val isDefault: Boolean? = null,
    val templateVersion: Long? = null,
)

data class StarterDto(val html: String, val css: String)

/** Contract schema DocumentTemplateKind: [reason] says why a kind cannot be laid out. */
data class TemplateKindDto(val kind: DocumentKind, val label: LocalizedText, val supported: Boolean, val reason: LocalizedText?, val fields: List<TemplateField>, val starters: Map<String, StarterDto>)

/**
 * An institution's own layouts. At most one template per kind and language is the default, and printing uses it; without
 * one the built-in page is printed. A template is checked when it is saved, so printing does not meet a broken one.
 */
@Service
class TemplateService(
    private val jdbc: JdbcTemplate,
    private val documents: DocumentsApi,
    private val tenancy: TenancyApi,
    private val files: FilesApi,
    private val audit: AuditTrail,
    private val clock: Clock,
) : DocumentTemplatesApi {

    fun kinds(): List<TemplateKindDto> = DocumentKind.entries.map { k ->
        val info = TemplateKinds.all[k]
        if (info == null) TemplateKindDto(k, LABELS.getValue(k), false, TemplateKinds.unsupported.getValue(k), emptyList(), emptyMap())
        else TemplateKindDto(k, info.label, true, null, info.fields, listOf("ar", "en").associateWith { StarterDto(info.starterHtml(it == "ar"), info.starterCss) })
    }

    @Transactional(readOnly = true)
    fun list(kind: DocumentKind?): List<DocumentTemplateDto> = rows("deleted_at is null and (?::text is null or kind = ?::text) order by kind, locale, created_at", kind?.name, kind?.name)

    @Transactional(readOnly = true)
    fun get(id: UUID): DocumentTemplateDto = rows("id = ? and deleted_at is null", id).firstOrNull() ?: throw NotFoundException("DocumentTemplate", id)

    @Transactional
    fun create(b: DocumentTemplateDto): DocumentTemplateDto {
        val (_, css) = checked(b)
        val id = Ids.newId()
        val now = Timestamp.from(clock.instant())
        if (b.isDefault == true) clearDefault(b.kind, b.locale)
        val ctx = TaallamContext.require()
        jdbc.update(
            """insert into documents.template (id, tenant_id, kind, name, locale, html, css, is_default, version, created_at, created_by, updated_at, updated_by)
               values (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)""",
            id, ctx.requireTenant(), b.kind.name, name(b), b.locale, b.html, css, b.isDefault == true, now, ctx.userId, now, ctx.userId,
        )
        audit.record("common.template.create", "DocumentTemplate", id, after = mapOf("kind" to b.kind.name, "locale" to b.locale, "isDefault" to (b.isDefault == true)))
        return get(id)
    }

    @Transactional
    fun update(id: UUID, b: DocumentTemplateDto, ifMatch: String?): DocumentTemplateDto {
        val old = get(id)
        if (b.kind != old.kind || b.locale != old.locale) throw DomainException("invalid-template", "A template keeps its kind and language; create another one", mapOf("field" to "kind"))
        val (_, css) = checked(b)
        val expected = Versioning.parse(ifMatch) ?: old.templateVersion!!
        if (b.isDefault == true && old.isDefault != true) clearDefault(b.kind, b.locale)
        val changed = jdbc.update(
            "update documents.template set name = ?, html = ?, css = ?, is_default = ?, version = version + 1, updated_at = ?, updated_by = ? where id = ? and version = ? and deleted_at is null",
            name(b), b.html, css, b.isDefault ?: old.isDefault, Timestamp.from(clock.instant()), TaallamContext.require().userId, id, expected,
        )
        if (changed == 0) throw OptimisticLockingFailureException("Version $expected is stale")
        audit.record("common.template.update", "DocumentTemplate", id, after = mapOf("kind" to b.kind.name, "isDefault" to (b.isDefault ?: old.isDefault), "templateVersion" to expected + 1))
        return get(id)
    }

    /** The built-in page is printed again when the default is deleted. */
    @Transactional
    fun delete(id: UUID) {
        get(id)
        jdbc.update("update documents.template set deleted_at = ?, is_default = false, version = version + 1 where id = ?", Timestamp.from(clock.instant()), id)
        audit.record("common.template.delete", "DocumentTemplate", id)
    }

    /** A PDF of [t] with example values; text, number and yes/no fields can be replaced with [data]. */
    fun preview(t: DocumentTemplateDto, data: Map<String, Any?>): ByteArray {
        val (nodes, css) = checked(t)
        val info = TemplateKinds.all.getValue(t.kind)
        val sample = info.sample(t.locale == "ar")
        val given = data.filter { (k, v) -> sample[k].let { it !is Map<*, *> && it !is List<*> && it !is app.taallam.documents.TrustedHtml } && info.fields.any { it.key == k } && (v == null || v is String || v is Number || v is Boolean) }
            .mapValues { (_, v) -> if (v is String) v.take(500) else v }
        return documents.renderPdf(page(info, css, t.name ?: info.label.ar, t.locale, "", listOf(sample + given), nodes))
    }

    @Transactional(readOnly = true)
    override fun hasTemplate(kind: DocumentKind, lang: String): Boolean = default(kind, lang) != null

    @Transactional(readOnly = true)
    override fun page(kind: DocumentKind, title: String, lang: String, builtIn: BuiltInPage, copies: List<Map<String, Any?>>): String {
        val t = default(kind, lang) ?: return documents.page(title, lang, builtIn.body, builtIn.css, builtIn.pageNumbers, builtIn.landscape)
        return page(TemplateKinds.all.getValue(kind), t.css.orEmpty(), title, lang, builtIn.css, copies, TemplateEngine.parse(t.html))
    }

    private fun page(info: KindInfo, css: String, title: String, lang: String, contentCss: String, copies: List<Map<String, Any?>>, nodes: List<Node>): String {
        val tenant = tenancy.tenantInfo(TaallamContext.require().requireTenant())
        val common = mapOf(
            "school" to tenant?.name?.let { if (lang == "en") it.en ?: it.ar else it.ar }, "primaryColor" to tenant?.settings?.primaryColor, "logo" to tenant?.settings?.logoFileId?.let(::logo),
            "date" to LocalDate.now(clock.withZone(runCatching { ZoneId.of(tenant?.settings?.timeZone) }.getOrDefault(ZoneId.of("Africa/Cairo")))),
        )
        val body = copies.joinToString("") { "<div class=\"copy\">${TemplateEngine.render(nodes, common + it)}</div>" }
        // Each copy starts a page; the breaks of the content inside it would add empty ones.
        val breaks = ".copy:not(:last-child) { break-after: page; } .copy .paper { break-after: auto; }"
        return documents.page(title, lang, body, listOf(contentCss, info.paperCss, css, breaks).joinToString("\n"), info.pageNumbers, info.landscape)
    }

    private fun logo(id: UUID): String? = runCatching {
        val f = files.info(id)
        files.open(id).use { "data:${f.mime};base64,${Base64.getEncoder().encodeToString(it.readBytes())}" }
    }.getOrNull()

    private fun default(kind: DocumentKind, lang: String): DocumentTemplateDto? = rows("is_default and deleted_at is null and kind = ? and locale = ?", kind.name, lang).firstOrNull()

    private fun clearDefault(kind: DocumentKind, locale: String) {
        jdbc.update("update documents.template set is_default = false, version = version + 1 where kind = ? and locale = ? and is_default and deleted_at is null", kind.name, locale)
    }

    private fun name(b: DocumentTemplateDto) = b.name?.trim()?.takeIf { it.isNotEmpty() } ?: TemplateKinds.all.getValue(b.kind).label.ar

    /** The parsed template and its CSS without comments. */
    private fun checked(b: DocumentTemplateDto): Pair<List<Node>, String> {
        val info = TemplateKinds.all[b.kind] ?: throw DomainException("template-unsupported", TemplateKinds.unsupported.getValue(b.kind).en!!, mapOf("field" to "kind"))
        if (b.locale !in setOf("ar", "en")) throw DomainException("invalid-language", "Language is ar or en", mapOf("field" to "locale"))
        if ((b.name?.length ?: 0) > 120) throw DomainException("invalid-template", "The name has at most 120 characters", mapOf("field" to "name"))
        if (b.html.isBlank() || b.html.length > 1_000_000) throw DomainException("invalid-template", "The template is empty or too large (1 MB)", mapOf("field" to "html"))
        val css = b.css.orEmpty()
        if (css.length > 500_000) throw DomainException("invalid-css", "The CSS is too large (500 KB)", mapOf("field" to "css"))
        val nodes = TemplateEngine.parse(b.html)
        TemplateEngine.check(nodes, info.fields)
        return nodes to CssRules.checked(css)
    }

    private fun rows(where: String, vararg args: Any?): List<DocumentTemplateDto> = jdbc.query(
        "select id, kind, name, locale, html, css, is_default, version from documents.template where $where",
        { rs, _ ->
            DocumentTemplateDto(
                rs.getObject("id", UUID::class.java), DocumentKind.valueOf(rs.getString("kind")), rs.getString("name"), rs.getString("locale"), rs.getString("html"), rs.getString("css"),
                rs.getBoolean("is_default"), rs.getLong("version"),
            )
        },
        *args,
    )

    companion object {
        private val LABELS = mapOf(
            DocumentKind.BUBBLE_SHEET to LocalizedText("ورقة التظليل", "Bubble sheet"), DocumentKind.INVOICE to LocalizedText("الفاتورة", "Invoice"),
            DocumentKind.STATEMENT to LocalizedText("كشف الحساب", "Statement"), DocumentKind.PAYSLIP to LocalizedText("قسيمة الراتب", "Payslip"),
        )
    }
}

@RestController
@RequestMapping("/api/v1/document-templates")
class DocumentTemplatesController(private val templates: TemplateService) {

    @GetMapping
    @RequiresPermission("common:template:view")
    fun list(@RequestParam(required = false) kind: DocumentKind?) = templates.list(kind)

    @PostMapping
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("common:template:update")
    fun create(@RequestBody b: DocumentTemplateDto) = templates.create(b)

    @GetMapping("/kinds")
    @RequiresPermission("common:template:view")
    fun kinds() = templates.kinds()

    /** Prints a template that is not saved yet, for the editor. */
    @PostMapping("/preview")
    @RequiresPermission("common:template:view")
    fun previewDraft(@RequestBody b: DocumentTemplateDto): ResponseEntity<ByteArray> = pdf(templates.preview(b, emptyMap()))

    @GetMapping("/{id}")
    @RequiresPermission("common:template:view")
    fun get(@PathVariable id: UUID) = templates.get(id)

    @PutMapping("/{id}")
    @RequiresPermission("common:template:update")
    fun update(@PathVariable id: UUID, @RequestBody b: DocumentTemplateDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?) = templates.update(id, b, ifMatch)

    @DeleteMapping("/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("common:template:update")
    fun delete(@PathVariable id: UUID) = templates.delete(id)

    @PostMapping("/{id}/preview")
    @RequiresPermission("common:template:view")
    fun preview(@PathVariable id: UUID, @RequestBody(required = false) data: Map<String, Any?>?): ResponseEntity<ByteArray> = pdf(templates.preview(templates.get(id), data.orEmpty()))

    private fun pdf(bytes: ByteArray) = ResponseEntity.ok().contentType(MediaType.APPLICATION_PDF).header(HttpHeaders.CACHE_CONTROL, "no-store").body(bytes)
}
