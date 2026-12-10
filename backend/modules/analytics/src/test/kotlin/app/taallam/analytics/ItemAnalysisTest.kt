package app.taallam.analytics

import app.taallam.analytics.internal.Metrics
import app.taallam.analytics.internal.Metrics.ItemResponse
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.within
import org.junit.jupiter.api.Test
import java.math.BigDecimal

/**
 * AT-9.2: item analysis on a worked example. Ten students sit a test; their totals rank them 1..10. With n = 10 the
 * Kelley groups are round(0.27 × 10) = 3 students each: upper = students 1–3, lower = students 8–10.
 */
class ItemAnalysisTest {
    private val totals: Map<Any, Double> = (1..10).associate { it as Any to (11 - it) / 10.0 } // student 1 best

    private fun item(correct: Set<Int>, chosenWrong: Int = 2) = (1..10).map { s ->
        ItemResponse(s, if (s in correct) 1.0 else 0.0, true, listOf(if (s in correct) 0 else chosenWrong))
    }

    @Test
    fun `a good item - p and D by hand`() {
        // Correct: 1,2,3,4,5,6,8 → p = 7/10 = 0.7; upper 3/3 = 1.0; lower (8,9,10) 1/3 → D = 0.6667.
        val r = Metrics.itemAnalysis(item(setOf(1, 2, 3, 4, 5, 6, 8)), totals)
        assertThat(r.n).isEqualTo(10)
        assertThat(r.p).isCloseTo(0.7, within(0.0001))
        assertThat(r.d).isCloseTo(0.6667, within(0.0001))
        assertThat(r.optionCounts).containsEntry("0", 7).containsEntry("2", 3)
        assertThat(r.flag).isEqualTo("OK")
    }

    @Test
    fun `an item the weak students get right and the strong ones miss discriminates negatively`() {
        // Correct: 6..10 → p = 0.5; upper 0/3, lower 3/3 → D = -1.
        val r = Metrics.itemAnalysis(item(setOf(6, 7, 8, 9, 10)), totals)
        assertThat(r.p).isCloseTo(0.5, within(0.0001))
        assertThat(r.d).isCloseTo(-1.0, within(0.0001))
        assertThat(r.flag).isEqualTo("NEGATIVE_DISCRIMINATION")
    }

    @Test
    fun `too easy, too hard and weakly discriminating items are flagged`() {
        assertThat(Metrics.itemAnalysis(item((1..10).toSet()), totals).flag).isEqualTo("TOO_EASY")          // p = 1.0, D = 0
        assertThat(Metrics.itemAnalysis(item(setOf(1)), totals).let { it.p to it.flag }).isEqualTo(0.1 to "TOO_HARD")
        // Correct: 1, 4, 5, 6, 7, 10 → p = 0.6; upper 1/3, lower 1/3 → D = 0 → low discrimination.
        val flat = Metrics.itemAnalysis(item(setOf(1, 4, 5, 6, 7, 10)), totals)
        assertThat(flat.d).isCloseTo(0.0, within(0.0001))
        assertThat(flat.flag).isEqualTo("LOW_DISCRIMINATION")
    }

    @Test
    fun `partial credit and blanks`() {
        val responses = listOf(
            ItemResponse("a", 0.5, true, listOf(1, 3)),
            ItemResponse("b", 0.0, false, emptyList()),
            ItemResponse("c", 1.0, true, listOf(1)),
        )
        val r = Metrics.itemAnalysis(responses, mapOf("a" to 0.6, "b" to 0.2, "c" to 0.9))
        assertThat(r.p).isCloseTo(0.5, within(0.0001))          // (0.5 + 0 + 1) / 3
        assertThat(r.d).isCloseTo(1.0, within(0.0001))          // groups of 1: c (1.0) − b (0.0)
        assertThat(r.optionCounts).isEqualTo(mapOf("1" to 2, "3" to 1, "blank" to 1))
    }

    @Test
    fun `level arithmetic - absences count zero, excused marks are left out`() {
        val counted = listOf(Metrics.Counted(BigDecimal("6"), BigDecimal("10")), Metrics.Counted(BigDecimal.ZERO, BigDecimal("10")))
        assertThat(Metrics.percent(counted)).isEqualTo(30.0)
        assertThat(Metrics.percent(emptyList())).isNull()
        assertThat(Metrics.direction(listOf(46.67, 70.0))).isEqualTo("UP")
        assertThat(Metrics.composite(mapOf("a" to 80.0, "b" to null, "c" to 40.0), mapOf("a" to 30.0, "b" to 50.0, "c" to 10.0))).isEqualTo(70.0)
        assertThat(Metrics.turnaroundScore(72.0)).isEqualTo(100.0)
        assertThat(Metrics.turnaroundScore(204.0)).isEqualTo(50.0)
        assertThat(Metrics.punctualityScore(18, 2, 0)).isEqualTo(95.0)
    }
}
