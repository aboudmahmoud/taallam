package app.taallam.people.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.crypto.FieldEncryptor
import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.qrcode.QRCodeWriter
import com.google.zxing.qrcode.decoder.ErrorCorrectionLevel
import org.apache.pdfbox.pdmodel.PDDocument
import org.apache.pdfbox.pdmodel.PDPage
import org.apache.pdfbox.pdmodel.PDPageContentStream
import org.apache.pdfbox.pdmodel.common.PDRectangle
import org.apache.pdfbox.pdmodel.graphics.image.LosslessFactory
import org.springframework.stereotype.Component
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.awt.BasicStroke
import java.awt.Color
import java.awt.Font
import java.awt.RenderingHints
import java.awt.image.BufferedImage
import java.io.ByteArrayOutputStream
import java.security.MessageDigest
import java.time.Instant
import java.util.Base64
import java.util.UUID
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/**
 * QR payload of an ID card (R2.4): `TA1.<base64url(json)>.<base64url(HMAC-SHA256)>`. The card never carries a raw database
 * id alone; the API verifies the signature and tenant before resolving the holder.
 */
@Component
class IdCardSigner(enc: FieldEncryptor, private val json: JsonMapper) {
    private val key = enc.derivedKey("id-card")
    private val b64 = Base64.getUrlEncoder().withoutPadding()

    data class Claims(val t: UUID, val s: UUID, val c: String, val iat: Long)

    fun sign(tenantId: UUID, studentId: UUID, code: String, issuedAt: Instant): String {
        val body = b64.encodeToString(json.writeValueAsBytes(Claims(tenantId, studentId, code, issuedAt.epochSecond)))
        return "TA1.$body.${b64.encodeToString(mac(body))}"
    }

    fun verify(payload: String): Claims {
        val parts = payload.trim().split('.')
        if (parts.size != 3 || parts[0] != "TA1") throw DomainException("invalid-card", "Not a Ta'allam ID card")
        val sig = runCatching { Base64.getUrlDecoder().decode(parts[2]) }.getOrNull()
        if (sig == null || !MessageDigest.isEqual(sig, mac(parts[1]))) throw DomainException("invalid-card", "The card signature is not valid")
        return json.readValue<Claims>(Base64.getUrlDecoder().decode(parts[1]))
    }

    private fun mac(data: String) = Mac.getInstance("HmacSHA256").apply { init(SecretKeySpec(key, "HmacSHA256")) }.doFinal(data.toByteArray())
}

data class CardContent(
    val tenantName: String,
    val branchName: String,
    val studentName: String,
    val studentNameEn: String?,
    val studentCode: String,
    val className: String?,
    val validUntil: String?,
    val qrPayload: String,
    val primaryColor: String,
    val photo: BufferedImage?,
)

/**
 * Renders a CR80 card (85.6 × 54 mm) at 300 dpi with Java2D, which shapes Arabic and applies bidi; the PDF embeds the
 * image at true size for card printers. Servers need a font with Arabic glyphs installed (e.g. Noto Sans Arabic).
 */
@Component
class IdCardRenderer {
    fun png(card: CardContent): ByteArray = ByteArrayOutputStream().also { javax.imageio.ImageIO.write(render(card), "png", it) }.toByteArray()

    fun pdf(card: CardContent): ByteArray {
        val image = render(card)
        PDDocument().use { doc ->
            val size = PDRectangle(mmToPt(85.6f), mmToPt(54f))
            val page = PDPage(size)
            doc.addPage(page)
            val pdImage = LosslessFactory.createFromImage(doc, image)
            PDPageContentStream(doc, page).use { it.drawImage(pdImage, 0f, 0f, size.width, size.height) }
            return ByteArrayOutputStream().also { doc.save(it) }.toByteArray()
        }
    }

    /** The card's code as an image of its own, for an institution's template. */
    fun qr(payload: String): BufferedImage {
        val m = QRCodeWriter().encode(payload, BarcodeFormat.QR_CODE, 400, 400, mapOf(EncodeHintType.MARGIN to 1, EncodeHintType.ERROR_CORRECTION to ErrorCorrectionLevel.M))
        val img = BufferedImage(m.width, m.height, BufferedImage.TYPE_BYTE_BINARY)
        for (x in 0 until m.width) for (y in 0 until m.height) img.setRGB(x, y, if (m.get(x, y)) 0x000000 else 0xFFFFFF)
        return img
    }

    private fun mmToPt(mm: Float) = mm / 25.4f * 72f

    private fun render(card: CardContent): BufferedImage {
        val w = 1011
        val h = 638
        val img = BufferedImage(w, h, BufferedImage.TYPE_INT_RGB)
        val g = img.createGraphics()
        try {
            g.setRenderingHint(RenderingHints.KEY_ANTIALIASING, RenderingHints.VALUE_ANTIALIAS_ON)
            g.setRenderingHint(RenderingHints.KEY_TEXT_ANTIALIASING, RenderingHints.VALUE_TEXT_ANTIALIAS_ON)
            g.color = Color.WHITE
            g.fillRect(0, 0, w, h)
            val brand = runCatching { Color.decode(card.primaryColor) }.getOrDefault(Color(0x0F6E56))
            g.color = brand
            g.fillRect(0, 0, w, 120)
            g.color = Color.WHITE
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 44)
            drawRight(g, card.tenantName, w - 40, 62)
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 30)
            drawRight(g, card.branchName, w - 40, 104)

            // Photo (or placeholder frame) on the right, RTL layout.
            val photoX = w - 40 - 220
            g.color = Color(0xEEEEEE)
            g.fillRect(photoX, 150, 220, 270)
            card.photo?.let { g.drawImage(it, photoX, 150, 220, 270, null) }
            g.color = brand
            g.stroke = BasicStroke(3f)
            g.drawRect(photoX, 150, 220, 270)

            g.color = Color(0x1A1A1A)
            g.font = Font(Font.SANS_SERIF, Font.BOLD, 42)
            drawRight(g, card.studentName, photoX - 30, 210)
            g.font = Font(Font.SANS_SERIF, Font.PLAIN, 30)
            var y = 260
            card.studentNameEn?.let { drawRight(g, it, photoX - 30, y); y += 50 }
            card.className?.let { drawRight(g, it, photoX - 30, y); y += 50 }
            g.font = Font(Font.MONOSPACED, Font.BOLD, 40)
            drawRight(g, card.studentCode, photoX - 30, y + 10)
            card.validUntil?.let {
                g.font = Font(Font.SANS_SERIF, Font.PLAIN, 24)
                g.color = Color(0x555555)
                drawRight(g, it, w - 40, h - 40)
            }

            val qr = QRCodeWriter().encode(
                card.qrPayload, BarcodeFormat.QR_CODE, 260, 260,
                mapOf(EncodeHintType.MARGIN to 1, EncodeHintType.ERROR_CORRECTION to ErrorCorrectionLevel.M),
            )
            val qx = 40
            val qy = h - 40 - qr.height
            g.color = Color.WHITE
            g.fillRect(qx, qy, qr.width, qr.height)
            g.color = Color.BLACK
            for (x in 0 until qr.width) for (yy in 0 until qr.height) if (qr.get(x, yy)) g.fillRect(qx + x, qy + yy, 1, 1)
        } finally {
            g.dispose()
        }
        return img
    }

    private fun drawRight(g: java.awt.Graphics2D, text: String, right: Int, baseline: Int) {
        val width = g.fontMetrics.stringWidth(text)
        g.drawString(text, (right - width).coerceAtLeast(10), baseline)
    }
}
