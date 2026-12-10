package app.taallam.university

import app.taallam.kernel.DomainException
import app.taallam.university.internal.Attempt
import app.taallam.university.internal.Gpa
import app.taallam.university.internal.Prerequisite
import app.taallam.university.internal.UniversityRules
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.Test
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.util.UUID

class RulesTest {
    private val json = JsonMapper()
    private val rules = UniversityRules()
    private fun parse(s: String) = Prerequisite.parse(json.readTree(s), rules)
    private fun grades(vararg g: Pair<String, String>): (String) -> BigDecimal? = g.toMap().mapValues { rules.points(it.value) }::get

    @Test
    fun `and, or and minimum grades`() {
        val p = parse("""{"all":[{"course":"MATH101","minGrade":"C"},{"any":[{"course":"CS101"},{"course":"CS102"}]}]}""")
        assertThat(p.satisfied(grades("MATH101" to "C", "CS102" to "D"))).isTrue()
        assertThat(p.satisfied(grades("MATH101" to "C-", "CS102" to "D"))).isFalse()
        assertThat(p.satisfied(grades("MATH101" to "A"))).isFalse()
        assertThat(p.satisfied(grades("MATH101" to "A", "CS101" to "F"))).isFalse()
        assertThat(p.missing(grades("MATH101" to "F"))).containsExactly("MATH101 (C)", "CS101 / CS102")
    }

    @Test
    fun `a malformed rule is refused, never ignored`() {
        listOf("""{"al":[]}""", """{"all":[]}""", """{"course":"X","minGrade":"Z"}""", """{"course":"X","grade":"C"}""", "[]", """{"all":[{"course":"X"}],"any":[{"course":"Y"}]}""").forEach {
            assertThatThrownBy { parse(it) }.describedAs(it).isInstanceOf(DomainException::class.java)
        }
    }

    private val term = List(4) { UUID.randomUUID() }
    private fun a(course: UUID, t: Int, points: String, credits: Int = 3) = Attempt(course, term[t], t, BigDecimal(credits), BigDecimal(points))

    @Test
    fun `gpa is weighted by credit hours and a repeat replaces the first attempt`() {
        val (x, y) = List(2) { UUID.randomUUID() }
        val s = Gpa.standing(listOf(a(x, 0, "0.0"), a(y, 0, "4.0", 1), a(x, 1, "3.0")), rules)
        assertThat(s.terms[0].gpa).isEqualByComparingTo("1.00")
        assertThat(s.termGpa).isEqualByComparingTo("3.00")
        assertThat(s.cumulativeGpa).isEqualByComparingTo("3.25")
        assertThat(s.attempted).isEqualByComparingTo("7")
        assertThat(s.earned).isEqualByComparingTo("4")
        assertThat(s.standing).isEqualTo("GOOD")
    }

    @Test
    fun `standing goes from warning to probation to suspension, and the dean's list needs enough credits`() {
        val low = { n: Int -> Gpa.standing((0 until n).map { a(UUID.randomUUID(), it, "1.5", 12) }, rules).standing }
        assertThat(listOf(1, 2, 3).map(low)).containsExactly("WARNING", "PROBATION", "SUSPENDED")
        assertThat(Gpa.standing(listOf(a(UUID.randomUUID(), 0, "3.7", 12)), rules).standing).isEqualTo("DEANS_LIST")
        assertThat(Gpa.standing(listOf(a(UUID.randomUUID(), 0, "3.7", 6)), rules).standing).isEqualTo("GOOD")
        assertThat(Gpa.standing(emptyList(), rules).standing).isEqualTo("GOOD")
    }
}
