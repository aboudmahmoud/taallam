package app.taallam.mobile.util

private val AMOUNT = Regex("""(\d{1,12})(?:\.(\d{0,2}))?""")

/** "150", "1,500.5" or "١٥٠٫٥٠" as minor units (two decimals), without floating point; null when it is not an amount. */
fun parseMinor(text: String): Long? {
    val plain = text.trim().map { c ->
        when (c) {
            in '٠'..'٩' -> '0' + (c - '٠')
            '٫' -> '.'
            else -> c
        }
    }.filterNot { it == ',' || it == '٬' || it == ' ' }.joinToString("")
    val m = AMOUNT.matchEntire(plain) ?: return null
    return m.groupValues[1].toLong() * 100 + m.groupValues[2].padEnd(2, '0').toLong()
}
