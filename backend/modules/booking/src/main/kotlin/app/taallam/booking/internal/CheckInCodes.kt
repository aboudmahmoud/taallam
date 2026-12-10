package app.taallam.booking.internal

import com.google.zxing.BarcodeFormat
import com.google.zxing.EncodeHintType
import com.google.zxing.qrcode.QRCodeWriter
import com.google.zxing.qrcode.decoder.ErrorCorrectionLevel
import java.awt.image.BufferedImage
import java.io.ByteArrayOutputStream
import javax.imageio.ImageIO

/** Draws a signed booking code as a black-on-white PNG, for clients that have no QR encoder of their own. */
object CheckInCodes {
    private const val SIZE = 480

    fun png(payload: String): ByteArray {
        val m = QRCodeWriter().encode(
            payload, BarcodeFormat.QR_CODE, SIZE, SIZE, mapOf(EncodeHintType.MARGIN to 4, EncodeHintType.ERROR_CORRECTION to ErrorCorrectionLevel.M),
        )
        val img = BufferedImage(m.width, m.height, BufferedImage.TYPE_BYTE_BINARY)
        for (y in 0 until m.height) for (x in 0 until m.width) img.setRGB(x, y, if (m.get(x, y)) 0x000000 else 0xFFFFFF)
        return ByteArrayOutputStream().also { ImageIO.write(img, "png", it) }.toByteArray()
    }
}
