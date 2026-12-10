package app.taallam.grading.internal

import app.taallam.kernel.LocalizedText
import java.math.BigDecimal
import java.math.MathContext
import java.math.RoundingMode
import java.time.LocalDate
import java.util.UUID

enum class ScaleKind { PERCENT, LETTER, GPA, PASS_FAIL }
enum class Rounding(val mode: RoundingMode) { HALF_UP(RoundingMode.HALF_UP), HALF_EVEN(RoundingMode.HALF_EVEN), FLOOR(RoundingMode.FLOOR), CEILING(RoundingMode.CEILING) }
enum class RankMethod { DENSE, COMPETITION, NONE }
enum class AbsentPolicy { ZERO, EXCLUDE, MAKEUP_REQUIRED }
enum class ExcusedPolicy { EXCLUDE, ZERO }
enum class Aggregation { AVERAGE, SUM, BEST_OF_N, DROP_LOWEST_N, LATEST }
enum class SpecialMark { ABS, EXC, CHEAT }
enum class CategoryKey { CLASSWORK, HOMEWORK, QUIZ, MONTHLY, MIDTERM, FINAL, BEHAVIOR, ATTENDANCE, PROJECT, CUSTOM }

data class SchemeCategory(val key: CategoryKey, val name: LocalizedText, val weight: BigDecimal, val aggregation: Aggregation, val n: Int? = null)

data class ScaleBand(val minPct: BigDecimal, val maxPct: BigDecimal, val letter: String? = null, val gpaPoints: BigDecimal? = null, val label: LocalizedText? = null)

/** The parts of a grading scheme the calculation needs (R16.1, R16.2). */
data class SchemeRules(
    val scaleKind: ScaleKind = ScaleKind.PERCENT,
    val passThreshold: BigDecimal = BigDecimal(50),
    val rounding: Rounding = Rounding.HALF_UP,
    val decimals: Int = 2,
    val rankMethod: RankMethod = RankMethod.COMPETITION,
    val absentPolicy: AbsentPolicy = AbsentPolicy.ZERO,
    val excusedPolicy: ExcusedPolicy = ExcusedPolicy.EXCLUDE,
    val categories: List<SchemeCategory>,
    val bands: List<ScaleBand> = emptyList(),
)

data class CalcAssessment(val id: UUID, val category: CategoryKey, val maxMarks: BigDecimal, val heldOn: LocalDate? = null)

data class CalcMark(val assessmentId: UUID, val studentId: UUID, val value: BigDecimal?, val special: SpecialMark? = null)

enum class ResultStatus { COMPLETE, INCOMPLETE, NO_MARKS }

data class CategoryPart(val key: CategoryKey, val percent: BigDecimal, val weight: BigDecimal)

data class StudentResult(
    val studentId: UUID,
    val status: ResultStatus,
    val percent: BigDecimal?,
    val earned: BigDecimal,
    val possible: BigDecimal,
    val letter: String?,
    val gpa: BigDecimal?,
    val passed: Boolean?,
    val rank: Int?,
    val breakdown: List<CategoryPart>,
)

data class GroupResult(val results: List<StudentResult>, val classAverage: BigDecimal?, val classSize: Int) {
    fun of(studentId: UUID): StudentResult = results.first { it.studentId == studentId }
}

/**
 * The grade calculation (A16.1): a pure function of a scheme, the assessments of a period and the marks of a group of
 * students (a class in one subject). Results are deterministic and do not depend on the order of the inputs except
 * where stated (LATEST breaks ties by input order).
 *
 * For each student and category:
 * 1. Each assessment of the category gives an item: a mark's value over the assessment's maximum. Marks not entered are
 *    left out. `ABS` follows the absent policy (zero, left out, or the result is INCOMPLETE until a make-up is marked),
 *    `EXC` follows the excused policy (left out or zero), `CHEAT` is always zero.
 * 2. The items are combined by the category's aggregation: the average of percentages, the sum of marks over the sum
 *    of maxima, the best N, all but the lowest N (at least one is always kept), or the latest by date.
 * 3. Categories with no items are dropped and the remaining weights scaled to 100 %, so a term without a project is not
 *    penalised.
 *
 * The percentage is rounded once, at the end, to the scheme's decimals and rounding mode; the letter, GPA points, pass
 * flag, class average and ranks are derived from that rounded value, so what is shown is what is ranked. Ranks use the
 * students with a complete result: DENSE gives 1, 2, 2, 3 and COMPETITION 1, 2, 2, 4.
 */
object GradeCalculator {
    private val MC = MathContext(20, RoundingMode.HALF_EVEN)
    private val HUNDRED = BigDecimal(100)

    fun compute(rules: SchemeRules, assessments: List<CalcAssessment>, marks: List<CalcMark>, students: Collection<UUID>): GroupResult {
        val byCategory = assessments.groupBy { it.category }
        val markOf = marks.associateBy { it.assessmentId to it.studentId }
        val raw = students.distinct().map { st -> student(rules, byCategory, markOf, st) }
        val complete = raw.filter { it.status == ResultStatus.COMPLETE && it.percent != null }
        val ranks = ranks(rules.rankMethod, complete.associate { it.studentId to it.percent!! })
        val avg = if (complete.isEmpty()) null else complete.fold(BigDecimal.ZERO) { a, r -> a + r.percent!! }.divide(BigDecimal(complete.size), MC).let { round(rules, it) }
        return GroupResult(raw.map { it.copy(rank = ranks[it.studentId]) }, avg, complete.size)
    }

    private data class Item(val pct: BigDecimal, val earned: BigDecimal, val possible: BigDecimal, val heldOn: LocalDate?, val order: Int)

    private fun student(
        rules: SchemeRules, byCategory: Map<CategoryKey, List<CalcAssessment>>, markOf: Map<Pair<UUID, UUID>, CalcMark>, st: UUID,
    ): StudentResult {
        var incomplete = false
        var earned = BigDecimal.ZERO
        var possible = BigDecimal.ZERO
        val parts = ArrayList<Pair<SchemeCategory, BigDecimal>>()
        for (cat in rules.categories) {
            val items = ArrayList<Item>()
            byCategory[cat.key].orEmpty().forEachIndexed { i, a ->
                val m = markOf[a.id to st] ?: return@forEachIndexed
                val earnedHere: BigDecimal? = when (m.special) {
                    SpecialMark.CHEAT -> BigDecimal.ZERO
                    SpecialMark.ABS -> when (rules.absentPolicy) {
                        AbsentPolicy.ZERO -> BigDecimal.ZERO
                        AbsentPolicy.EXCLUDE -> null
                        AbsentPolicy.MAKEUP_REQUIRED -> { incomplete = true; null }
                    }
                    SpecialMark.EXC -> if (rules.excusedPolicy == ExcusedPolicy.ZERO) BigDecimal.ZERO else null
                    null -> m.value?.min(a.maxMarks)?.max(BigDecimal.ZERO)
                }
                if (earnedHere != null && a.maxMarks.signum() > 0) items += Item(earnedHere.divide(a.maxMarks, MC), earnedHere, a.maxMarks, a.heldOn, i)
            }
            if (items.isEmpty()) continue
            val counted: List<Item> = when (cat.aggregation) {
                Aggregation.AVERAGE, Aggregation.SUM -> items
                Aggregation.BEST_OF_N -> items.sortedWith(compareByDescending<Item> { it.pct }.thenBy { it.order }).take((cat.n ?: 1).coerceAtLeast(1))
                Aggregation.DROP_LOWEST_N -> {
                    val drop = (cat.n ?: 1).coerceAtLeast(0).coerceAtMost(items.size - 1)
                    items.sortedWith(compareBy<Item> { it.pct }.thenBy { it.order }).drop(drop)
                }
                Aggregation.LATEST -> listOf(items.sortedWith(compareBy<Item, LocalDate?>(nullsFirst<LocalDate>()) { it.heldOn }.thenBy { it.order }).last())
            }
            val pct = if (cat.aggregation == Aggregation.SUM) {
                counted.fold(BigDecimal.ZERO) { s, it -> s + it.earned }.divide(counted.fold(BigDecimal.ZERO) { s, it -> s + it.possible }, MC)
            } else {
                counted.fold(BigDecimal.ZERO) { s, it -> s + it.pct }.divide(BigDecimal(counted.size), MC)
            }
            counted.forEach { earned += it.earned; possible += it.possible }
            parts += cat to pct
        }
        val weighted = parts.filter { it.first.weight.signum() > 0 }
        val totalWeight = weighted.fold(BigDecimal.ZERO) { s, p -> s + p.first.weight }
        val breakdown = parts.map { (c, p) -> CategoryPart(c.key, round(rules, p * HUNDRED), c.weight) }
        if (incomplete) return StudentResult(st, ResultStatus.INCOMPLETE, null, earned, possible, null, null, null, null, breakdown)
        if (totalWeight.signum() == 0) return StudentResult(st, ResultStatus.NO_MARKS, null, earned, possible, null, null, null, null, breakdown)
        val percent = round(rules, weighted.fold(BigDecimal.ZERO) { s, (c, p) -> s + c.weight * p }.divide(totalWeight, MC) * HUNDRED)
        val band = band(rules.bands, percent)
        val passed = percent >= rules.passThreshold
        val letter = if (rules.scaleKind == ScaleKind.LETTER || rules.scaleKind == ScaleKind.GPA) band?.letter else null
        val gpa = if (rules.scaleKind == ScaleKind.GPA) band?.gpaPoints else null
        return StudentResult(st, ResultStatus.COMPLETE, percent, earned, possible, letter, gpa, passed, null, breakdown)
    }

    fun round(rules: SchemeRules, v: BigDecimal): BigDecimal = v.setScale(rules.decimals.coerceIn(0, 4), rules.rounding.mode)

    /** The band containing [p]; with gaps between bands (85–100, 75–84.99), the highest band starting at or below [p]. */
    fun band(bands: List<ScaleBand>, p: BigDecimal): ScaleBand? {
        val sorted = bands.sortedByDescending { it.minPct }
        return sorted.firstOrNull { p >= it.minPct && p <= it.maxPct } ?: sorted.firstOrNull { p >= it.minPct }
    }

    fun ranks(method: RankMethod, percents: Map<UUID, BigDecimal>): Map<UUID, Int> {
        if (method == RankMethod.NONE || percents.isEmpty()) return emptyMap()
        val sorted = percents.entries.sortedByDescending { it.value }
        val out = HashMap<UUID, Int>()
        var dense = 0
        var previous: BigDecimal? = null
        var previousRank = 0
        sorted.forEachIndexed { i, e ->
            val same = previous != null && e.value.compareTo(previous) == 0
            if (!same) dense++
            val rank = when (method) {
                RankMethod.DENSE -> dense
                else -> if (same) previousRank else i + 1
            }
            out[e.key] = rank
            previous = e.value
            previousRank = rank
        }
        return out
    }
}
