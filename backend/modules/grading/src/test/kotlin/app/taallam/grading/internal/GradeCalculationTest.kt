package app.taallam.grading.internal

import app.taallam.kernel.LocalizedText
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.DynamicTest
import org.junit.jupiter.api.Test
import org.junit.jupiter.api.TestFactory
import java.math.BigDecimal
import java.time.LocalDate
import java.util.UUID

/**
 * AT-7.1: table-driven cases for the grade calculation (weights, best-of-N, drop lowest, latest, absent and excused
 * policies, rounding, scales and ranks). Every expected value is worked out by hand in the case's name or comment.
 */
class GradeCalculationTest {
    private val s1 = UUID.fromString("00000000-0000-0000-0000-000000000001")
    private val s2 = UUID.fromString("00000000-0000-0000-0000-000000000002")
    private val s3 = UUID.fromString("00000000-0000-0000-0000-000000000003")
    private val s4 = UUID.fromString("00000000-0000-0000-0000-000000000004")

    private class Case(val name: String, val run: () -> Unit)

    private val cases = ArrayList<Case>()

    private fun case(name: String, run: () -> Unit) { cases += Case(name, run) }

    private fun d(v: String) = BigDecimal(v)
    private fun cat(key: CategoryKey, weight: Int, agg: Aggregation = Aggregation.AVERAGE, n: Int? = null) =
        SchemeCategory(key, LocalizedText(key.name, key.name), BigDecimal(weight), agg, n)

    private fun rules(vararg cats: SchemeCategory, decimals: Int = 2, rounding: Rounding = Rounding.HALF_UP, rank: RankMethod = RankMethod.COMPETITION,
                      absent: AbsentPolicy = AbsentPolicy.ZERO, excused: ExcusedPolicy = ExcusedPolicy.EXCLUDE, scale: ScaleKind = ScaleKind.PERCENT,
                      pass: String = "50", bands: List<ScaleBand> = emptyList()) =
        SchemeRules(scale, d(pass), rounding, decimals, rank, absent, excused, cats.toList(), bands)

    private fun a(key: CategoryKey, max: String, day: Int? = null) = CalcAssessment(UUID.randomUUID(), key, d(max), day?.let { LocalDate.of(2026, 10, it) })
    private fun m(a: CalcAssessment, s: UUID, v: String?) = CalcMark(a.id, s, v?.let(::d))
    private fun sp(a: CalcAssessment, s: UUID, special: SpecialMark) = CalcMark(a.id, s, null, special)

    /** One student, one category, the given marks (max 10 each unless stated). */
    private fun single(r: SchemeRules, key: CategoryKey, vararg values: String?): StudentResult {
        val items = values.map { a(key, "10") }
        val marks = items.zip(values).mapNotNull { (x, v) -> v?.let { m(x, s1, it) } }
        return GradeCalculator.compute(r, items, marks, listOf(s1)).of(s1)
    }

    private fun pct(r: StudentResult) = r.percent?.toPlainString()

    private val letterBands = listOf(
        ScaleBand(d("85"), d("100"), "A", d("4.0")), ScaleBand(d("75"), d("84.99"), "B", d("3.0")), ScaleBand(d("65"), d("74.99"), "C", d("2.0")),
        ScaleBand(d("50"), d("64.99"), "D", d("1.0")), ScaleBand(d("0"), d("49.99"), "F", d("0")),
    )

    init {
        // ── A. one assessment, plain percentage (max 20)
        for ((value, expected) in listOf("0" to "0.00", "20" to "100.00", "13" to "65.00", "17.5" to "87.50", "19.99" to "99.95")) {
            case("A: $value of 20 is $expected%") {
                val x = a(CategoryKey.FINAL, "20")
                val r = GradeCalculator.compute(rules(cat(CategoryKey.FINAL, 100)), listOf(x), listOf(m(x, s1, value)), listOf(s1)).of(s1)
                assertThat(pct(r)).isEqualTo(expected)
                assertThat(r.earned).isEqualByComparingTo(value)
                assertThat(r.possible).isEqualByComparingTo("20")
            }
        }

        // ── B. rounding modes and decimals
        data class R(val max: String, val value: String, val decimals: Int, val mode: Rounding, val expected: String)
        listOf(
            R("3", "1", 2, Rounding.HALF_UP, "33.33"), R("3", "1", 0, Rounding.HALF_UP, "33"), R("3", "1", 0, Rounding.CEILING, "34"),
            R("3", "1", 2, Rounding.FLOOR, "33.33"), R("3", "2", 2, Rounding.HALF_UP, "66.67"), R("3", "2", 2, Rounding.FLOOR, "66.66"),
            R("3", "2", 1, Rounding.CEILING, "66.7"), R("3", "2", 0, Rounding.HALF_EVEN, "67"), R("8", "1", 0, Rounding.HALF_EVEN, "12"),
            R("8", "1", 0, Rounding.HALF_UP, "13"), R("8", "3", 0, Rounding.HALF_EVEN, "38"), R("8", "3", 0, Rounding.FLOOR, "37"),
            R("3", "1", 4, Rounding.HALF_UP, "33.3333"),
        ).forEach { c ->
            case("B: ${c.value}/${c.max} with ${c.decimals} decimals ${c.mode} is ${c.expected}") {
                val x = a(CategoryKey.QUIZ, c.max)
                val r = GradeCalculator.compute(rules(cat(CategoryKey.QUIZ, 100), decimals = c.decimals, rounding = c.mode), listOf(x), listOf(m(x, s1, c.value)), listOf(s1)).of(s1)
                assertThat(pct(r)).isEqualTo(c.expected)
            }
        }

        // ── C. weights
        fun midFinal(midW: Int, finalW: Int, mid: String?, fin: String?, vararg extra: SchemeCategory): StudentResult {
            val mi = a(CategoryKey.MIDTERM, "100"); val fi = a(CategoryKey.FINAL, "100")
            val marks = listOfNotNull(mid?.let { m(mi, s1, it) }, fin?.let { m(fi, s1, it) })
            return GradeCalculator.compute(rules(cat(CategoryKey.MIDTERM, midW), cat(CategoryKey.FINAL, finalW), *extra), listOf(mi, fi), marks, listOf(s1)).of(s1)
        }
        case("C: 40% × 50 + 60% × 100 = 80") { assertThat(pct(midFinal(40, 60, "50", "100"))).isEqualTo("80.00") }
        case("C: 40% × 100 + 60% × 0 = 40") { assertThat(pct(midFinal(40, 60, "100", "0"))).isEqualTo("40.00") }
        case("C: a category with no assessments is dropped and weights rescale: (40×60 + 40×90) / 80 = 75") {
            assertThat(pct(midFinal(40, 40, "60", "90", cat(CategoryKey.PROJECT, 20)))).isEqualTo("75.00")
        }
        case("C: weights need not sum to 100: (1×40 + 3×80) / 4 = 70") { assertThat(pct(midFinal(1, 3, "40", "80"))).isEqualTo("70.00") }
        case("C: a zero-weight category does not count") {
            val mi = a(CategoryKey.MIDTERM, "100"); val be = a(CategoryKey.BEHAVIOR, "10")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.MIDTERM, 100), cat(CategoryKey.BEHAVIOR, 0)), listOf(mi, be), listOf(m(mi, s1, "70"), m(be, s1, "2")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("70.00")
            assertThat(r.breakdown.map { it.key to it.percent.toPlainString() }).containsExactly(CategoryKey.MIDTERM to "70.00", CategoryKey.BEHAVIOR to "20.00")
        }
        case("C: only a zero-weight category has marks → NO_MARKS") {
            val be = a(CategoryKey.BEHAVIOR, "10")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.MIDTERM, 100), cat(CategoryKey.BEHAVIOR, 0)), listOf(be), listOf(m(be, s1, "9")), listOf(s1)).of(s1)
            assertThat(r.status).isEqualTo(ResultStatus.NO_MARKS)
            assertThat(r.percent).isNull()
        }
        case("C: assessments of a category outside the scheme are ignored") {
            val mi = a(CategoryKey.MIDTERM, "100"); val hw = a(CategoryKey.HOMEWORK, "10")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.MIDTERM, 100)), listOf(mi, hw), listOf(m(mi, s1, "55"), m(hw, s1, "10")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("55.00")
        }

        // ── D. aggregations (quizzes of 10)
        case("D: AVERAGE of 5, 7, 9 = 70") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100)), CategoryKey.QUIZ, "5", "7", "9"))).isEqualTo("70.00") }
        case("D: SUM weighs by maximum: (5 + 30) / (10 + 30) = 87.5") {
            val q1 = a(CategoryKey.QUIZ, "10"); val q2 = a(CategoryKey.QUIZ, "30")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.QUIZ, 100, Aggregation.SUM)), listOf(q1, q2), listOf(m(q1, s1, "5"), m(q2, s1, "30")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("87.50")
        }
        case("D: AVERAGE of the same marks averages percentages: (50 + 100) / 2 = 75") {
            val q1 = a(CategoryKey.QUIZ, "10"); val q2 = a(CategoryKey.QUIZ, "30")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.QUIZ, 100)), listOf(q1, q2), listOf(m(q1, s1, "5"), m(q2, s1, "30")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("75.00")
        }
        case("D: BEST_OF_N 2 of 4, 9, 6 = (90 + 60) / 2 = 75; earned 15 of 20") {
            val r = single(rules(cat(CategoryKey.QUIZ, 100, Aggregation.BEST_OF_N, 2)), CategoryKey.QUIZ, "4", "9", "6")
            assertThat(pct(r)).isEqualTo("75.00")
            assertThat(r.earned).isEqualByComparingTo("15")
            assertThat(r.possible).isEqualByComparingTo("20")
        }
        case("D: BEST_OF_N 5 with only 8 and 6 = 70") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100, Aggregation.BEST_OF_N, 5)), CategoryKey.QUIZ, "8", "6"))).isEqualTo("70.00") }
        case("D: BEST_OF_N without n keeps the best one: 90") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100, Aggregation.BEST_OF_N)), CategoryKey.QUIZ, "4", "9", "6"))).isEqualTo("90.00") }
        case("D: DROP_LOWEST_N 1 of 4, 9, 6 = 75") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100, Aggregation.DROP_LOWEST_N, 1)), CategoryKey.QUIZ, "4", "9", "6"))).isEqualTo("75.00") }
        case("D: DROP_LOWEST_N 2 of 4, 9, 6 = 90") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100, Aggregation.DROP_LOWEST_N, 2)), CategoryKey.QUIZ, "4", "9", "6"))).isEqualTo("90.00") }
        case("D: DROP_LOWEST_N 3 of three keeps the best one: 90") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100, Aggregation.DROP_LOWEST_N, 3)), CategoryKey.QUIZ, "4", "9", "6"))).isEqualTo("90.00") }
        case("D: DROP_LOWEST_N never drops a single mark: 40") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100, Aggregation.DROP_LOWEST_N, 1)), CategoryKey.QUIZ, "4"))).isEqualTo("40.00") }
        case("D: LATEST takes the newest date: 90") {
            val x1 = a(CategoryKey.MONTHLY, "10", 1); val x3 = a(CategoryKey.MONTHLY, "10", 3); val x2 = a(CategoryKey.MONTHLY, "10", 2)
            val r = GradeCalculator.compute(rules(cat(CategoryKey.MONTHLY, 100, Aggregation.LATEST)), listOf(x1, x3, x2), listOf(m(x1, s1, "4"), m(x3, s1, "9"), m(x2, s1, "6")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("90.00")
        }
        case("D: LATEST prefers a dated assessment to an undated one: 30") {
            val undated = a(CategoryKey.MONTHLY, "10"); val dated = a(CategoryKey.MONTHLY, "10", 1)
            val r = GradeCalculator.compute(rules(cat(CategoryKey.MONTHLY, 100, Aggregation.LATEST)), listOf(dated, undated), listOf(m(undated, s1, "10"), m(dated, s1, "3")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("30.00")
        }
        case("D: LATEST on the same day takes the later one in the list: 80") {
            val x = a(CategoryKey.MONTHLY, "10", 5); val y = a(CategoryKey.MONTHLY, "10", 5)
            val r = GradeCalculator.compute(rules(cat(CategoryKey.MONTHLY, 100, Aggregation.LATEST)), listOf(x, y), listOf(m(x, s1, "5"), m(y, s1, "8")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("80.00")
        }
        case("D: aggregations per category, then weights: quizzes best 1 (90) × 30 + final 60 × 70 = 69") {
            val q1 = a(CategoryKey.QUIZ, "10"); val q2 = a(CategoryKey.QUIZ, "10"); val fi = a(CategoryKey.FINAL, "100")
            val r = GradeCalculator.compute(
                rules(cat(CategoryKey.QUIZ, 30, Aggregation.BEST_OF_N, 1), cat(CategoryKey.FINAL, 70)), listOf(q1, q2, fi),
                listOf(m(q1, s1, "9"), m(q2, s1, "2"), m(fi, s1, "60")), listOf(s1),
            ).of(s1)
            assertThat(pct(r)).isEqualTo("69.00")
        }

        // ── E. absent, excused, cheating, missing
        fun withSpecial(r: SchemeRules, special: SpecialMark): StudentResult {
            val x = a(CategoryKey.QUIZ, "10"); val y = a(CategoryKey.QUIZ, "10")
            return GradeCalculator.compute(r, listOf(x, y), listOf(m(x, s1, "10"), sp(y, s1, special)), listOf(s1)).of(s1)
        }
        case("E: ABS with ZERO counts 0: (100 + 0) / 2 = 50") { assertThat(pct(withSpecial(rules(cat(CategoryKey.QUIZ, 100), absent = AbsentPolicy.ZERO), SpecialMark.ABS))).isEqualTo("50.00") }
        case("E: ABS with EXCLUDE is left out: 100") { assertThat(pct(withSpecial(rules(cat(CategoryKey.QUIZ, 100), absent = AbsentPolicy.EXCLUDE), SpecialMark.ABS))).isEqualTo("100.00") }
        case("E: ABS with MAKEUP_REQUIRED makes the result INCOMPLETE") {
            val r = withSpecial(rules(cat(CategoryKey.QUIZ, 100), absent = AbsentPolicy.MAKEUP_REQUIRED), SpecialMark.ABS)
            assertThat(r.status).isEqualTo(ResultStatus.INCOMPLETE)
            assertThat(r.percent).isNull()
            assertThat(r.passed).isNull()
        }
        case("E: EXC with EXCLUDE is left out: 100") { assertThat(pct(withSpecial(rules(cat(CategoryKey.QUIZ, 100), excused = ExcusedPolicy.EXCLUDE), SpecialMark.EXC))).isEqualTo("100.00") }
        case("E: EXC with ZERO counts 0: 50") { assertThat(pct(withSpecial(rules(cat(CategoryKey.QUIZ, 100), excused = ExcusedPolicy.ZERO), SpecialMark.EXC))).isEqualTo("50.00") }
        case("E: CHEAT is always 0, whatever the absent policy: 50") {
            assertThat(pct(withSpecial(rules(cat(CategoryKey.QUIZ, 100), absent = AbsentPolicy.EXCLUDE, excused = ExcusedPolicy.EXCLUDE), SpecialMark.CHEAT))).isEqualTo("50.00")
        }
        case("E: every mark ABS with EXCLUDE → NO_MARKS") {
            val x = a(CategoryKey.QUIZ, "10")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.QUIZ, 100), absent = AbsentPolicy.EXCLUDE), listOf(x), listOf(sp(x, s1, SpecialMark.ABS)), listOf(s1)).of(s1)
            assertThat(r.status).isEqualTo(ResultStatus.NO_MARKS)
        }
        case("E: a mark not entered is left out: 100") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100)), CategoryKey.QUIZ, "10", null))).isEqualTo("100.00") }
        case("E: a value above the maximum is capped: 100") { assertThat(pct(single(rules(cat(CategoryKey.QUIZ, 100)), CategoryKey.QUIZ, "25"))).isEqualTo("100.00") }
        case("E: ABS as zero is the lowest and is dropped: (80 + 60) / 2 = 70") {
            val x = a(CategoryKey.QUIZ, "10"); val y = a(CategoryKey.QUIZ, "10"); val z = a(CategoryKey.QUIZ, "10")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.QUIZ, 100, Aggregation.DROP_LOWEST_N, 1)), listOf(x, y, z), listOf(m(x, s1, "8"), sp(y, s1, SpecialMark.ABS), m(z, s1, "6")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("70.00")
        }
        case("E: an excluded absence empties a category and the other weights rescale: 80") {
            val mi = a(CategoryKey.MIDTERM, "100"); val fi = a(CategoryKey.FINAL, "100")
            val r = GradeCalculator.compute(rules(cat(CategoryKey.MIDTERM, 40), cat(CategoryKey.FINAL, 60), absent = AbsentPolicy.EXCLUDE), listOf(mi, fi),
                listOf(sp(mi, s1, SpecialMark.ABS), m(fi, s1, "80")), listOf(s1)).of(s1)
            assertThat(pct(r)).isEqualTo("80.00")
        }
        case("E: a student with no marks at all → NO_MARKS, not ranked") {
            val x = a(CategoryKey.QUIZ, "10")
            val g = GradeCalculator.compute(rules(cat(CategoryKey.QUIZ, 100)), listOf(x), listOf(m(x, s1, "5")), listOf(s1, s2))
            assertThat(g.of(s2).status).isEqualTo(ResultStatus.NO_MARKS)
            assertThat(g.of(s2).rank).isNull()
            assertThat(g.classSize).isEqualTo(1)
        }

        // ── F. scales and pass mark
        fun scaled(value: String, scale: ScaleKind, bands: List<ScaleBand> = letterBands, pass: String = "50"): StudentResult {
            val x = a(CategoryKey.FINAL, "100")
            return GradeCalculator.compute(rules(cat(CategoryKey.FINAL, 100), scale = scale, bands = bands, pass = pass), listOf(x), listOf(m(x, s1, value)), listOf(s1)).of(s1)
        }
        for ((value, letter) in listOf("90" to "A", "85" to "A", "84.99" to "B", "49.99" to "F", "74.995" to "B")) {
            case("F: $value → letter $letter (rounded to 2 decimals first)") { assertThat(scaled(value, ScaleKind.LETTER).letter).isEqualTo(letter) }
        }
        case("F: with a gap between bands, 84.5 falls to the band below: B") {
            assertThat(scaled("84.5", ScaleKind.LETTER, listOf(ScaleBand(d("85"), d("100"), "A"), ScaleBand(d("75"), d("84"), "B"))).letter).isEqualTo("B")
        }
        case("F: GPA scale gives letter and points: 90 → A, 4.0") {
            val r = scaled("90", ScaleKind.GPA)
            assertThat(r.letter).isEqualTo("A")
            assertThat(r.gpa).isEqualByComparingTo("4.0")
        }
        case("F: GPA 70 → C, 2.0") { assertThat(scaled("70", ScaleKind.GPA).gpa).isEqualByComparingTo("2.0") }
        case("F: a PERCENT scale shows no letter") { assertThat(scaled("90", ScaleKind.PERCENT).letter).isNull() }
        case("F: 50 passes at 50") { assertThat(scaled("50", ScaleKind.PASS_FAIL).passed).isTrue() }
        case("F: 49.99 fails at 50") { assertThat(scaled("49.99", ScaleKind.PASS_FAIL).passed).isFalse() }
        case("F: 59.995 rounds to 60.00 and passes at 60") { assertThat(scaled("59.995", ScaleKind.PASS_FAIL, pass = "60").passed).isTrue() }
        case("F: PASS_FAIL shows no letter or points") {
            val r = scaled("90", ScaleKind.PASS_FAIL)
            assertThat(r.letter).isNull()
            assertThat(r.gpa).isNull()
        }

        // ── G. ranks and class figures
        fun group(rank: RankMethod, vararg values: Pair<UUID, String?>, absent: AbsentPolicy = AbsentPolicy.ZERO, decimals: Int = 2): GroupResult {
            val x = a(CategoryKey.FINAL, "100")
            val marks = values.map { (s, v) -> if (v == null) sp(x, s, SpecialMark.ABS) else m(x, s, v) }
            return GradeCalculator.compute(rules(cat(CategoryKey.FINAL, 100), rank = rank, absent = absent, decimals = decimals), listOf(x), marks, values.map { it.first })
        }
        case("G: COMPETITION ranks 90, 80, 80, 70 as 1, 2, 2, 4") {
            val g = group(RankMethod.COMPETITION, s1 to "90", s2 to "80", s3 to "80", s4 to "70")
            assertThat(listOf(s1, s2, s3, s4).map { g.of(it).rank }).containsExactly(1, 2, 2, 4)
        }
        case("G: DENSE ranks 90, 80, 80, 70 as 1, 2, 2, 3") {
            val g = group(RankMethod.DENSE, s1 to "90", s2 to "80", s3 to "80", s4 to "70")
            assertThat(listOf(s1, s2, s3, s4).map { g.of(it).rank }).containsExactly(1, 2, 2, 3)
        }
        case("G: NONE gives no ranks") { assertThat(group(RankMethod.NONE, s1 to "90", s2 to "80").results.map { it.rank }).containsOnlyNulls() }
        case("G: an INCOMPLETE student is not ranked and not counted") {
            val g = group(RankMethod.COMPETITION, s1 to "90", s2 to null, s3 to "70", absent = AbsentPolicy.MAKEUP_REQUIRED)
            assertThat(g.of(s2).rank).isNull()
            assertThat(g.of(s3).rank).isEqualTo(2)
            assertThat(g.classSize).isEqualTo(2)
            assertThat(g.classAverage).isEqualByComparingTo("80.00")
        }
        case("G: class average of 90, 80, 70 = 80.00") { assertThat(group(RankMethod.COMPETITION, s1 to "90", s2 to "80", s3 to "70").classAverage?.toPlainString()).isEqualTo("80.00") }
        case("G: class average is rounded like a result: (100 + 50 + 50) / 3 = 66.67") {
            assertThat(group(RankMethod.COMPETITION, s1 to "100", s2 to "50", s3 to "50").classAverage?.toPlainString()).isEqualTo("66.67")
        }
        case("G: ranks compare rounded results: 1/3 and 33.33/100 tie") {
            val third = a(CategoryKey.QUIZ, "3"); val hundred = a(CategoryKey.QUIZ, "100")
            val g = GradeCalculator.compute(rules(cat(CategoryKey.QUIZ, 100)), listOf(third, hundred), listOf(m(third, s1, "1"), m(hundred, s2, "33.33")), listOf(s1, s2))
            assertThat(g.of(s1).rank).isEqualTo(1)
            assertThat(g.of(s2).rank).isEqualTo(1)
        }
        case("G: input order does not change ranks") {
            val x = a(CategoryKey.FINAL, "100")
            val marks = listOf(m(x, s1, "60"), m(x, s2, "95"), m(x, s3, "75"))
            val forward = GradeCalculator.compute(rules(cat(CategoryKey.FINAL, 100)), listOf(x), marks, listOf(s1, s2, s3))
            val backward = GradeCalculator.compute(rules(cat(CategoryKey.FINAL, 100)), listOf(x), marks.reversed(), listOf(s3, s2, s1))
            listOf(s1, s2, s3).forEach { assertThat(forward.of(it).rank).isEqualTo(backward.of(it).rank) }
            assertThat(forward.of(s2).rank).isEqualTo(1)
        }
        case("G: a single student is first of one") {
            val g = group(RankMethod.DENSE, s1 to "42")
            assertThat(g.of(s1).rank).isEqualTo(1)
            assertThat(g.classSize).isEqualTo(1)
        }
        case("G: nobody with marks → no average, size 0") {
            val x = a(CategoryKey.FINAL, "100")
            val g = GradeCalculator.compute(rules(cat(CategoryKey.FINAL, 100)), listOf(x), emptyList(), listOf(s1, s2))
            assertThat(g.classAverage).isNull()
            assertThat(g.classSize).isEqualTo(0)
        }
        case("G: decimals 0 makes 79.6 and 80.4 tie at 80") {
            val g = group(RankMethod.COMPETITION, s1 to "79.6", s2 to "80.4", decimals = 0)
            assertThat(g.of(s1).rank).isEqualTo(1)
            assertThat(g.of(s2).rank).isEqualTo(1)
        }
    }

    @Test
    fun `there are at least 60 cases`() {
        assertThat(cases.size).isGreaterThanOrEqualTo(60)
    }

    @TestFactory
    fun calculation(): List<DynamicTest> = cases.map { c -> DynamicTest.dynamicTest(c.name) { c.run() } }
}
