package app.taallam.documents

import app.taallam.kernel.DomainException
import java.util.UUID

/**
 * Public interface of the documents module (M13/M35, ADR-0009). Modules build a document as HTML (with [Html] and
 * [RichDocHtml]) and the module prints it to PDF with headless Chromium: Gotenberg in production, a local Chrome binary
 * in development and tests. Pages never load anything from the network: images arrive inline as data URIs.
 */
interface DocumentsApi {
    /** Whether a PDF engine is configured; without one, [renderPdf] throws `renderer-unavailable`. */
    val available: Boolean

    /**
     * A complete HTML page: [lang]/`dir` set, A4 by default, Arabic-capable fonts, KaTeX rendering of `.math` elements
     * (their `data-latex`) before printing, and page numbers in the bottom margin when [pageNumbers] is set.
     */
    fun page(title: String, lang: String, body: String, css: String = "", pageNumbers: Boolean = true, landscape: Boolean = false): String

    /** Prints a page built with [page] to PDF. */
    fun renderPdf(html: String): ByteArray
}

class RendererUnavailableException : DomainException("renderer-unavailable", "No PDF renderer is configured on this server")

/** HTML escaping for text placed in documents. */
object Html {
    fun esc(s: String?): String {
        if (s == null) return ""
        val sb = StringBuilder(s.length + 16)
        for (c in s) when (c) {
            '&' -> sb.append("&amp;")
            '<' -> sb.append("&lt;")
            '>' -> sb.append("&gt;")
            '"' -> sb.append("&quot;")
            '\'' -> sb.append("&#39;")
            else -> sb.append(c)
        }
        return sb.toString()
    }
}

/**
 * Turns a validated RichDoc (ADR-0016) into HTML for printing. Only known node and mark types produce markup; text is
 * escaped; links become plain underlined text (paper cannot follow them); images are taken from [images] (file id →
 * data URI) and dropped when missing. Equations become `.math` elements that the page typesets with KaTeX.
 */
object RichDocHtml {
    fun render(doc: Map<String, Any?>?, images: (UUID) -> String? = { null }): String {
        if (doc == null) return ""
        val sb = StringBuilder()
        (doc["content"] as? List<*>)?.forEach { block(it, sb, images, 0) }
        return sb.toString()
    }

    /** Inline content only (for a one-line option): paragraphs are joined with spaces. */
    fun inline(doc: Map<String, Any?>?, images: (UUID) -> String? = { null }): String {
        if (doc == null) return ""
        val sb = StringBuilder()
        var first = true
        (doc["content"] as? List<*>)?.forEach { b ->
            val n = b as? Map<*, *> ?: return@forEach
            if (!first) sb.append(' ')
            first = false
            when (n["type"]) {
                "paragraph", "heading" -> inlines(n, sb, images)
                else -> block(n, sb, images, 0)
            }
        }
        return sb.toString()
    }

    private fun block(node: Any?, sb: StringBuilder, images: (UUID) -> String?, depth: Int) {
        val n = node as? Map<*, *> ?: return
        if (depth > 40) return
        val children = n["content"] as? List<*>
        when (n["type"]) {
            "paragraph" -> { sb.append("<p>"); inlines(n, sb, images); sb.append("</p>") }
            "heading" -> {
                val level = ((n["attrs"] as? Map<*, *>)?.get("level") as? Number)?.toInt()?.coerceIn(1, 4) ?: 3
                sb.append("<h").append(level + 2).append('>'); inlines(n, sb, images); sb.append("</h").append(level + 2).append('>')
            }
            "bulletList" -> { sb.append("<ul>"); children?.forEach { block(it, sb, images, depth + 1) }; sb.append("</ul>") }
            "orderedList" -> { sb.append("<ol>"); children?.forEach { block(it, sb, images, depth + 1) }; sb.append("</ol>") }
            "listItem" -> { sb.append("<li>"); children?.forEach { block(it, sb, images, depth + 1) }; sb.append("</li>") }
            "blockquote" -> { sb.append("<blockquote>"); children?.forEach { block(it, sb, images, depth + 1) }; sb.append("</blockquote>") }
            "codeBlock" -> { sb.append("<pre dir=\"ltr\">"); children?.forEach { (it as? Map<*, *>)?.get("text")?.let { t -> sb.append(Html.esc(t as? String)) } }; sb.append("</pre>") }
            "horizontalRule" -> sb.append("<hr>")
            "mathBlock" -> sb.append("<div class=\"math display\" dir=\"ltr\" data-latex=\"").append(Html.esc(latex(n))).append("\">").append(Html.esc(latex(n))).append("</div>")
            "image" -> image(n, sb, images)
            "table" -> { sb.append("<table class=\"doc-table\">"); children?.forEach { block(it, sb, images, depth + 1) }; sb.append("</table>") }
            "tableRow" -> { sb.append("<tr>"); children?.forEach { block(it, sb, images, depth + 1) }; sb.append("</tr>") }
            "tableCell", "tableHeader" -> {
                val tag = if (n["type"] == "tableHeader") "th" else "td"
                sb.append('<').append(tag).append('>'); children?.forEach { block(it, sb, images, depth + 1) }; sb.append("</").append(tag).append('>')
            }
            else -> children?.forEach { block(it, sb, images, depth + 1) }
        }
    }

    private fun inlines(n: Map<*, *>, sb: StringBuilder, images: (UUID) -> String?) {
        (n["content"] as? List<*>)?.forEach { c ->
            val child = c as? Map<*, *> ?: return@forEach
            when (child["type"]) {
                "text" -> {
                    val marks = (child["marks"] as? List<*>)?.mapNotNull { (it as? Map<*, *>)?.get("type") as? String }.orEmpty()
                    val tags = marks.mapNotNull { MARK_TAGS[it] }
                    tags.forEach { sb.append('<').append(it).append('>') }
                    sb.append(Html.esc(child["text"] as? String))
                    tags.asReversed().forEach { sb.append("</").append(it.substringBefore(' ')).append('>') }
                }
                "hardBreak" -> sb.append("<br>")
                "mathInline" -> sb.append("<span class=\"math\" dir=\"ltr\" data-latex=\"").append(Html.esc(latex(child))).append("\">").append(Html.esc(latex(child))).append("</span>")
                "image" -> image(child, sb, images)
            }
        }
    }

    private fun image(n: Map<*, *>, sb: StringBuilder, images: (UUID) -> String?) {
        val attrs = n["attrs"] as? Map<*, *>
        val id = (attrs?.get("fileId") as? String)?.let { runCatching { UUID.fromString(it) }.getOrNull() } ?: return
        val src = images(id) ?: return
        if (!src.startsWith("data:image/")) return
        sb.append("<img class=\"doc-img\" src=\"").append(Html.esc(src)).append("\" alt=\"").append(Html.esc(attrs["alt"] as? String)).append("\">")
    }

    private fun latex(n: Map<*, *>): String = ((n["attrs"] as? Map<*, *>)?.get("latex") as? String).orEmpty()

    private val MARK_TAGS = mapOf(
        "bold" to "strong", "italic" to "em", "underline" to "u", "strike" to "s", "code" to "code", "link" to "u",
        "subscript" to "sub", "superscript" to "sup", "highlight" to "mark",
    )
}
