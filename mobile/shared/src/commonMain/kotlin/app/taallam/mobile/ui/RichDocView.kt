package app.taallam.mobile.ui

import androidx.compose.foundation.Image
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextDecoration
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.text.withStyle
import androidx.compose.ui.unit.dp
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.intOrNull
import kotlinx.serialization.json.jsonPrimitive
import org.jetbrains.compose.resources.decodeToImageBitmap

private fun JsonObject.type(): String? = (this["type"] as? JsonPrimitive)?.contentOrNull
private fun JsonObject.children(): List<JsonObject> = (this["content"] as? JsonArray)?.mapNotNull { it as? JsonObject }.orEmpty()
private fun JsonObject.attr(name: String): String? = ((this["attrs"] as? JsonObject)?.get(name) as? JsonPrimitive)?.contentOrNull

/**
 * Renders a lesson body (the server-validated RichDoc of ADR-0016) natively: paragraphs, headings, lists, quotes,
 * code, images by file id from [images], and equations. Unknown node types are skipped, never interpreted. Equations
 * show their LaTeX source left-to-right (there is no TeX typesetter in Compose Multiplatform).
 */
@Composable
fun RichDocView(doc: JsonObject?, images: Map<String, ByteArray>, modifier: Modifier = Modifier) {
    if (doc == null) return
    Column(modifier, verticalArrangement = Arrangement.spacedBy(8.dp)) {
        doc.children().forEach { Block(it, images, depth = 0) }
    }
}

@Composable
private fun Block(node: JsonObject, images: Map<String, ByteArray>, depth: Int) {
    when (node.type()) {
        "paragraph" -> Text(inline(node))
        "heading" -> {
            val style = when ((node["attrs"] as? JsonObject)?.get("level")?.jsonPrimitive?.intOrNull) {
                1 -> MaterialTheme.typography.titleLarge
                2 -> MaterialTheme.typography.titleMedium
                else -> MaterialTheme.typography.titleSmall
            }
            Text(inline(node), style = style)
        }
        "bulletList", "orderedList" -> Column(Modifier.padding(start = 12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            val ordered = node.type() == "orderedList"
            node.children().forEachIndexed { i, item ->
                Row(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    Text(if (ordered) "${i + 1}." else "•")
                    Column { item.children().forEach { Block(it, images, depth + 1) } }
                }
            }
        }
        "blockquote" -> Column(Modifier.padding(start = 16.dp)) { node.children().forEach { Block(it, images, depth + 1) } }
        "codeBlock" -> Text(
            node.children().joinToString("") { (it["text"] as? JsonPrimitive)?.contentOrNull.orEmpty() },
            style = TextStyle(fontFamily = FontFamily.Monospace, textDirection = TextDirection.Ltr),
        )
        "horizontalRule" -> HorizontalDivider()
        "mathBlock" -> Text(node.attr("latex").orEmpty(), style = MathStyle, modifier = Modifier.fillMaxWidth())
        "image" -> node.attr("fileId")?.let { id ->
            val bitmap = rememberBitmap(images[id])
            if (bitmap != null) {
                Image(bitmap, contentDescription = node.attr("alt"), contentScale = ContentScale.FillWidth, modifier = Modifier.widthIn(max = 640.dp).fillMaxWidth())
            } else {
                node.attr("alt")?.let { Text("[$it]", style = MaterialTheme.typography.bodySmall) }
            }
        }
        else -> if (depth < 8) node.children().forEach { Block(it, images, depth + 1) }
    }
}

private val MathStyle = TextStyle(fontFamily = FontFamily.Serif, fontStyle = FontStyle.Italic, textDirection = TextDirection.Ltr)

@Composable
private fun rememberBitmap(bytes: ByteArray?): ImageBitmap? = remember(bytes) { bytes?.let { runCatching { it.decodeToImageBitmap() }.getOrNull() } }

/** Text runs with bold/italic/underline/strike/code marks; links show as underlined text (opening them is the reader's choice elsewhere). */
private fun inline(node: JsonObject): AnnotatedString = buildAnnotatedString {
    node.children().forEach { child ->
        when (child.type()) {
            "text" -> {
                val marks = (child["marks"] as? JsonArray)?.mapNotNull { (it as? JsonObject)?.type() }.orEmpty()
                val style = SpanStyle(
                    fontWeight = if ("bold" in marks) FontWeight.Bold else null,
                    fontStyle = if ("italic" in marks) FontStyle.Italic else null,
                    fontFamily = if ("code" in marks) FontFamily.Monospace else null,
                    textDecoration = when {
                        "underline" in marks || "link" in marks -> TextDecoration.Underline
                        "strike" in marks -> TextDecoration.LineThrough
                        else -> null
                    },
                )
                withStyle(style) { append((child["text"] as? JsonPrimitive)?.contentOrNull.orEmpty()) }
            }
            "hardBreak" -> append('\n')
            "mathInline" -> withStyle(SpanStyle(fontFamily = FontFamily.Serif, fontStyle = FontStyle.Italic)) { append("⁦${child.attr("latex").orEmpty()}⁩") }
        }
    }
}
