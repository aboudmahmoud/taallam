package app.taallam.people.internal

import app.taallam.academic.AcademicApi
import app.taallam.documents.BuiltInPage
import app.taallam.documents.DocumentKind
import app.taallam.documents.DocumentTemplatesApi
import app.taallam.documents.DocumentsApi
import app.taallam.files.FilesApi
import app.taallam.kernel.NotFoundException
import app.taallam.people.StudentSummary
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.Clock
import java.time.Instant
import java.util.UUID

data class IdCardData(
    val studentId: UUID,
    val studentCode: String,
    val fullName: app.taallam.kernel.LocalizedText,
    val className: app.taallam.kernel.LocalizedText?,
    val branchName: app.taallam.kernel.LocalizedText,
    val tenantName: app.taallam.kernel.LocalizedText,
    val photoUrl: String?,
    val qrPayload: String,
    val issuedAt: Instant,
    val validUntil: java.time.LocalDate?,
)

@Service
@Transactional(readOnly = true)
class IdCardService(
    private val studentService: StudentService,
    private val students: StudentRepository,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val files: FilesApi,
    private val signer: IdCardSigner,
    private val renderer: IdCardRenderer,
    private val documents: DocumentsApi,
    private val templates: DocumentTemplatesApi,
    private val scopes: StudentScopes,
    private val audit: AuditTrail,
    private val clock: Clock,
) {
    fun data(studentId: UUID): IdCardData {
        val s = studentService.visible(studentId)
        val tenantId = TaallamContext.require().requireTenant()
        val tenant = tenancy.tenantInfo(tenantId) ?: throw NotFoundException("Tenant", tenantId)
        val branch = tenancy.branches().first { it.id == s.branchId }
        val cls = studentService.currentClasses(listOf(s.id))[s.id]?.let { academic.classInfo(it) }
        val year = cls?.let { academic.year(it.academicYearId) }
        val now = Instant.now(clock)
        return IdCardData(
            s.id, s.studentCode, s.fullName, cls?.name, branch.name, tenant.name, s.photoFileId?.let(files::signedUrl),
            signer.sign(tenantId, s.id, s.studentCode, now), now, year?.endsOn,
        )
    }

    @Transactional // printing is audited
    fun pdf(studentId: UUID, locale: String): ByteArray {
        val lang = if (locale.startsWith("en")) "en" else "ar"
        val c = content(studentId, locale, "people.id-card.print")
        if (!documents.available || !templates.hasTemplate(DocumentKind.ID_CARD, lang)) return renderer.pdf(c)
        val fields = mapOf(
            "branch" to c.branchName, "studentName" to if (lang == "en") c.studentNameEn ?: c.studentName else c.studentName, "studentNameEn" to c.studentNameEn, "studentCode" to c.studentCode, "className" to c.className,
            "validUntil" to data(studentId).validUntil, "photo" to c.photo?.let(::dataUri), "qr" to dataUri(renderer.qr(c.qrPayload)),
        )
        return documents.renderPdf(templates.page(DocumentKind.ID_CARD, c.studentCode, lang, BuiltInPage(""), listOf(fields)))
    }

    private fun dataUri(img: java.awt.image.BufferedImage): String =
        "data:image/png;base64," + java.util.Base64.getEncoder().encodeToString(java.io.ByteArrayOutputStream().also { javax.imageio.ImageIO.write(img, "png", it) }.toByteArray())

    /** The card as an image, for the digital card shown in the mobile apps. */
    @Transactional // viewing the card is audited
    fun png(studentId: UUID, locale: String): ByteArray = renderer.png(content(studentId, locale, "people.id-card.view"))

    private fun content(studentId: UUID, locale: String, action: String): CardContent {
        val d = data(studentId)
        val s = students.findById(studentId).orElseThrow()
        val tenant = tenancy.tenantInfo(TaallamContext.require().requireTenant())!!
        val photo = s.photoFileId?.let { id -> runCatching { files.open(id).use { javax.imageio.ImageIO.read(it) } }.getOrNull() }
        audit.record(action, "Student", studentId)
        return CardContent(
            d.tenantName.resolve(locale), d.branchName.resolve(locale), d.fullName.ar, d.fullName.en, d.studentCode, d.className?.resolve(locale),
            d.validUntil?.let { if (locale.startsWith("en")) "Valid until $it" else "صالحة حتى $it" }, d.qrPayload, tenant.settings.primaryColor, photo,
        )
    }

    /** Resolves a scanned card. Only branch-level scope applies: the holder presents the card, so gate staff may identify them. */
    fun verify(payload: String): StudentSummary {
        val claims = signer.verify(payload)
        val tenantId = TaallamContext.require().requireTenant()
        if (claims.t != tenantId) throw app.taallam.kernel.DomainException("invalid-card", "The card belongs to another institution")
        val s = students.findById(claims.s).orElse(null)?.takeIf { !it.isDeleted && it.studentCode == claims.c } ?: throw NotFoundException("Student", claims.s)
        scopes.branchesOnly()?.let { if (s.branchId !in it) throw NotFoundException("Student", claims.s) }
        return studentService.summaries(listOf(s.id)).single()
    }
}
