package app.taallam

import app.taallam.testsupport.FinanceTest
import org.apache.pdfbox.Loader
import org.apache.pdfbox.text.PDFTextStripper
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Assumptions.assumeTrue
import org.junit.jupiter.api.Test
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import javax.imageio.ImageIO

/** M35 document templates: an institution's own layout is checked, previewed and used for real papers. */
class DocumentTemplatesIT : FinanceTest() {
    private fun code(r: Response) = r.body?.get("code")?.asString()

    private fun post(path: String, body: Any, token: String): Pair<Int, ByteArray> {
        val req = HttpRequest.newBuilder(URI.create("http://localhost:$port$path")).header("Authorization", "Bearer $token").header("Content-Type", "application/json")
            .POST(HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body))).build()
        return HttpClient.newHttpClient().send(req, HttpResponse.BodyHandlers.ofByteArray()).let { it.statusCode() to it.body() }
    }

    private fun text(pdf: ByteArray): String = Loader.loadPDF(pdf).use { PDFTextStripper().getText(it) }

    @Test
    fun `templates are checked, versioned and kept per institution`() {
        provision("templates", "+201000003501")
        val owner = loginOtp("templates", "+201000003501").first
        val body = mapOf("kind" to "REPORT_CARD", "locale" to "ar", "name" to "شهادتنا", "html" to "<p>{{studentName}}</p>{{{content}}}", "css" to "p { color: red }", "isDefault" to true)
        fun bad(vararg change: Pair<String, Any>) = assertThat(code(call("POST", "/api/v1/document-templates", body + change, owner)))
        bad("html" to "{{password}}").isEqualTo("unknown-field")
        bad("html" to "{{#results}}").isEqualTo("invalid-template")
        bad("css" to "@import 'https://evil.test/a.css';").isEqualTo("unsafe-css")
        bad("kind" to "BUBBLE_SHEET").isEqualTo("template-unsupported")
        val first = call("POST", "/api/v1/document-templates", body, owner).expect(201)
        assertThat(first.get("templateVersion").asInt()).isEqualTo(1)
        // One default per kind and language.
        call("POST", "/api/v1/document-templates", body + ("name" to "الثانية"), owner).expect(201)
        val list = call("GET", "/api/v1/document-templates?kind=REPORT_CARD", token = owner).expect(200).values().toList()
        assertThat(list.filter { it.get("isDefault").asBoolean() }.map { it.get("name").asString() }).containsExactly("الثانية")
        val id = first.get("id").asString()
        assertThat(call("PUT", "/api/v1/document-templates/$id", body, owner, mapOf("If-Match" to "\"1\"")).status).isEqualTo(412)
        assertThat(call("PUT", "/api/v1/document-templates/$id", body, owner, mapOf("If-Match" to "\"2\"")).expect(200).get("templateVersion").asInt()).isEqualTo(3)
        val kinds = call("GET", "/api/v1/document-templates/kinds", token = owner).expect(200).values().toList()
        assertThat(kinds).hasSize(15)
        assertThat(kinds.filterNot { it.get("supported").asBoolean() }.map { it.get("kind").asString() }).containsExactlyInAnyOrder("BUBBLE_SHEET", "INVOICE", "STATEMENT", "PAYSLIP")

        provision("templates-other", "+201000003502")
        val stranger = loginOtp("templates-other", "+201000003502").first
        assertThat(call("GET", "/api/v1/document-templates/$id", token = stranger).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/document-templates", token = stranger).expect(200).size()).isZero()
        call("DELETE", "/api/v1/document-templates/$id", token = owner).expect(204)
        assertThat(call("GET", "/api/v1/document-templates/$id", token = owner).status).isEqualTo(404)
    }

    @Test
    fun `every starter prints, and receipts and cards use the institution's layout`() {
        assumeTrue(CHROMIUM != null, "needs a Chromium browser")
        val today = schoolToday()
        val f = feeSchool("tpl-print", "+201000003503", today)
        val owner = f.s.token
        call("GET", "/api/v1/document-templates/kinds", token = owner).expect(200).values().filter { it.get("supported").asBoolean() }.forEach { k ->
            val s = k.get("starters").get("ar")
            val (status, pdf) = post("/api/v1/document-templates/preview", mapOf("kind" to k.get("kind").asString(), "locale" to "ar", "html" to s.get("html").asString(), "css" to s.get("css").asString()), owner)
            assertThat(status).describedAs(k.get("kind").asString()).isEqualTo(200)
            Loader.loadPDF(pdf).use { assertThat(it.numberOfPages).describedAs(k.get("kind").asString()).isEqualTo(1) }
        }

        val student = createStudent(f.s, "أحمد سعيد").also { enroll(f.s, it, "G1-A", today.minusDays(5)) }
        assign(f, studentIds = listOf(student))
        call("POST", "/api/v1/cashier-shifts", mapOf("branchId" to f.s.branchId, "openingFloat" to money(0)), owner).expect(201)
        val paid = pay(owner, mapOf("studentId" to student, "branchId" to f.s.branchId, "method" to "CASH", "amount" to money(1_500_000))).expect(201)
        val receipt = paid.get("receiptId")?.asString() ?: paid.get("receipt").get("id").asString()
        val builtIn = getBytes("/api/v1/receipts/$receipt?layout=THERMAL_80MM", owner).second
        fun template(kind: String, html: String, css: String = "") =
            call("POST", "/api/v1/document-templates", mapOf("kind" to kind, "locale" to "ar", "html" to html, "css" to css, "isDefault" to true), owner).expect(201).get("id").asString()
        template("RECEIPT_A4", "<h1>MYRECEIPT {{number}}</h1>{{#lines}}<p>L {{invoice}} {{lineAmount}}</p>{{/lines}}<p>{{studentName}}</p>")
        val a4 = text(getBytes("/api/v1/receipts/$receipt?layout=A4", owner).second)
        assertThat(a4).contains("MYRECEIPT", "INV-", "12600.00").contains("أحمد")
        template("RECEIPT_80MM", "<h1>{{school}}</h1><p>{{amount}}</p>")
        val strip = getBytes("/api/v1/receipts/$receipt?layout=THERMAL_80MM", owner).second
        assertThat(strip).isNotEqualTo(builtIn)
        ImageIO.read(strip.inputStream()).let { assertThat(it.width).isEqualTo(576); assertThat(it.height).isBetween(60, 500) }
        val card = template("ID_CARD", "<p>CARD {{studentCode}}</p><img src=\"{{qr}}\" style=\"width:20mm\" alt=\"\">")
        val printed = getBytes("/api/v1/students/$student/id-card?format=PDF", owner).second
        assertThat(text(printed)).contains("CARD")
        Loader.loadPDF(printed).use { assertThat(it.getPage(0).mediaBox.width).isBetween(241f, 244f) }
        call("DELETE", "/api/v1/document-templates/$card", token = owner).expect(204)
        assertThat(text(getBytes("/api/v1/students/$student/id-card?format=PDF", owner).second)).doesNotContain("CARD")
    }
}
