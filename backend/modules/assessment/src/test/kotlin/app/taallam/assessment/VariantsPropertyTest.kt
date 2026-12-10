package app.taallam.assessment

import app.taallam.assessment.internal.QuestionType
import app.taallam.assessment.internal.SplitMix64
import app.taallam.assessment.internal.VariantInput
import app.taallam.assessment.internal.Variants
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.math.BigDecimal
import java.util.UUID

/** AT-6.1 (property part): over 1,000 seeds, every variant's answer key matches its own permutation. */
class VariantsPropertyTest {
    private val sectionA = UUID.randomUUID()
    private val sectionB = UUID.randomUUID()

    /** A 20-question exam: 12 single choice (one with a fixed last option), 2 multiple choice, 2 matching, 2 ordering, 2 numeric. */
    private fun exam(seed: Long): List<VariantInput> {
        val rng = SplitMix64(seed xor 0x5DEECE66DL)
        val list = ArrayList<VariantInput>()
        repeat(12) { i ->
            val n = 3 + rng.nextInt(4)
            list += VariantInput(UUID.randomUUID(), sectionA, QuestionType.SINGLE_CHOICE, BigDecimal.ONE, n,
                fixedOptions = if (i == 0) setOf(n - 1) else emptySet(), correctOptions = setOf(rng.nextInt(n)))
        }
        repeat(2) {
            list += VariantInput(UUID.randomUUID(), sectionA, QuestionType.MULTIPLE_CHOICE, BigDecimal(2), 5, correctOptions = setOf(0, 3))
        }
        repeat(2) { list += VariantInput(UUID.randomUUID(), sectionB, QuestionType.MATCHING, BigDecimal(4), itemCount = 4) }
        repeat(2) { list += VariantInput(UUID.randomUUID(), sectionB, QuestionType.ORDERING, BigDecimal(3), itemCount = 5) }
        repeat(2) { list += VariantInput(UUID.randomUUID(), sectionB, QuestionType.NUMERIC, BigDecimal(2), answer = mapOf("value" to 4)) }
        return list
    }

    @Test
    fun `every variant key matches its permutation for 1000 seeds`() {
        repeat(1000) { s ->
            val seed = SplitMix64(s.toLong()).next()
            val input = exam(seed)
            val byId = input.associateBy { it.examQuestionId }
            val variants = Variants.generate(seed, 3, input, shuffleQuestions = true, shuffleOptions = true)
            assertThat(variants.map { it.label }).containsExactly("A", "B", "C")
            variants.forEach { v ->
                // Every question exactly once, numbered 1..n, and sections keep their order.
                assertThat(v.questions.map { it.examQuestionId }).containsExactlyInAnyOrderElementsOf(input.map { it.examQuestionId })
                assertThat(v.questions.map { it.number }).isEqualTo((1..input.size).toList())
                assertThat(v.questions.map { byId.getValue(it.examQuestionId).sectionId }).isEqualTo(input.map { it.sectionId })
                v.questions.zip(v.key).forEach { (q, k) ->
                    val src = byId.getValue(q.examQuestionId)
                    assertThat(k.examQuestionId).isEqualTo(q.examQuestionId)
                    assertThat(k.number).isEqualTo(q.number)
                    when (src.type) {
                        QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE -> {
                            assertThat(q.options.sorted()).isEqualTo((0 until src.optionCount).toList())
                            // The printed letters in the key are exactly the printed positions of the author's correct options.
                            assertThat(k.correct.map { q.options[it] }.toSet()).isEqualTo(src.correctOptions)
                            src.fixedOptions.forEach { f -> assertThat(q.options[f]).isEqualTo(f) }
                        }
                        QuestionType.MATCHING -> {
                            assertThat(q.items.sorted()).isEqualTo((0 until src.itemCount).toList())
                            // Left item i's answer letter points at the printed right item that is i's pair.
                            k.sequence.forEachIndexed { left, printed -> assertThat(q.items[printed]).isEqualTo(left) }
                        }
                        QuestionType.ORDERING -> {
                            assertThat(q.items.sorted()).isEqualTo((0 until src.itemCount).toList())
                            assertThat(k.sequence.map { q.items[it] }).isEqualTo((0 until src.itemCount).toList())
                            assertThat(q.items).isNotEqualTo((0 until src.itemCount).toList())
                        }
                        else -> assertThat(k.answer).isEqualTo(src.answer)
                    }
                }
            }
            // Variant A keeps the author's question and option order.
            val a = variants.first()
            assertThat(a.questions.map { it.examQuestionId }).isEqualTo(input.map { it.examQuestionId })
            a.questions.filter { it.options.isNotEmpty() }.forEach { assertThat(it.options).isEqualTo(it.options.sorted()) }
            // Rebuilding from the stored seed gives the same variant.
            assertThat(Variants.build("B", variants[1].seed, input, true, true)).isEqualTo(variants[1])
        }
    }

    @Test
    fun `variants differ from each other and shuffling can be turned off`() {
        val input = exam(42)
        val v = Variants.generate(42, 3, input, shuffleQuestions = true, shuffleOptions = true)
        assertThat(v[1].questions.map { it.examQuestionId }).isNotEqualTo(v[0].questions.map { it.examQuestionId })
        assertThat(v[2].questions.map { it.examQuestionId }).isNotEqualTo(v[1].questions.map { it.examQuestionId })
        val fixed = Variants.generate(42, 3, input, shuffleQuestions = false, shuffleOptions = false)
        fixed.forEach { f ->
            assertThat(f.questions.map { it.examQuestionId }).isEqualTo(input.map { it.examQuestionId })
            f.questions.filter { it.options.isNotEmpty() }.forEach { assertThat(it.options).isEqualTo(it.options.sorted()) }
        }
    }

    @Test
    fun `splitmix64 matches the reference sequence`() {
        // Reference values for seed 1234567 from the published SplitMix64 algorithm (the third is 9817491932198370423 unsigned).
        val r = SplitMix64(1234567)
        assertThat(listOf(r.next(), r.next(), r.next())).containsExactly(6457827717110365317L, 3203168211198807973L, -8629252141511181193L)
    }
}
