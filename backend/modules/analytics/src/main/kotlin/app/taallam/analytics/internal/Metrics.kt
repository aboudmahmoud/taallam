package app.taallam.analytics.internal

import java.math.BigDecimal
import java.math.RoundingMode
import kotlin.math.max
import kotlin.math.roundToInt

/** Pure analytics arithmetic, kept apart from storage so each rule is tested on its own (AT-9.1, AT-9.2). */
object Metrics {
    /** Pass mark used for pass rates and the failing-subject rule, in percent. */
    const val PASS_PERCENT = 50.0

    /** One counted mark: [earned] of [possible]. ABS and CHEAT count as zero; EXC and unmarked rows are not counted at all. */
    data class Counted(val earned: BigDecimal, val possible: BigDecimal)

    /** Σ earned / Σ possible in percent, rounded half up to two decimals (as PostgreSQL `round`, so SQL aggregates agree); null when nothing is counted. */
    fun percent(marks: Collection<Counted>): Double? {
        val possible = marks.fold(BigDecimal.ZERO) { a, m -> a + m.possible }
        if (possible.signum() == 0) return null
        val earned = marks.fold(BigDecimal.ZERO) { a, m -> a + m.earned }
        return earned.multiply(BigDecimal(100)).divide(possible, 2, RoundingMode.HALF_UP).toDouble()
    }

    fun round2(v: Double): Double = BigDecimal.valueOf(v).setScale(2, RoundingMode.HALF_UP).toDouble()

    fun mean(values: Collection<Double>): Double? = if (values.isEmpty()) null else round2(values.sum() / values.size)

    /** UP or DOWN when the latest point is more than 2 points above or below the mean of the earlier ones. */
    fun direction(points: List<Double>): String {
        if (points.size < 2) return "FLAT"
        val before = points.dropLast(1).average()
        val diff = points.last() - before
        return when {
            diff > 2.0 -> "UP"
            diff < -2.0 -> "DOWN"
            else -> "FLAT"
        }
    }

    /** Ten buckets of ten points: "0-9" … "80-89", "90-100". */
    fun distribution(percents: Collection<Double>): List<Pair<String, Int>> {
        val counts = IntArray(10)
        percents.forEach { p -> counts[(p / 10).toInt().coerceIn(0, 9)]++ }
        return (0 until 10).map { i -> (if (i == 9) "90-100" else "${i * 10}-${i * 10 + 9}") to counts[i] }
    }

    // ── mastery

    fun classification(percent: Double?, items: Int): String = when {
        percent == null || items < 3 -> "INSUFFICIENT_DATA"
        percent >= 75.0 -> "STRENGTH"
        percent < 50.0 -> "WEAKNESS"
        else -> "ADEQUATE"
    }

    // ── item analysis (R29.1)

    /** One student's result on one question: the share of its marks earned (0..1), and what they chose. */
    data class ItemResponse(val attemptId: Any, val score: Double, val answered: Boolean, val chosen: List<Int>)

    data class ItemStats(val n: Int, val p: Double, val d: Double, val optionCounts: Map<String, Int>, val flag: String)

    /**
     * Difficulty index p = mean score on the item over all n students; discrimination D = p(upper group) − p(lower
     * group), the groups being the top and bottom 27 % of students by total score (Kelley), at least one student each.
     * [totals] holds each attempt's total score; ties at the cut are broken by attempt order, as given.
     */
    fun itemAnalysis(responses: List<ItemResponse>, totals: Map<Any, Double>): ItemStats {
        val n = responses.size
        if (n == 0) return ItemStats(0, 0.0, 0.0, emptyMap(), "OK")
        val p = responses.sumOf { it.score } / n
        val ranked = responses.sortedByDescending { totals[it.attemptId] ?: 0.0 }
        val g = max(1, (0.27 * n).roundToInt())
        val upper = ranked.take(g).sumOf { it.score } / g
        val lower = ranked.takeLast(g).sumOf { it.score } / g
        val d = upper - lower
        val options = LinkedHashMap<String, Int>()
        responses.forEach { r ->
            if (!r.answered || r.chosen.isEmpty()) options.merge("blank", 1, Int::plus)
            else r.chosen.forEach { c -> options.merge(c.toString(), 1, Int::plus) }
        }
        val flag = when {
            d < 0 -> "NEGATIVE_DISCRIMINATION"
            p > 0.90 -> "TOO_EASY"
            p < 0.20 -> "TOO_HARD"
            d < 0.20 -> "LOW_DISCRIMINATION"
            else -> "OK"
        }
        return ItemStats(n, round4(p), round4(d), options, flag)
    }

    private fun round4(v: Double) = BigDecimal.valueOf(v).setScale(4, RoundingMode.HALF_EVEN).toDouble()

    // ── engagement (R27.1)

    /** What there was to take part in, and how much of it the student did. */
    data class Share(val done: Int, val total: Int) {
        /** In percent; null where there was nothing to measure. */
        val rate: Double? get() = if (total == 0) null else round2(100.0 * done / total)

        companion object {
            fun of(flags: Collection<Boolean>) = Share(flags.count { it }, flags.size)
        }
    }

    /** Component rates in percent (R27.1); null where there was nothing to measure. */
    data class Engagement(val attendance: Double?, val homework: Double?, val exams: Double?, val contentViews: Double?, val appUsage: Double?) {
        /** Weighted mean of the components there is data for; null with none. */
        val score: Double? get() {
            val parts = listOf(attendance, homework, exams, contentViews, appUsage).zip(ENGAGEMENT_WEIGHTS).filter { it.first != null }
            if (parts.isEmpty()) return null
            return round2(parts.sumOf { it.first!! * it.second } / parts.sumOf { it.second })
        }
    }

    /** Weights of attendance, homework, exams, content views and app usage. */
    val ENGAGEMENT_WEIGHTS = listOf(32.0, 24.0, 24.0, 12.0, 8.0)

    // ── teacher evaluation (R28.1)

    /** Results trend: +20 points or more → 100, −20 or less → 0, no change → 50. */
    fun trendScore(deltaPoints: Double): Double = round2((50.0 + 2.5 * deltaPoints).coerceIn(0.0, 100.0))

    /** Grading turnaround: within 3 days → 100, falling linearly to 0 at 14 days. */
    fun turnaroundScore(hours: Double): Double = round2(when {
        hours <= 72.0 -> 100.0
        hours >= 336.0 -> 0.0
        else -> 100.0 * (336.0 - hours) / (336.0 - 72.0)
    })

    /** A mean on a 1–5 scale as 0–100. */
    fun scaleScore(mean: Double): Double = round2(((mean - 1.0) / 4.0 * 100.0).coerceIn(0.0, 100.0))

    /** Punctuality: present days count fully, late days half, absences not at all (leave days are not counted). */
    fun punctualityScore(present: Int, late: Int, absent: Int): Double? {
        val days = present + late + absent
        return if (days == 0) null else round2(100.0 * (present + 0.5 * late) / days)
    }

    /** Weighted mean of the components with a score; the weights of missing ones drop out. */
    fun composite(scores: Map<String, Double?>, weights: Map<String, Double>): Double? {
        val parts = scores.filterValues { it != null }.mapNotNull { (k, v) -> weights[k]?.takeIf { it > 0 }?.let { w -> v!! to w } }
        if (parts.isEmpty()) return null
        return round2(parts.sumOf { it.first * it.second } / parts.sumOf { it.second })
    }
}
