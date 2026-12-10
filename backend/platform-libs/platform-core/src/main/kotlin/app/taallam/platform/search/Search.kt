package app.taallam.platform.search

import app.taallam.kernel.LocalizedText
import java.util.UUID

/** Contract schema SearchHit. [deepLink] is the path of the record in the web app. */
data class SearchHit(val type: String, val id: UUID, val title: String, val subtitle: String?, val deepLink: String, val score: Double)

/**
 * A module's part of the global search (M35). The module that owns the records answers for them: it checks the caller's
 * permission and data scope itself and returns nothing when the caller may not see them. Text is matched with
 * `platform.search_vector(…) @@ platform.search_query(?)`, so Arabic spelling variants find each other.
 */
interface SearchProvider {
    val types: Set<String>

    fun search(type: String, q: String, limit: Int): List<SearchHit>
}

/** Both names as one searchable SQL expression; the index of each table is built on exactly this text. */
object SearchSql {
    fun name(column: String) = "coalesce($column->>'ar', '') || ' ' || coalesce($column->>'en', '')"
}

/** `platform.search_text` for text compared in memory: no tashkeel or tatweel, one form of alef, ya and ta marbuta, Western digits. */
object SearchText {
    private val marks = Regex("[\\u064B-\\u0652\\u0670\\u0640]")
    private val separators = Regex("[-_/\\\\.,:;()+#\"'{}<>|&!*@%=?،؛؟\\[\\]\\s]+")
    private const val FROM = "أإآٱىةؤئ٠١٢٣٤٥٦٧٨٩"
    private const val TO = "اااايهوي0123456789"

    fun normalize(s: String): String =
        marks.replace(s.lowercase(), "").map { c -> FROM.indexOf(c).let { if (it < 0) c else TO[it] } }.joinToString("").replace(separators, " ").trim()
}

/** The name in the caller's language. */
fun LocalizedText.inLocale(locale: java.util.Locale): String = if (locale.language == "en") en ?: ar else ar
