package app.taallam.kernel

import java.net.URI
import java.util.UUID

/**
 * Rich documents are TipTap/ProseMirror JSON (R6.1), never HTML: clients render known node types only. This checks the
 * tree against an allow-list, bounds its size and the LaTeX of math nodes, and keeps links to http(s)/mailto.
 */
object RichDocs {
    private val NODES = setOf(
        "doc", "paragraph", "text", "heading", "bulletList", "orderedList", "listItem", "blockquote", "codeBlock", "hardBreak",
        "horizontalRule", "image", "mathInline", "mathBlock", "table", "tableRow", "tableCell", "tableHeader",
    )
    private val MARKS = setOf("bold", "italic", "underline", "strike", "code", "link", "subscript", "superscript", "highlight", "textStyle")
    private const val MAX_NODES = 20_000
    private const val MAX_TEXT = 200_000
    private const val MAX_LATEX = 4_000

    fun validate(doc: Map<String, Any?>?) {
        if (doc == null) return
        if (doc["type"] != "doc") throw DomainException("invalid-document", "The document root must be of type doc")
        var nodes = 0
        var text = 0
        fun walk(node: Any?, depth: Int) {
            if (depth > 40) throw DomainException("invalid-document", "The document is nested too deeply")
            val n = node as? Map<*, *> ?: throw DomainException("invalid-document", "Every node must be an object")
            if (++nodes > MAX_NODES) throw DomainException("document-too-large", "The document has too many parts")
            val type = n["type"] as? String
            if (type !in NODES) throw DomainException("invalid-document", "Unsupported node type '$type'")
            (n["text"] as? String)?.let { text += it.length }
            if (text > MAX_TEXT) throw DomainException("document-too-large", "The document has too much text")
            val attrs = n["attrs"] as? Map<*, *>
            if (type == "mathInline" || type == "mathBlock") {
                val latex = attrs?.get("latex") as? String ?: throw DomainException("invalid-document", "A math node needs attrs.latex")
                if (latex.length > MAX_LATEX) throw DomainException("invalid-document", "An equation is too long")
            }
            if (type == "image") {
                val fileId = attrs?.get("fileId") as? String
                if (fileId == null || runCatching { UUID.fromString(fileId) }.isFailure) throw DomainException("invalid-document", "An image must reference an uploaded file")
            }
            (n["marks"] as? List<*>)?.forEach { m ->
                val mark = m as? Map<*, *> ?: throw DomainException("invalid-document", "Every mark must be an object")
                val mt = mark["type"] as? String
                if (mt !in MARKS) throw DomainException("invalid-document", "Unsupported mark '$mt'")
                if (mt == "link") {
                    val href = (mark["attrs"] as? Map<*, *>)?.get("href") as? String
                    val scheme = href?.let { runCatching { URI(it).scheme?.lowercase() }.getOrNull() }
                    if (scheme !in setOf("http", "https", "mailto")) throw DomainException("invalid-document", "Links must use http, https or mailto")
                }
            }
            (n["content"] as? List<*>)?.forEach { walk(it, depth + 1) }
        }
        walk(doc, 0)
    }

    /** File ids of images embedded in the document. */
    fun fileIds(doc: Map<String, Any?>?): Set<UUID> {
        val out = LinkedHashSet<UUID>()
        fun walk(node: Any?) {
            val n = node as? Map<*, *> ?: return
            if (n["type"] == "image") ((n["attrs"] as? Map<*, *>)?.get("fileId") as? String)?.let { runCatching { UUID.fromString(it) }.getOrNull() }?.let(out::add)
            (n["content"] as? List<*>)?.forEach(::walk)
        }
        walk(doc)
        return out
    }

    /** Plain text of the document, for search. */
    fun plainText(doc: Map<String, Any?>?): String {
        val sb = StringBuilder()
        fun walk(node: Any?) {
            val n = node as? Map<*, *> ?: return
            (n["text"] as? String)?.let { sb.append(it).append(' ') }
            (n["content"] as? List<*>)?.forEach(::walk)
        }
        walk(doc)
        return sb.toString()
    }
}
