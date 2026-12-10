package app.taallam.kernel

/** Text in Arabic (required) and English (optional). Serialized as {"ar": "...", "en": "..."}. */
data class LocalizedText(val ar: String, val en: String? = null) {
    init {
        require(ar.isNotBlank()) { "Arabic text is required" }
    }

    fun resolve(locale: String): String = if (locale.startsWith("en") && !en.isNullOrBlank()) en else ar

    fun toMap(): Map<String, String> = buildMap {
        put("ar", ar)
        en?.let { put("en", it) }
    }

    companion object {
        fun fromMap(map: Map<String, String?>): LocalizedText =
            LocalizedText(map["ar"] ?: map["en"] ?: error("LocalizedText requires 'ar' or 'en'"), map["en"])
    }
}
