package app.taallam.ai.internal

/** Last line of defence: removes what identifies a person from text that leaves the server. */
object PiiScrubber {
    private const val D = "[0-9\u0660-\u0669]"
    private val EMAIL = Regex("[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}")
    private val NATIONAL_ID = Regex("(?<!$D)[23\u0662\u0663]$D{13}(?!$D)")
    private val PHONE = Regex("(?<!$D)(?:(?:\\+|00)$D{1,3}[ -]?$D(?:[ -]?$D){7,11}|[0\u0660][1\u0661][0125\u0660\u0661\u0662\u0665](?:[ -]?$D){8})(?!$D)")

    fun clean(text: String): String = text.replace(EMAIL, "[removed]").replace(NATIONAL_ID, "[removed]").replace(PHONE, "[removed]")
}
