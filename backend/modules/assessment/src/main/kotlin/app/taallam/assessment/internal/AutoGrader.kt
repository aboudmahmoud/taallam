package app.taallam.assessment.internal

import java.math.BigDecimal
import java.math.RoundingMode
import java.text.Normalizer

/**
 * Text comparison for typed answers (R14.3): case, Arabic diacritics and tatweel are ignored, the alef, ya, ta marbuta
 * and hamza-carrier variants are folded, Arabic-Indic digits become ASCII, and spacing and trailing punctuation do not
 * matter. "أَحْمَد" matches "احمد"; "مدرسة" matches "مدرسه".
 */
object AnswerText {
    private val marks = Regex("[\\u064B-\\u065F\\u0670\\u0640\\u06D6-\\u06ED]")
    private val spaces = Regex("\\s+")
    private val trailing = Regex("[\\s.,،;؛:!?؟\"'«»()\\[\\]-]+$")
    private val leading = Regex("^[\\s\"'«»(\\[-]+")

    fun normalize(s: String): String {
        var t = Normalizer.normalize(s, Normalizer.Form.NFKC).lowercase()
        t = marks.replace(t, "")
        val sb = StringBuilder(t.length)
        for (c in t) sb.append(
            when (c) {
                'أ', 'إ', 'آ', 'ٱ' -> 'ا'
                'ى' -> 'ي'
                'ة' -> 'ه'
                'ؤ' -> 'و'
                'ئ' -> 'ي'
                in '٠'..'٩' -> '0' + (c - '٠')
                in '۰'..'۹' -> '0' + (c - '۰')
                else -> c
            },
        )
        t = spaces.replace(sb.toString(), " ")
        t = trailing.replace(t, "")
        return leading.replace(t, "").trim()
    }

    fun matchesAny(answer: String?, accepted: Collection<*>): Boolean {
        val a = answer?.let(::normalize)?.takeIf { it.isNotEmpty() } ?: return false
        return accepted.any { it is String && normalize(it) == a }
    }
}

/** The outcome for one question: marks awarded, or [manual] when a teacher has to mark it. */
data class AutoMark(val marks: BigDecimal?, val manual: Boolean) {
    companion object {
        val MANUAL = AutoMark(null, true)
        fun of(m: BigDecimal) = AutoMark(m.setScale(2, RoundingMode.HALF_UP), false)
    }
}

/**
 * Marks one response against the printed key of the attempt's variant (keys are printed positions, so the student's
 * choices and the key use the same numbering). Rules:
 * - single/multiple choice and true/false: full marks for exactly the right answer, otherwise zero;
 * - fill in the blanks and matching: marks shared equally between blanks / pairs;
 * - ordering: full marks only for the whole order right;
 * - numeric: right within the tolerance;
 * - short answer: matched against the accepted answers when the author gave some (no match scores zero), otherwise
 *   marked by a teacher;
 * - essay: marked by a teacher unless the response is empty.
 * An empty or malformed response scores zero.
 */
object AutoGrader {
    fun grade(key: KeyEntry, response: Map<String, Any?>?): AutoMark {
        val full = key.marks
        val zero = AutoMark.of(BigDecimal.ZERO)
        if (response.isNullOrEmpty()) return zero
        return when (key.type) {
            QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE -> {
                val chosen = (response["keys"] as? List<*>)?.mapNotNull { it?.toString()?.toIntOrNull() }?.toSet() ?: return zero
                if (key.type == QuestionType.SINGLE_CHOICE && chosen.size != 1) return zero
                if (chosen == key.correct.toSet()) AutoMark.of(full) else zero
            }
            QuestionType.TRUE_FALSE -> {
                val v = response["value"] as? Boolean ?: return zero
                if (v == key.answer?.get("value")) AutoMark.of(full) else zero
            }
            QuestionType.NUMERIC -> {
                val n = (response["number"] as? Number)?.toDouble() ?: (response["number"] as? String)?.let { AnswerText.normalize(it).toDoubleOrNull() } ?: return zero
                val expected = (key.answer?.get("value") as? Number)?.toDouble() ?: return zero
                val tol = (key.answer["tolerance"] as? Number)?.toDouble() ?: 0.0
                if (Math.abs(n - expected) <= tol + 1e-9) AutoMark.of(full) else zero
            }
            QuestionType.FILL_BLANK -> {
                val blanks = (key.answer?.get("blanks") as? List<*>).orEmpty()
                if (blanks.isEmpty()) return zero
                val given = response["blanks"] as? List<*> ?: return zero
                val right = blanks.indices.count { i -> AnswerText.matchesAny(given.getOrNull(i) as? String, blanks[i] as? List<*> ?: emptyList<String>()) }
                AutoMark.of(share(full, right, blanks.size))
            }
            QuestionType.MATCHING -> {
                if (key.sequence.isEmpty()) return zero
                val pairs = response["pairs"] as? Map<*, *> ?: return zero
                val right = key.sequence.indices.count { left -> pairs[left.toString()]?.toString()?.toIntOrNull() == key.sequence[left] }
                AutoMark.of(share(full, right, key.sequence.size))
            }
            QuestionType.ORDERING -> {
                val order = (response["order"] as? List<*>)?.map { it?.toString()?.toIntOrNull() } ?: return zero
                if (order == key.sequence) AutoMark.of(full) else zero
            }
            QuestionType.SHORT_ANSWER -> {
                val text = (response["text"] as? String)?.trim().orEmpty()
                if (text.isEmpty()) return zero
                val accepted = (key.answer?.get("accepted") as? List<*>).orEmpty()
                when {
                    accepted.isEmpty() -> AutoMark.MANUAL
                    AnswerText.matchesAny(text, accepted) -> AutoMark.of(full)
                    // A teacher can still award marks for an unlisted spelling through the essay-grade endpoint.
                    else -> zero
                }
            }
            QuestionType.ESSAY -> {
                val text = (response["text"] as? String)?.trim().orEmpty()
                val files = (response["fileIds"] as? List<*>).orEmpty()
                if (text.isEmpty() && files.isEmpty()) zero else AutoMark.MANUAL
            }
        }
    }

    private fun share(full: BigDecimal, right: Int, of: Int): BigDecimal =
        if (right == of) full else full.multiply(BigDecimal(right)).divide(BigDecimal(of), 2, RoundingMode.HALF_UP)
}
