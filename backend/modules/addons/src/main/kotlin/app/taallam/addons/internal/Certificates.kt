package app.taallam.addons.internal

import app.taallam.documents.BuiltInPage
import app.taallam.documents.DocumentKind
import app.taallam.documents.DocumentTemplatesApi
import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.documents.RendererUnavailableException
import app.taallam.documents.TrustedHtml
import app.taallam.files.FileAccessResolver
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.Authz
import app.taallam.tenancy.TenancyApi
import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.qrcode.QRCodeWriter
import org.springframework.beans.factory.annotation.Value
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.io.ByteArrayOutputStream
import java.security.SecureRandom
import java.time.LocalDate
import java.util.Base64
import java.util.UUID

data class CertificateTemplateDto(val id: UUID? = null, val title: LocalizedText, val body: String, val locale: String = "ar", val signatory: String? = null)
data class IssueBody(val templateId: UUID, val recipientIds: List<UUID>, val fields: Map<String, String> = emptyMap())

data class CertificateDto(val id: UUID, val code: String, val holderId: UUID, val holderType: String, val holderName: String, val title: String, val issuedOn: LocalDate, val fileId: UUID?, val revoked: Boolean)

@com.fasterxml.jackson.annotation.JsonInclude(com.fasterxml.jackson.annotation.JsonInclude.Include.NON_NULL)
data class VerificationDto(val valid: Boolean, val holderName: String? = null, val title: String? = null, val issuedOn: LocalDate? = null, val institution: String? = null)

/**
 * M34 certificates: printed from a template with a QR of a public page that confirms them. The code starts with the
 * institution's code (so the page finds the tenant) and ends with 80 random bits, so codes cannot be guessed.
 */
@Service
class CertificateService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val people: PeopleApi, private val documents: DocumentsApi, private val templates: DocumentTemplatesApi, private val files: FilesApi,
    private val jobs: JobService, private val tenancy: TenancyApi, private val tx: TenantTransactions, private val audit: AuditTrail,
    @Value("\${taallam.web.base-url:http://localhost:5173}") private val webUrl: String,
) {
    private val random = SecureRandom()

    private fun templateRows(tail: String, vararg args: Any): List<CertificateTemplateDto> = jdbc.query(
        "select id, title::text as title, body, locale, signatory from addon_certificates.template $tail",
        { rs, _ -> CertificateTemplateDto(rs.uuid("id"), json.text(rs.getString("title")), rs.getString("body"), rs.getString("locale"), rs.getString("signatory")) }, *args,
    )

    @Transactional(readOnly = true)
    fun templates(): List<CertificateTemplateDto> = templateRows("where deleted_at is null order by created_at")

    /** Templates are kept as they were for certificates already issued, so a change makes a new one and retires the old. */
    @Transactional
    fun saveTemplate(id: UUID?, b: CertificateTemplateDto): CertificateTemplateDto {
        if (b.body.isBlank() || b.body.length > 3000) throw DomainException("body-required", "Write the certificate text (at most 3000 characters)")
        if ("{{name}}" !in b.body.replace(" ", "")) throw DomainException("name-placeholder-required", "The text must contain {{name}}")
        if (b.locale !in setOf("ar", "en")) throw DomainException("invalid-language", "Language is ar or en")
        id?.let(::deleteTemplate)
        val tid = Ids.newId()
        jdbc.update(
            "insert into addon_certificates.template (id, tenant_id, title, body, locale, signatory, created_at, created_by) values (?, ?, ?::jsonb, ?, ?, ?, ?, ?)",
            tid, tenant(), json.writeValueAsString(b.title), b.body.trim(), b.locale, b.signatory?.trim(), ts(access.now()), user(),
        )
        audit.record("certificates.template.save", "CertificateTemplate", tid, after = mapOf("replaces" to id))
        return templateRows("where id = ?", tid).single()
    }

    @Transactional
    fun deleteTemplate(id: UUID) {
        if (jdbc.update("update addon_certificates.template set deleted_at = ? where id = ? and deleted_at is null", ts(access.now()), id) == 0) throw NotFoundException("CertificateTemplate", id)
    }

    private data class Recipient(val id: UUID, val type: String, val name: LocalizedText)

    /** Issues one certificate per recipient in the background; the job's result lists their codes and files. */
    fun issue(b: IssueBody): JobView {
        if (!documents.available) throw RendererUnavailableException()
        val ids = b.recipientIds.distinct()
        if (ids.isEmpty() || ids.size > 500) throw DomainException("recipients-required", "Choose 1 to 500 recipients")
        if (b.fields.size > 20 || b.fields.any { it.value.length > 500 }) throw DomainException("invalid-fields", "Too many fields, or a value is too long")
        val (template, recipients) = tx.newTransaction {
            val t = templateRows("where id = ? and deleted_at is null", b.templateId).firstOrNull() ?: throw NotFoundException("CertificateTemplate", b.templateId)
            val students = people.studentSummaries(ids).associateBy { it.id }
            val staff = people.staff(ids - students.keys)
            t to ids.map { id ->
                students[id]?.takeIf { access.sees(id) }?.let { Recipient(id, "STUDENT", it.fullName) }
                    ?: staff[id]?.takeIf { access.inBranch(it.branchId) }?.let { Recipient(id, "STAFF", it.fullName) } ?: throw NotFoundException("Recipient", id)
            }
        }
        return jobs.start("CERTIFICATES") { progress ->
            val info = tx.newTransaction { tenancy.tenantInfo(tenant())!! }
            val ar = template.locale == "ar"
            fun pick(t: LocalizedText) = if (ar) t.ar else t.en ?: t.ar
            val issued = recipients.mapIndexed { i, r ->
                val code = "${info.code}-${randomCode()}"
                val today = access.today()
                val values = b.fields + mapOf("name" to pick(r.name), "date" to today.toString(), "institution" to pick(info.name))
                val pdf = documents.renderPdf(tx.newTransaction { html(template, pick(template.title), pick(info.name), values, code, info.settings.primaryColor) })
                progress.update((i + 1) * 99 / recipients.size)
                tx.newTransaction {
                    val file = files.store("certificate-$code.pdf", "application/pdf", FilePurpose.GENERATED, pdf)
                    val id = Ids.newId()
                    jdbc.update(
                        "insert into addon_certificates.certificate (id, tenant_id, code, template_id, holder_id, holder_type, holder_name, title, issued_on, file_id, issued_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                        id, tenant(), code, template.id, r.id, r.type, pick(r.name), pick(template.title), today, file.id, user(),
                    )
                    audit.record("certificates.certificate.issue", "Certificate", id, after = mapOf("code" to code, "holderId" to r.id))
                    mapOf("id" to id, "code" to code, "holderId" to r.id, "fileId" to file.id)
                }
            }
            JobOutcome(null, mapOf("certificates" to issued))
        }
    }

    private fun randomCode(): String = buildString { repeat(16) { append(ALPHABET[random.nextInt(ALPHABET.length)]) } }

    private fun html(t: CertificateTemplateDto, title: String, institution: String, values: Map<String, String>, code: String, color: String): String {
        val filled = Regex("\\{\\{\\s*([\\w.-]+)\\s*}}").replace(Html.esc(t.body)) { m -> "<b>${Html.esc(values[m.groupValues[1]].orEmpty())}</b>" }.replace("\n", "<br>")
        val ar = t.locale == "ar"
        val qr = qr("$webUrl/verify/$code")
        val tint = color.takeIf { Regex("#[0-9A-Fa-f]{6}").matches(it) } ?: "#0F6E56"
        val body = """<div class="frame"><div class="school">${Html.esc(institution)}</div><h1>${Html.esc(title)}</h1><p class="text">$filled</p>
            <div class="foot"><div class="sign">${t.signatory?.let { "<div class=\"line\"></div>${Html.esc(it)}" } ?: ""}</div>
            <div class="qr"><img src="$qr" alt=""><div dir="ltr">${Html.esc(code)}</div><div>${if (ar) "امسح الرمز للتحقق من الشهادة" else "Scan to verify this certificate"}</div></div></div></div>"""
        val css = """.frame{border:6px double $tint;border-radius:12px;padding:14mm 18mm;height:150mm;display:flex;flex-direction:column;text-align:center;box-sizing:border-box}
            .school{font-size:18pt;color:$tint;font-weight:700}h1{font-size:30pt;margin:8mm 0 6mm;color:$tint}.text{font-size:16pt;line-height:2;flex:1;margin:0}
            .foot{display:flex;justify-content:space-between;align-items:flex-end}.sign{min-width:60mm;font-size:12pt}.line{border-top:1px solid #333;margin-bottom:2mm}
            .qr{font-size:8pt;color:#333}.qr img{width:26mm;height:26mm;image-rendering:pixelated}"""
        val fields = mapOf("title" to title, "holderName" to values["name"], "text" to TrustedHtml(filled), "signatory" to t.signatory, "code" to code, "qr" to qr, "content" to TrustedHtml(body))
        return templates.page(DocumentKind.CERTIFICATE, title, t.locale, BuiltInPage(body, css, pageNumbers = false, landscape = true), listOf(fields))
    }

    private fun qr(text: String): String {
        val m = QRCodeWriter().encode(text, BarcodeFormat.QR_CODE, 0, 0, mapOf(EncodeHintType.MARGIN to 2))
        val scale = 6
        val img = java.awt.image.BufferedImage(m.width * scale, m.height * scale, java.awt.image.BufferedImage.TYPE_BYTE_BINARY)
        for (x in 0 until img.width) for (y in 0 until img.height) img.setRGB(x, y, if (m.get(x / scale, y / scale)) 0x000000 else 0xFFFFFF)
        val out = ByteArrayOutputStream()
        javax.imageio.ImageIO.write(img, "png", out)
        return "data:image/png;base64," + Base64.getEncoder().encodeToString(out.toByteArray())
    }

    private fun rows(tail: String, vararg args: Any): List<CertificateDto> = jdbc.query(
        "select id, code, holder_id, holder_type, holder_name, title, issued_on, file_id, revoked_at from addon_certificates.certificate $tail",
        { rs, _ ->
            CertificateDto(
                rs.uuid("id")!!, rs.getString("code"), rs.uuid("holder_id")!!, rs.getString("holder_type"), rs.getString("holder_name"), rs.getString("title"), rs.day("issued_on")!!, rs.uuid("file_id"),
                rs.getTimestamp("revoked_at") != null,
            )
        },
        *args,
    )

    /** One's own (or one's children's) certificates; issuers see everyone's in their branches. */
    private fun sees(c: CertificateDto): Boolean {
        val family = access.family()
        if (family != null) return c.holderId in family
        if (c.holderId == access.staffId()) return true
        if (!Authz.has("addons:certificates:issue") && !Authz.has("addons:certificates:view")) return false
        return if (c.holderType == "STUDENT") access.sees(c.holderId) else Authz.has("addons:certificates:issue") && people.staff(listOf(c.holderId))[c.holderId]?.let { access.inBranch(it.branchId) } == true
    }

    @Transactional(readOnly = true)
    fun list(holderId: UUID?): List<CertificateDto> = (if (holderId == null) rows("order by issued_on desc, id desc limit 300") else rows("where holder_id = ? order by issued_on desc, id desc", holderId)).filter(::sees)

    @Transactional
    fun revoke(id: UUID, reason: String): CertificateDto {
        if (reason.isBlank()) throw DomainException("reason-required", "Say why the certificate is revoked")
        val c = rows("where id = ? for update", id).firstOrNull()?.takeIf(::sees) ?: throw NotFoundException("Certificate", id)
        if (c.revoked) throw ConflictException("already-revoked", "The certificate was already revoked")
        jdbc.update("update addon_certificates.certificate set revoked_at = ? where id = ?", ts(access.now()), id)
        audit.record("certificates.certificate.revoke", "Certificate", id, after = mapOf("reason" to reason))
        return c.copy(revoked = true)
    }

    @Transactional(readOnly = true)
    fun canRead(fileId: UUID): Boolean? = rows("where file_id = ?", fileId).firstOrNull()?.let(::sees)

    /** Public: an unknown, revoked or malformed code is simply not valid, with nothing else said. */
    fun verify(code: String): VerificationDto {
        val c = code.trim()
        val at = c.lastIndexOf('-')
        if (at <= 0 || c.length > 120) return VerificationDto(false)
        val tenantId = tenancy.findTenantIdByCode(c.substring(0, at).lowercase()) ?: return VerificationDto(false)
        return tx.asSystem(tenantId) {
            val row = rows("where code = ?", c.substring(0, at).lowercase() + "-" + c.substring(at + 1).uppercase()).firstOrNull()
            val name = tenancy.tenantInfo(tenantId)?.name
            if (row == null || row.revoked || name == null) VerificationDto(false) else VerificationDto(true, row.holderName, row.title, row.issuedOn, name.ar)
        }
    }

    private companion object {
        /** Without the letters and digits people mix up (0/O, 1/I/L). */
        const val ALPHABET = "ABCDEFGHJKMNPQRSTUVWXYZ23456789"
    }
}

@Component
class CertificateFileAccess(private val service: CertificateService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = service.canRead(fileId)
}
