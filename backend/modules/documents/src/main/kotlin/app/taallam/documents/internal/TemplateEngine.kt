package app.taallam.documents.internal

import app.taallam.documents.Html
import app.taallam.documents.TrustedHtml
import app.taallam.kernel.DomainException
import org.jsoup.Jsoup
import org.jsoup.nodes.Document
import org.jsoup.nodes.Entities
import org.jsoup.safety.Cleaner
import org.jsoup.safety.Safelist
import java.util.UUID

/**
 * The template language: `{{field}}` puts a value in (always escaped), `{{#list}}…{{/list}}` repeats for each row or shows
 * the part when the value is set, `{{^field}}…{{/field}}` shows it when the value is empty, and `{{{content}}}` places the
 * part the system lays out itself. There is no logic and no way to call anything.
 */
internal sealed interface Node {
    data class Text(val text: String) : Node
    data class Value(val key: String) : Node
    data class Section(val key: String, val inverted: Boolean, val body: List<Node>) : Node
}

internal object TemplateEngine {
    private val TAG = Regex("""\{\{\{\s*([\w.]+)\s*}}}|\{\{\s*([#^/]?)\s*([\w.]+)\s*}}""")

    fun parse(template: String): List<Node> {
        val stack = ArrayDeque<Pair<Node.Section?, MutableList<Node>>>()
        stack.addLast(null to ArrayList())
        var at = 0
        TAG.findAll(template).forEach { m ->
            if (m.range.first > at) stack.last().second += Node.Text(template.substring(at, m.range.first))
            at = m.range.last + 1
            val key = m.groupValues[1].ifEmpty { m.groupValues[3] }
            when (m.groupValues[2]) {
                "#", "^" -> {
                    if (stack.size > 5) invalid("Sections are nested too deeply")
                    stack.addLast(Node.Section(key, m.groupValues[2] == "^", emptyList()) to ArrayList())
                }
                "/" -> {
                    val (open, body) = stack.removeLast()
                    if (open == null || open.key != key) invalid("{{/$key}} closes nothing")
                    stack.last().second += open.copy(body = body)
                }
                else -> stack.last().second += Node.Value(key)
            }
        }
        if (stack.size > 1) invalid("{{#${stack.last().first!!.key}}} is not closed")
        template.substring(at).let { rest ->
            if ("{{" in rest) invalid("A {{ is not closed")
            stack.last().second += Node.Text(rest)
        }
        return stack.last().second
    }

    /** Every field the template names must exist for its kind; sections over a list bring the list's own fields into reach. */
    fun check(nodes: List<Node>, fields: List<TemplateField>) {
        nodes.forEach { n ->
            when (n) {
                is Node.Text -> Unit
                is Node.Value -> if (fields.none { it.key == n.key && it.fields == null }) unknown(n.key)
                is Node.Section -> {
                    val f = fields.firstOrNull { it.key == n.key } ?: unknown(n.key)
                    check(n.body, if (n.inverted) fields else f.fields.orEmpty() + fields)
                }
            }
        }
    }

    /**
     * Fills a template and cleans the result. Cleaning comes after filling, so a value can never turn into markup; the
     * system's own markup is put in last, and only where the template has text.
     */
    fun render(nodes: List<Node>, data: Map<String, Any?>): String {
        val slots = LinkedHashMap<String, String>()
        val sb = StringBuilder()
        fill(nodes, listOf(data), sb, slots)
        if (sb.length > MAX_OUTPUT) throw DomainException("document-too-large", "The filled template is too large")
        return HtmlCleaner.clean(sb.toString(), slots)
    }

    private fun fill(nodes: List<Node>, scopes: List<Map<*, *>>, sb: StringBuilder, slots: MutableMap<String, String>) {
        fun lookup(key: String): Any? = scopes.firstOrNull { it.containsKey(key) }?.get(key)
        nodes.forEach { n ->
            when (n) {
                is Node.Text -> sb.append(n.text)
                is Node.Value -> when (val v = lookup(n.key)) {
                    null -> Unit
                    is TrustedHtml -> {
                        val marker = "slot" + UUID.randomUUID().toString().replace("-", "")
                        slots[marker] = v.html
                        sb.append(marker)
                    }
                    else -> sb.append(Html.esc(v.toString()))
                }
                is Node.Section -> {
                    val v = lookup(n.key)
                    val empty = v == null || v == false || v == "" || (v is List<*> && v.isEmpty())
                    when {
                        n.inverted -> if (empty) fill(n.body, scopes, sb, slots)
                        empty -> Unit
                        v is List<*> -> v.forEach { row -> fill(n.body, listOfNotNull(row as? Map<*, *>) + scopes, sb, slots) }
                        else -> fill(n.body, scopes, sb, slots)
                    }
                }
            }
        }
    }

    private fun invalid(message: String): Nothing = throw DomainException("invalid-template", message, mapOf("field" to "html"))

    private fun unknown(key: String): Nothing = throw DomainException("unknown-field", "This document has no field named $key", mapOf("field" to "html", "name" to key))

    private const val MAX_OUTPUT = 5_000_000
}

/** Keeps layout markup and drops everything that could run, load or submit: pages are printed on the server. */
internal object HtmlCleaner {
    private val safelist = Safelist.none()
        .addTags(
            "div", "span", "p", "br", "hr", "h1", "h2", "h3", "h4", "h5", "h6", "b", "strong", "i", "em", "u", "s", "small", "sub", "sup", "mark", "bdi", "bdo", "ul", "ol", "li", "dl", "dt", "dd",
            "table", "caption", "colgroup", "col", "thead", "tbody", "tfoot", "tr", "th", "td", "img", "section", "article", "header", "footer", "main", "figure", "figcaption", "blockquote",
        )
        .addAttributes(":all", "class", "style", "dir", "lang")
        .addAttributes("td", "colspan", "rowspan").addAttributes("th", "colspan", "rowspan").addAttributes("col", "span").addAttributes("ol", "start", "type")
        .addAttributes("img", "src", "alt", "width", "height")
        .addProtocols("img", "src", "data")

    private val DATA_IMAGE = Regex("data:image/(png|jpeg|gif|webp|svg\\+xml);base64,[A-Za-z0-9+/=\\s]+", RegexOption.IGNORE_CASE)

    fun clean(html: String, slots: Map<String, String> = emptyMap()): String {
        val doc = Cleaner(safelist).clean(Jsoup.parseBodyFragment(html))
        doc.allElements.forEach { e ->
            if (e.hasAttr("style") && !CssRules.safe(e.attr("style"))) e.removeAttr("style")
            if (e.tagName() == "img" && !DATA_IMAGE.matches(e.attr("src"))) e.remove()
            e.attributes().asList().filter { a -> slots.keys.any { it in a.value } }.forEach { e.removeAttr(it.key) }
        }
        doc.outputSettings(Document.OutputSettings().prettyPrint(false).escapeMode(Entities.EscapeMode.xhtml))
        // One pass over the cleaned text: markup put in for one slot is never searched for another.
        return if (slots.isEmpty()) doc.body().html() else Regex("slot[0-9a-f]{32}").replace(doc.body().html()) { slots[it.value] ?: it.value }
    }
}

/** Template CSS may lay out and colour; it may not load, import or close the style element it sits in. */
internal object CssRules {
    private val URL = Regex("""url\(\s*(['"]?)(.{0,12})""", setOf(RegexOption.IGNORE_CASE, RegexOption.DOT_MATCHES_ALL))
    private val BANNED = Regex("""@import|@namespace|@charset|image-set|cross-fade|expression\s*\(|src\s*\(|[<\\]""", RegexOption.IGNORE_CASE)

    fun safe(css: String): Boolean = !BANNED.containsMatchIn(css) && "/*" !in css && URL.findAll(css).all { m -> m.groupValues[2].lowercase().let { it.startsWith("data:image/") || it.startsWith("data:font/") } }

    /** The CSS without its comments, so that what is checked is exactly what is printed. */
    fun checked(source: String): String {
        val css = source.replace(Regex("/\\*.*?\\*/", RegexOption.DOT_MATCHES_ALL), "")
        if (!safe(css)) {
            throw DomainException("unsafe-css", "The CSS may not load anything, import, or contain < or \\; images go in as data: URIs", mapOf("field" to "css"))
        }
        var depth = 0
        css.forEach { if (it == '{') depth++ else if (it == '}' && --depth < 0) depth = Int.MIN_VALUE / 2 }
        if (depth != 0) throw DomainException("invalid-css", "The braces of the CSS do not match", mapOf("field" to "css"))
        return css
    }
}
