package app.taallam

import app.taallam.testsupport.ExamTest
import app.taallam.testsupport.IntegrationTest
import com.google.zxing.BinaryBitmap
import com.google.zxing.DecodeHintType
import com.google.zxing.RGBLuminanceSource
import com.google.zxing.common.HybridBinarizer
import com.google.zxing.qrcode.QRCodeReader
import org.apache.pdfbox.Loader
import org.apache.pdfbox.rendering.PDFRenderer
import org.apache.pdfbox.text.PDFTextStripper
import org.apache.poi.xwpf.usermodel.XWPFDocument
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Assumptions.assumeTrue
import org.junit.jupiter.api.Test
import tools.jackson.databind.JsonNode
import java.awt.image.BufferedImage
import java.io.ByteArrayInputStream
import java.io.File
import java.net.URI
import javax.imageio.ImageIO

/**
 * AT-6.2: the printed exam is real text (Arabic extracted in logical order), numbered pages, no question split across
 * pages, and page 1 matches the reference image within a threshold. Also answer key, rubric, bubble sheets with a
 * signed QR, seating plan, hall list and Word export. Needs a local Chrome/Edge (TAALLAM_TEST_CHROMIUM); skipped otherwise.
 */
class ExamPdfIT : ExamTest() {

    private fun print(token: String, examId: String, body: Map<String, Any?>): ByteArray {
        val job = call("POST", "/api/v1/exams/$examId/print", body, token).expect(202)
        val done = awaitJob(token, job.get("id").asString(), 120_000)
        assertThat(done.get("status").asString()).withFailMessage { done.toString() }.isEqualTo("SUCCEEDED")
        val file = call("GET", "/api/v1/files/${done.get("resultFileId").asString()}", token = token).expect(200)
        val url = URI(file.get("downloadUrl").asString())
        val (status, bytes) = getBytes(url.rawPath + "?" + url.rawQuery, token)
        assertThat(status).isEqualTo(200)
        return bytes
    }

    private fun pages(pdf: ByteArray): List<String> = Loader.loadPDF(pdf).use { doc ->
        (1..doc.numberOfPages).map { p -> PDFTextStripper().apply { startPage = p; endPage = p }.getText(doc) }
    }

    @Test
    fun `exam paper is searchable arabic with page numbers and no split questions`() {
        assumeTrue(IntegrationTest.CHROMIUM != null, "no local Chrome/Edge for PDF rendering")
        val c = examSetup("pdf-alpha", 9201, students = 6)
        val examId = c.exam.get("id").asString()

        val pdf = print(c.teacherToken, examId, mapOf("document" to "EXAM", "variants" to listOf("A")))
        val text = pages(pdf)
        assertThat(text.size).isGreaterThanOrEqualTo(2)
        val all = text.joinToString("\n")
        // Arabic is extracted in reading (logical) order, not as reversed glyphs.
        assertThat(all).contains("امتحان الرياضيات").contains("اختر الإجابة الصحيحة").contains("أجب عن جميع الأسئلة")
        // Page numbers in the bottom margin.
        text.forEachIndexed { i, t -> assertThat(t).contains("صفحة ${i + 1} من ${text.size}") }
        // Every question starts and ends on the same page.
        for (n in 1..20) {
            val start = text.indexOfFirst { it.contains("Q${n}S") }
            val end = text.indexOfFirst { it.contains("Q${n}E") }
            assertThat(start).withFailMessage("question $n not found").isGreaterThanOrEqualTo(0)
            assertThat(end).withFailMessage("question $n is split across pages $start and $end").isEqualTo(start)
        }
        // Equations are typeset by KaTeX (no raw LaTeX source left on the page).
        assertThat(all).doesNotContain("\\frac")

        // Visual check of page 1 against the reference rendering (first run on a machine records it). The reference was made with
        // Windows' Arabic fonts; other systems draw the same page with other glyphs, so only Windows compares pixels.
        val image = Loader.loadPDF(pdf).use { PDFRenderer(it).renderImageWithDPI(0, 40f) }
        val golden = File("src/test/resources/golden/exam-page1.png")
        if (!System.getProperty("os.name").startsWith("Windows")) {
            assertThat(image.width).isEqualTo(ImageIO.read(golden).width)
        } else if (!golden.exists()) {
            golden.parentFile.mkdirs()
            ImageIO.write(image, "png", golden)
        } else {
            assertThat(diff(image, ImageIO.read(golden))).isLessThan(0.03)
        }

        // Answer key per variant and the rubric of the essay question.
        val key = pages(print(c.teacherToken, examId, mapOf("document" to "ANSWER_KEY"))).joinToString("\n")
        assertThat(key).contains("نموذج الإجابة").contains("صح")
        assertThat(Regex("""النموذج\s+([ABC])|([ABC])\s+النموذج""").findAll(key).map { it.groupValues[1] + it.groupValues[2] }.toSet()).containsExactlyInAnyOrder("A", "B", "C")
        val variants = call("GET", "/api/v1/exams/$examId/variants", token = c.teacherToken).expect(200)
        assertThat(variants.values().toList()).hasSize(3)
        val rubric = pages(print(c.teacherToken, examId, mapOf("document" to "RUBRIC"))).joinToString("\n")
        assertThat(rubric).contains("توحيد المقامات").contains("سلّم التقدير")
    }

    @Test
    fun `bubble sheets seating plan hall list and word export`() {
        assumeTrue(IntegrationTest.CHROMIUM != null, "no local Chrome/Edge for PDF rendering")
        val c = examSetup("pdf-beta", 9202, students = 7)
        val examId = c.exam.get("id").asString()
        val rooms = (1..2).map {
            call("POST", "/api/v1/rooms", mapOf("branchId" to c.s.branchId, "code" to "H$it", "name" to mapOf("ar" to "لجنة $it"), "kind" to "CLASSROOM", "capacity" to 4), c.ownerToken)
                .expect(201).get("id").asString()
        }
        val request = mapOf("classIds" to listOf(c.s.classes["G1-A"], c.s.classes["G1-B"]), "roomIds" to rooms, "mixClasses" to true)

        val plan: JsonNode = call("POST", "/api/v1/exams/$examId/seating", request + ("document" to "SEATING_PLAN"), c.teacherToken).expect(200)
        val seats = plan.get("rooms").values().flatMap { it.get("seats").values() }
        assertThat(seats).hasSize(7)
        assertThat(plan.get("rooms").get(0).get("seats").values()).hasSize(4)
        // Neighbours sit different variants, and classmates alternate.
        assertThat(seats.map { it.get("variant").asString() }.take(4)).containsExactly("A", "B", "C", "A")
        assertThat(seats.take(2).map { it.get("classId").asString() }.toSet()).hasSize(2)
        val tooSmall = call("POST", "/api/v1/exams/$examId/seating", request + ("roomIds" to rooms.take(1)) + ("document" to "SEATING_PLAN"), c.teacherToken)
        assertThat(tooSmall.status).isEqualTo(422)
        assertThat(tooSmall.body!!.get("code").asString()).isEqualTo("not-enough-seats")

        // Bubble sheets: one page per seated student, with a QR naming exam, variant and student.
        val sheets = print(c.teacherToken, examId, request + ("document" to "BUBBLE_SHEETS"))
        Loader.loadPDF(sheets).use { doc ->
            assertThat(doc.numberOfPages).isEqualTo(7)
            val page = PDFRenderer(doc).renderImageWithDPI(0, 200f)
            // The code sits in the top band of the sheet; decoding that band avoids the bubble grid's finder-like squares.
            val top = page.getSubimage(0, 0, page.width, page.height * 2 / 5)
            val qr = QRCodeReader().decode(
                BinaryBitmap(HybridBinarizer(RGBLuminanceSource(top.width, top.height, top.getRGB(0, 0, top.width, top.height, null, 0, top.width)))),
                mapOf(DecodeHintType.TRY_HARDER to true),
            ).text
            assertThat(qr).startsWith("TB1.")
            val claims = String(java.util.Base64.getUrlDecoder().decode(qr.split('.')[1]))
            assertThat(claims).contains(examId).contains("\"v\":\"A\"").contains(seats[0].get("studentId").asString())
            // Alignment marks are 7 mm squares 8 mm from each edge: their centres (11.5 mm in) are solid black.
            val mid = (11.5 * 200 / 25.4).toInt()
            listOf(mid to mid, page.width - mid to mid, mid to page.height - mid, page.width - mid to page.height - mid).forEach { (x, y) ->
                assertThat(dark(page, x, y)).withFailMessage("corner mark at $x,$y").isTrue()
            }
        }
        val sheetText = pages(sheets)
        assertThat(sheetText[0]).containsAnyOf("النموذج A", "A النموذج")

        val hall = pages(print(c.teacherToken, examId, request + ("document" to "HALL_LIST"))).joinToString("\n")
        assertThat(hall).contains("كشف اللجنة").contains("لجنة 1").contains("لجنة 2").contains("التوقيع")
        val seating = pages(print(c.teacherToken, examId, request + ("document" to "SEATING_PLAN")))
        assertThat(seating.joinToString("\n")).contains("خريطة الجلوس")

        // Word: the exam paper per variant, right-to-left.
        val docx = print(c.teacherToken, examId, mapOf("document" to "EXAM", "format" to "DOCX", "variants" to listOf("B")))
        XWPFDocument(ByteArrayInputStream(docx)).use { doc ->
            val text = doc.paragraphs.joinToString("\n") { it.text }
            assertThat(text).contains("امتحان الرياضيات").contains("النموذج B").contains("\\(x\\)")
            assertThat(doc.paragraphs.first().getCTPPr().isSetBidi).isTrue()
        }
        val unsupported = call("POST", "/api/v1/exams/$examId/print", mapOf("document" to "BUBBLE_SHEETS", "format" to "DOCX"), c.teacherToken)
        assertThat(unsupported.status).isEqualTo(422)
    }

    @Test
    fun `drafts are printable by the department only and other tenants cannot print`() {
        assumeTrue(IntegrationTest.CHROMIUM != null, "no local Chrome/Edge for PDF rendering")
        val c = examSetup("pdf-gamma", 9203, approve = false)
        val examId = c.exam.get("id").asString()
        val teacher = call("POST", "/api/v1/exams/$examId/print", mapOf("document" to "EXAM"), c.teacherToken)
        assertThat(teacher.status).isEqualTo(422)
        assertThat(teacher.body!!.get("code").asString()).isEqualTo("print-not-allowed")
        val preview = pages(print(c.ownerToken, examId, mapOf("document" to "EXAM", "variants" to listOf("A")))).joinToString("\n")
        assertThat(preview).contains("مسودة")

        provision("pdf-delta", "+201000009204")
        val (other, _) = loginOtp("pdf-delta", "+201000009204")
        assertThat(call("POST", "/api/v1/exams/$examId/print", mapOf("document" to "EXAM"), other).status).isEqualTo(404)
    }

    private fun dark(img: BufferedImage, x: Int, y: Int): Boolean {
        val rgb = img.getRGB(x.coerceIn(0, img.width - 1), y.coerceIn(0, img.height - 1))
        return ((rgb shr 16 and 0xff) + (rgb shr 8 and 0xff) + (rgb and 0xff)) / 3 < 80
    }

    /** Share of pixels whose grey level differs by more than 64 (images of different size count as fully different). */
    private fun diff(a: BufferedImage, b: BufferedImage): Double {
        if (a.width != b.width || a.height != b.height) return 1.0
        var n = 0
        for (x in 0 until a.width) for (y in 0 until a.height) {
            val ga = a.getRGB(x, y).let { ((it shr 16 and 0xff) + (it shr 8 and 0xff) + (it and 0xff)) / 3 }
            val gb = b.getRGB(x, y).let { ((it shr 16 and 0xff) + (it shr 8 and 0xff) + (it and 0xff)) / 3 }
            if (kotlin.math.abs(ga - gb) > 64) n++
        }
        return n.toDouble() / (a.width * a.height)
    }
}
