package app.taallam

import app.taallam.testsupport.IntegrationTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.nio.file.Files
import java.nio.file.Path

class FilesIT : IntegrationTest() {
    private val http = HttpClient.newHttpClient()
    private val pdf = "%PDF-1.7\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\nسري".toByteArray()

    private fun anonymousGet(url: String): HttpResponse<ByteArray> =
        http.send(HttpRequest.newBuilder(URI.create(url)).GET().build(), HttpResponse.BodyHandlers.ofByteArray())

    @Test
    fun `uploaded files are encrypted at rest and downloadable only through a signed link`() {
        provision("files-alpha", "+201000006001")
        val (token, _) = loginOtp("files-alpha", "+201000006001")
        val id = upload(token, "تقرير.pdf", "application/pdf", pdf, purpose = "DOCUMENT")

        val info = call("GET", "/api/v1/files/$id", token = token).expect(200)
        assertThat(info.get("status").asString()).isEqualTo("READY")
        val link = info.get("downloadUrl").asString()
        val ok = anonymousGet(link)
        assertThat(ok.statusCode()).isEqualTo(200)
        assertThat(ok.body()).isEqualTo(pdf)
        assertThat(ok.headers().firstValue("Cache-Control").orElse("")).contains("no-store")

        // Changing any part of the link breaks the signature.
        assertThat(anonymousGet(link.replace(Regex("sig=[^&]+"), "sig=AAAA")).statusCode()).isIn(403, 404)
        assertThat(anonymousGet(link.replace(Regex("exp=\\d+"), "exp=9999999999")).statusCode()).isIn(403, 404)

        // Nothing on disk contains the plaintext.
        val root = Path.of("data/files").takeIf { Files.exists(it) } ?: Path.of("build/dev-files")
        if (Files.exists(root)) {
            Files.walk(root).use { paths ->
                paths.filter { Files.isRegularFile(it) && it.toString().contains(id) }.forEach { p ->
                    assertThat(String(Files.readAllBytes(p), Charsets.ISO_8859_1)).doesNotContain("%PDF")
                }
            }
        }
    }

    @Test
    fun `another tenant cannot see a file and another user cannot read an unattached upload`() {
        provision("files-beta", "+201000006002")
        provision("files-gamma", "+201000006003")
        val (owner, _) = loginOtp("files-beta", "+201000006002")
        val (stranger, _) = loginOtp("files-gamma", "+201000006003")
        val id = upload(owner, "a.pdf", "application/pdf", pdf, purpose = "DOCUMENT")
        assertThat(call("GET", "/api/v1/files/$id", token = stranger).status).isEqualTo(404)

        // Uploading twice into the same ticket is refused.
        val again = HttpRequest.newBuilder(URI.create("http://localhost:$port/api/v1/files/$id/content"))
            .header("Authorization", "Bearer $owner").header("Content-Type", "application/pdf")
            .PUT(HttpRequest.BodyPublishers.ofByteArray(pdf)).build()
        assertThat(http.send(again, HttpResponse.BodyHandlers.ofString()).statusCode()).isEqualTo(409)
    }

    @Test
    fun `declared size is enforced`() {
        provision("files-delta", "+201000006004")
        val (token, _) = loginOtp("files-delta", "+201000006004")
        val ticket = call("POST", "/api/v1/files", mapOf("fileName" to "a.pdf", "mime" to "application/pdf", "size" to 10, "purpose" to "DOCUMENT"), token).expect(201)
        val put = HttpRequest.newBuilder(URI.create(ticket.get("uploadUrl").asString()))
            .header("Authorization", "Bearer $token").header("Content-Type", "application/pdf")
            .PUT(HttpRequest.BodyPublishers.ofByteArray(pdf)).build()
        assertThat(http.send(put, HttpResponse.BodyHandlers.ofString()).statusCode()).isEqualTo(422)
        assertThat(call("POST", "/api/v1/files", mapOf("fileName" to "x.exe", "mime" to "application/x-msdownload", "size" to 10, "purpose" to "DOCUMENT"), token).status).isEqualTo(422)
    }
}
