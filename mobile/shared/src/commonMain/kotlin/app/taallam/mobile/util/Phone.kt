package app.taallam.mobile.util

/** Normalizes Egyptian mobile numbers typed in local formats (and Arabic-Indic digits) to E.164; null when invalid. */
object Phone {
    private val international = Regex("^\\+[1-9]\\d{7,14}$")
    private val doubleZero = Regex("^00[1-9]\\d{7,14}$")
    private val egyptLocal = Regex("^01[0125]\\d{8}$")
    private val egyptNoZero = Regex("^1[0125]\\d{8}$")

    fun normalize(input: String): String? {
        val s = toLatinDigits(input).filterNot { it.isWhitespace() || it == '-' || it == '(' || it == ')' }
        return when {
            international.matches(s) -> s
            doubleZero.matches(s) -> "+" + s.drop(2)
            egyptLocal.matches(s) -> "+2$s"
            egyptNoZero.matches(s) -> "+20$s"
            else -> null
        }
    }

    fun toLatinDigits(s: String): String = buildString(s.length) {
        for (c in s) {
            append(
                when (c) {
                    in '٠'..'٩' -> '0' + (c - '٠')
                    in '۰'..'۹' -> '0' + (c - '۰')
                    else -> c
                },
            )
        }
    }
}
