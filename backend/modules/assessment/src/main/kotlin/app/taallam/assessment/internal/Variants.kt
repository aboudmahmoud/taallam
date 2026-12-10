package app.taallam.assessment.internal

import java.util.UUID

/**
 * SplitMix64 (Steele, Lea & Flood 2014): small, fast and fully specified, so a variant can be rebuilt from its seed on
 * any server or client and give the same order (R12.3). Not for secrets.
 */
class SplitMix64(seed: Long) {
    private var state = seed

    fun next(): Long {
        state += -0x61c8864680b583ebL // 0x9E3779B97F4A7C15
        var z = state
        z = (z xor (z ushr 30)) * -0x40a7b892e31b1a47L // 0xBF58476D1CE4E5B9
        z = (z xor (z ushr 27)) * -0x6b2fb644ecceee15L // 0x94D049BB133111EB
        return z xor (z ushr 31)
    }

    /** Uniform in [0, bound) by rejection, so shuffles carry no modulo bias. */
    fun nextInt(bound: Int): Int {
        require(bound > 0)
        val limit = Long.MAX_VALUE - (Long.MAX_VALUE % bound)
        while (true) {
            val r = next() ushr 1
            if (r < limit) return (r % bound).toInt()
        }
    }

    /** Fisher–Yates; returns a new list. */
    fun <T> shuffled(items: List<T>): List<T> {
        val out = items.toMutableList()
        for (i in out.size - 1 downTo 1) {
            val j = nextInt(i + 1)
            val t = out[i]; out[i] = out[j]; out[j] = t
        }
        return out
    }
}

/** What variant generation needs of one exam question, in the order the author built the exam. */
data class VariantInput(
    val examQuestionId: UUID,
    val sectionId: UUID,
    val type: QuestionType,
    val marks: java.math.BigDecimal,
    /** Option count for choice questions, with the indexes that must keep their place ("all of the above"). */
    val optionCount: Int = 0,
    val fixedOptions: Set<Int> = emptySet(),
    val correctOptions: Set<Int> = emptySet(),
    /** Matching pairs or ordering items (shown shuffled on every variant). */
    val itemCount: Int = 0,
    val answer: Map<String, Any?>? = null,
)

/**
 * One question as printed on a variant: its number, and permutations as lists of ORIGINAL indexes in printed order
 * (`options[2] == 0` means the third printed option is the author's first).
 */
data class VariantQuestion(
    val examQuestionId: UUID,
    val number: Int,
    val options: List<Int> = emptyList(),
    val items: List<Int> = emptyList(),
)

/** The key of one printed question: printed option indexes that are correct, or the type's answer. */
data class KeyEntry(
    val number: Int,
    val examQuestionId: UUID,
    val type: QuestionType,
    val marks: java.math.BigDecimal,
    val correct: List<Int> = emptyList(),
    /** MATCHING: for printed left item i, the printed letter index of its match. ORDERING: printed item indexes in the right order. */
    val sequence: List<Int> = emptyList(),
    val answer: Map<String, Any?>? = null,
)

data class GeneratedVariant(val label: String, val seed: Long, val questions: List<VariantQuestion>, val key: List<KeyEntry>)

/**
 * Builds variants A, B, C… (R12.3). Variant A keeps the author's order of questions and options; the others shuffle
 * questions within each section (sections keep their order) and the options of choice questions, except fixed ones.
 * Matching answers and ordering items are shuffled on every variant, A included, since printing them in the answer
 * order would give the answer away. Each variant's seed is derived from the exam seed and its label.
 */
object Variants {
    val LABELS = listOf("A", "B", "C", "D", "E", "F")

    fun seedOf(examSeed: Long, label: String): Long = SplitMix64(examSeed xor (LABELS.indexOf(label).toLong() + 1) * 0x2545F4914F6CDD1DL).next()

    fun generate(examSeed: Long, count: Int, input: List<VariantInput>, shuffleQuestions: Boolean, shuffleOptions: Boolean): List<GeneratedVariant> {
        require(count in 1..LABELS.size)
        return LABELS.take(count).map { label -> build(label, seedOf(examSeed, label), input, shuffleQuestions, shuffleOptions) }
    }

    fun build(label: String, seed: Long, input: List<VariantInput>, shuffleQuestions: Boolean, shuffleOptions: Boolean): GeneratedVariant {
        val rng = SplitMix64(seed)
        val original = label == LABELS.first()
        val bySection = input.groupBy { it.sectionId }
        val ordered = bySection.values.flatMap { qs -> if (!original && shuffleQuestions) rng.shuffled(qs) else qs }
        val questions = ArrayList<VariantQuestion>(ordered.size)
        val key = ArrayList<KeyEntry>(ordered.size)
        ordered.forEachIndexed { i, q ->
            val number = i + 1
            when (q.type) {
                QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE -> {
                    val perm = if (!original && shuffleOptions) shuffleExcept(rng, q.optionCount, q.fixedOptions) else (0 until q.optionCount).toList()
                    questions += VariantQuestion(q.examQuestionId, number, options = perm)
                    key += KeyEntry(number, q.examQuestionId, q.type, q.marks, correct = perm.indices.filter { perm[it] in q.correctOptions })
                }
                QuestionType.MATCHING -> {
                    // Left items keep their order; the right column is printed in [perm] order.
                    val perm = rng.shuffled((0 until q.itemCount).toList())
                    questions += VariantQuestion(q.examQuestionId, number, items = perm)
                    key += KeyEntry(number, q.examQuestionId, q.type, q.marks, sequence = (0 until q.itemCount).map { left -> perm.indexOf(left) })
                }
                QuestionType.ORDERING -> {
                    val perm = shuffleNotIdentity(rng, q.itemCount)
                    questions += VariantQuestion(q.examQuestionId, number, items = perm)
                    key += KeyEntry(number, q.examQuestionId, q.type, q.marks, sequence = (0 until q.itemCount).map { correct -> perm.indexOf(correct) })
                }
                else -> {
                    questions += VariantQuestion(q.examQuestionId, number)
                    key += KeyEntry(number, q.examQuestionId, q.type, q.marks, answer = q.answer)
                }
            }
        }
        return GeneratedVariant(label, seed, questions, key)
    }

    private fun shuffleExcept(rng: SplitMix64, n: Int, fixed: Set<Int>): List<Int> {
        val movable = (0 until n).filter { it !in fixed }
        val shuffled = rng.shuffled(movable).iterator()
        return (0 until n).map { if (it in fixed) it else shuffled.next() }
    }

    /** A shuffle that does not print the items already in the right order (when there are at least two). */
    private fun shuffleNotIdentity(rng: SplitMix64, n: Int): List<Int> {
        val identity = (0 until n).toList()
        if (n < 2) return identity
        repeat(8) { rng.shuffled(identity).let { if (it != identity) return it } }
        return identity.drop(1) + identity.first()
    }
}
