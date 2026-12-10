package app.taallam.documents.internal

import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.documents.RendererUnavailableException
import app.taallam.kernel.DomainException
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.annotation.Value
import org.springframework.core.io.support.PathMatchingResourcePatternResolver
import org.springframework.stereotype.Service
import java.io.ByteArrayOutputStream
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.nio.file.Files
import java.nio.file.Path
import java.time.Duration
import java.util.Base64
import java.util.UUID
import java.util.concurrent.Semaphore
import java.util.concurrent.TimeUnit

/** Prints one self-contained HTML page to PDF. */
interface PdfEngine {
    fun print(html: String): ByteArray
}

/**
 * Gotenberg 8 (`POST /forms/chromium/convert/html`, the page as `index.html`). The page sets its own size and margins
 * with CSS (`preferCssPageSize`) and flags `window.status = 'ready'` once equations are typeset.
 */
class GotenbergEngine(baseUrl: String, private val timeout: Duration = Duration.ofSeconds(90)) : PdfEngine {
    private val endpoint = URI.create(baseUrl.trimEnd('/') + "/forms/chromium/convert/html")
    private val http = HttpClient.newBuilder().connectTimeout(Duration.ofSeconds(10)).build()

    override fun print(html: String): ByteArray {
        val boundary = "----taallam" + UUID.randomUUID().toString().replace("-", "")
        val body = ByteArrayOutputStream()
        fun field(name: String, value: String) {
            body.write("--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n".toByteArray())
        }
        field("preferCssPageSize", "true")
        field("printBackground", "true")
        field("waitForExpression", "window.status === 'ready'")
        body.write("--$boundary\r\nContent-Disposition: form-data; name=\"files\"; filename=\"index.html\"\r\nContent-Type: text/html; charset=utf-8\r\n\r\n".toByteArray())
        body.write(html.toByteArray(Charsets.UTF_8))
        body.write("\r\n--$boundary--\r\n".toByteArray())
        val request = HttpRequest.newBuilder(endpoint)
            .timeout(timeout)
            .header("Content-Type", "multipart/form-data; boundary=$boundary")
            .POST(HttpRequest.BodyPublishers.ofByteArray(body.toByteArray()))
            .build()
        val response = try {
            http.send(request, HttpResponse.BodyHandlers.ofByteArray())
        } catch (e: java.io.IOException) {
            throw DomainException("renderer-failed", "The PDF renderer could not be reached")
        }
        if (response.statusCode() != 200) throw DomainException("renderer-failed", "The PDF renderer answered ${response.statusCode()}")
        return response.body()
    }
}

/**
 * A local Chrome/Chromium/Edge binary in headless mode (development machines and CI without containers). Each print
 * gets a throw-away profile; every host name resolves to nothing, so a page cannot reach the network.
 */
class ChromiumCliEngine(private val binary: Path, private val timeout: Duration = Duration.ofSeconds(90)) : PdfEngine {
    private val slots = Semaphore(2)
    private val log = LoggerFactory.getLogger(javaClass)

    override fun print(html: String): ByteArray {
        slots.acquire()
        val dir = Files.createTempDirectory("taallam-pdf")
        val output = dir.resolve("chrome.log")
        try {
            val page = dir.resolve("index.html")
            Files.writeString(page, html)
            val out = dir.resolve("out.pdf")
            val process = ProcessBuilder(
                binary.toString(), "--headless", "--disable-gpu", "--no-first-run", "--no-default-browser-check", "--disable-extensions",
                "--user-data-dir=${dir.resolve("profile")}", "--host-resolver-rules=MAP * ~NOTFOUND", "--no-pdf-header-footer",
                "--run-all-compositor-stages-before-draw", "--virtual-time-budget=15000", "--print-to-pdf=$out", page.toUri().toString(),
            ).redirectErrorStream(true).redirectOutput(output.toFile()).start()
            if (!process.waitFor(timeout.toSeconds(), TimeUnit.SECONDS)) {
                process.destroyForcibly()
                throw DomainException("renderer-failed", "The PDF renderer timed out")
            }
            if (!Files.exists(out) || Files.size(out) == 0L) {
                log.error("{} ended with {} and no file: {}", binary, process.exitValue(), runCatching { output.toFile().readText().takeLast(2_000) }.getOrDefault(""))
                throw DomainException("renderer-failed", "The PDF renderer produced no file")
            }
            return Files.readAllBytes(out)
        } finally {
            slots.release()
            runCatching { dir.toFile().deleteRecursively() }
        }
    }
}

/** KaTeX (MIT, vendored under resources/documents/katex) with its fonts inlined, so pages need no network. */
internal object Katex {
    val script: String by lazy { text("documents/katex/katex.min.js") }

    val css: String by lazy {
        var css = text("documents/katex/katex.min.css")
        // Only the woff2 faces are kept, as data URIs; the woff/ttf fallbacks are removed.
        css = css.replace(Regex(""",url\(fonts/[^)]+\.(?:woff|ttf)\) format\("(?:woff|truetype)"\)"""), "")
        Regex("""url\(fonts/([^)]+\.woff2)\)""").replace(css) { m ->
            val bytes = PathMatchingResourcePatternResolver().getResource("classpath:documents/katex/fonts/${m.groupValues[1]}").inputStream.use { it.readBytes() }
            "url(data:font/woff2;base64,${Base64.getEncoder().encodeToString(bytes)})"
        }
    }

    private fun text(path: String) = PathMatchingResourcePatternResolver().getResource("classpath:$path").inputStream.use { it.readBytes().toString(Charsets.UTF_8) }
}

@Service
class DocumentsService(
    @Value("\${taallam.documents.gotenberg-url:}") gotenbergUrl: String,
    @Value("\${taallam.documents.chromium-path:}") chromiumPath: String,
) : DocumentsApi {
    private val log = LoggerFactory.getLogger(javaClass)

    private val engine: PdfEngine? = when {
        gotenbergUrl.isNotBlank() -> GotenbergEngine(gotenbergUrl)
        chromiumPath.isNotBlank() && Files.isExecutable(Path.of(chromiumPath)) -> ChromiumCliEngine(Path.of(chromiumPath))
        else -> null
    }.also { if (it == null) log.warn("No PDF renderer configured (taallam.documents.gotenberg-url or chromium-path); exam printing is unavailable") }

    override val available: Boolean get() = engine != null

    override fun page(title: String, lang: String, body: String, css: String, pageNumbers: Boolean, landscape: Boolean): String {
        val dir = if (lang == "ar") "rtl" else "ltr"
        val footer = if (!pageNumbers) "" else if (lang == "ar") """@bottom-center { content: "صفحة " counter(page) " من " counter(pages); font: 9pt $FONTS; }"""
        else """@bottom-center { content: "Page " counter(page) " of " counter(pages); font: 9pt $FONTS; }"""
        return """<!DOCTYPE html>
<html lang="${Html.esc(lang)}" dir="$dir"><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="$CSP"><title>${Html.esc(title)}</title>
<style>${Katex.css}</style>
<style>
@page { size: A4${if (landscape) " landscape" else ""}; margin: 14mm 14mm 16mm 14mm; $footer }
html { font-family: $FONTS; font-size: 11.5pt; line-height: 1.55; color: #000; }
body { margin: 0; }
p { margin: 0 0 4pt; }
.math.display { display: block; text-align: center; margin: 4pt 0; }
.doc-img { max-width: 100%; max-height: 70mm; }
.doc-table { border-collapse: collapse; } .doc-table td, .doc-table th { border: 1px solid #555; padding: 2pt 5pt; }
pre { font-family: Consolas, "Courier New", monospace; white-space: pre-wrap; }
$css
</style></head><body>
$body
<script>${Katex.script}</script>
<script>
(function () {
  document.querySelectorAll('.math[data-latex]').forEach(function (el) {
    try { katex.render(el.getAttribute('data-latex'), el, { throwOnError: false, displayMode: el.classList.contains('display'), output: 'html' }); } catch (e) {}
  });
  var done = function () { window.status = 'ready'; };
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(done); else done();
})();
</script>
</body></html>"""
    }

    override fun renderPdf(html: String): ByteArray = (engine ?: throw RendererUnavailableException()).print(html)

    companion object {
        /** A second lock besides the escaping: the page can show inline images and fonts, and reach nothing. */
        const val CSP = "default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'"
        const val FONTS = "\"Noto Naskh Arabic\", \"Amiri\", \"Segoe UI\", Tahoma, Arial, sans-serif"
    }
}
