package app.taallam.university.internal

import app.taallam.kernel.DomainException
import tools.jackson.databind.JsonNode
import java.math.BigDecimal
import java.math.RoundingMode
import java.util.UUID

data class LetterRule(val letter: String, val points: BigDecimal)

enum class RepeatPolicy { LATEST, BEST, ALL }

/** A university's own rules; the defaults are the common credit-hour regulations in Egypt. */
data class UniversityRules(
    /** Letters from best to worst. Zero points means failed. */
    val letters: List<LetterRule> = listOf(
        "A+" to "4.0", "A" to "3.7", "A-" to "3.4", "B+" to "3.2", "B" to "3.0", "B-" to "2.8", "C+" to "2.6", "C" to "2.4", "C-" to "2.2", "D+" to "2.0", "D" to "1.5", "D-" to "1.0", "F" to "0.0",
    ).map { LetterRule(it.first, BigDecimal(it.second)) },
    val maxCredits: BigDecimal = BigDecimal(18),
    val probationMaxCredits: BigDecimal = BigDecimal(12),
    val goodStandingGpa: BigDecimal = BigDecimal("2.0"),
    /** Suspended after this many terms in a row below good standing. */
    val suspendAfterTerms: Int = 3,
    val deansListGpa: BigDecimal = BigDecimal("3.5"),
    val deansListMinCredits: BigDecimal = BigDecimal(12),
    val repeatPolicy: RepeatPolicy = RepeatPolicy.LATEST,
) {
    fun points(letter: String): BigDecimal? = letters.firstOrNull { it.letter == letter }?.points

    fun validate() {
        if (letters.isEmpty() || letters.map { it.letter }.toSet().size != letters.size || letters.any { it.letter.isBlank() || it.letter.length > 4 || it.points < BigDecimal.ZERO || it.points > BigDecimal(5) }) {
            throw DomainException("invalid-scale", "Letters must be unique, with points from 0 to 5")
        }
        if (maxCredits <= BigDecimal.ZERO || probationMaxCredits <= BigDecimal.ZERO || probationMaxCredits > maxCredits) throw DomainException("invalid-credits", "Check the credit limits")
        if (suspendAfterTerms < 2) throw DomainException("invalid-standing", "Suspension needs at least two terms")
    }
}

/**
 * A prerequisite: `{"course":"MATH101","minGrade":"C"}`, `{"all":[…]}` or `{"any":[…]}`, nested freely (R32.1).
 * Parsing refuses anything else, so a typo can never become a rule that nobody or everybody meets.
 */
sealed interface Prerequisite {
    fun satisfied(best: (String) -> BigDecimal?): Boolean

    /** Course codes the student still has to take or pass higher, for the refusal message. */
    fun missing(best: (String) -> BigDecimal?): List<String>
    fun courses(): Set<String>

    data class Course(val code: String, val minGrade: String?, val minPoints: BigDecimal) : Prerequisite {
        override fun satisfied(best: (String) -> BigDecimal?): Boolean = best(code)?.let { it.signum() > 0 && it >= minPoints } ?: false
        override fun missing(best: (String) -> BigDecimal?) = if (satisfied(best)) emptyList() else listOf(if (minGrade == null) code else "$code ($minGrade)")
        override fun courses() = setOf(code)
    }

    data class All(val of: List<Prerequisite>) : Prerequisite {
        override fun satisfied(best: (String) -> BigDecimal?) = of.all { it.satisfied(best) }
        override fun missing(best: (String) -> BigDecimal?) = of.flatMap { it.missing(best) }.distinct()
        override fun courses() = of.flatMap { it.courses() }.toSet()
    }

    data class AnyOf(val of: List<Prerequisite>) : Prerequisite {
        override fun satisfied(best: (String) -> BigDecimal?) = of.any { it.satisfied(best) }
        override fun missing(best: (String) -> BigDecimal?) = if (satisfied(best)) emptyList() else listOf(of.joinToString(" / ") { it.missing(best).joinToString(" + ") })
        override fun courses() = of.flatMap { it.courses() }.toSet()
    }

    companion object {
        fun parse(node: JsonNode, rules: UniversityRules, depth: Int = 0): Prerequisite {
            fun bad(why: String): Nothing = throw DomainException("invalid-prerequisite", why)
            if (!node.isObject || depth > 6) bad("A prerequisite is a course, all or any, at most six levels deep")
            val keys = node.propertyNames().toSet()
            return when {
                "course" in keys && keys.all { it == "course" || it == "minGrade" } -> {
                    val grade = node.get("minGrade")?.takeIf { !it.isNull }?.asString()
                    val points = if (grade == null) BigDecimal.ZERO else rules.points(grade) ?: bad("Unknown grade $grade")
                    Course(node.get("course").asString().trim().uppercase().ifEmpty { bad("Give a course code") }, grade, points)
                }
                keys == setOf("all") || keys == setOf("any") -> {
                    val list = node.get(keys.single())
                    if (!list.isArray || list.size() == 0) bad("all and any need at least one entry")
                    val of = list.values().map { parse(it, rules, depth + 1) }
                    if ("all" in keys) All(of) else AnyOf(of)
                }
                else -> bad("A prerequisite is a course, all or any")
            }
        }
    }
}

/** One finished attempt at a course, in the order of terms. */
data class Attempt(val courseId: UUID, val termId: UUID, val termIndex: Int, val credits: BigDecimal, val points: BigDecimal)

data class TermGpa(val termId: UUID, val gpa: BigDecimal, val credits: BigDecimal, val cumulativeGpa: BigDecimal)
data class StandingResult(val termGpa: BigDecimal?, val cumulativeGpa: BigDecimal?, val attempted: BigDecimal, val earned: BigDecimal, val standing: String, val terms: List<TermGpa>)

/** Term and cumulative GPA and the standing that follows from them. Pure, so it can be tested and recomputed any time. */
object Gpa {
    private fun gpa(of: List<Attempt>): BigDecimal? {
        val credits = of.sumOf { it.credits }
        if (credits.signum() == 0) return null
        return of.sumOf { it.points * it.credits }.divide(credits, 2, RoundingMode.HALF_UP)
    }

    /** The attempts that count: all of them, or one per course when it was repeated. */
    private fun counted(of: List<Attempt>, policy: RepeatPolicy): List<Attempt> = when (policy) {
        RepeatPolicy.ALL -> of
        RepeatPolicy.LATEST -> of.groupBy { it.courseId }.values.map { a -> a.maxBy { it.termIndex } }
        RepeatPolicy.BEST -> of.groupBy { it.courseId }.values.map { a -> a.maxBy { it.points } }
    }

    fun standing(attempts: List<Attempt>, rules: UniversityRules): StandingResult {
        val terms = attempts.groupBy { it.termIndex }.toSortedMap().map { (index, of) ->
            TermGpa(of.first().termId, gpa(of)!!, of.sumOf { it.credits }, gpa(counted(attempts.filter { it.termIndex <= index }, rules.repeatPolicy))!!)
        }
        val last = terms.lastOrNull()
        val below = terms.reversed().takeWhile { it.cumulativeGpa < rules.goodStandingGpa }.size
        val standing = when {
            last == null -> "GOOD"
            below >= rules.suspendAfterTerms -> "SUSPENDED"
            below >= 2 -> "PROBATION"
            below == 1 -> "WARNING"
            last.gpa >= rules.deansListGpa && last.credits >= rules.deansListMinCredits -> "DEANS_LIST"
            else -> "GOOD"
        }
        return StandingResult(
            last?.gpa, last?.cumulativeGpa, attempts.sumOf { it.credits },
            attempts.filter { it.points.signum() > 0 }.distinctBy { it.courseId }.sumOf { it.credits }, standing, terms,
        )
    }
}
