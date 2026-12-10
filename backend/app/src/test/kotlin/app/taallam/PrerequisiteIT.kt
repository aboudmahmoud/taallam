package app.taallam

import app.taallam.testsupport.PlatformTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test

/** AT-11.2: a course cannot be registered until its AND/OR prerequisites are met with the required grades. */
class PrerequisiteIT : PlatformTest() {
    @Test
    fun `registration is blocked until the expression is satisfied`() {
        val owner = onboard(operator(), "pre-uni", "UNIVERSITY", "+201000099040")
        val s = seeded(owner)
        val terms = s.termIds
        fun course(code: String, pre: Any? = null, credits: Int = 3) = call(
            "POST", "/api/v1/university/courses", mapOf("departmentNodeId" to s.grades["CS"], "code" to code, "title" to mapOf("ar" to code), "creditHours" to credits, "prerequisite" to pre), owner,
        )
        val ids = listOf("MATH101", "CS101", "CS102").associateWith { course(it).expect(201).get("id").asString() }
        val rule = mapOf("all" to listOf(mapOf("course" to "MATH101", "minGrade" to "C"), mapOf("any" to listOf(mapOf("course" to "CS101"), mapOf("course" to "CS102")))))
        assertThat(course("CS200", mapOf("course" to "NOPE1")).raw).contains("unknown-course")
        assertThat(course("CS200", mapOf("al" to emptyList<Any>())).raw).contains("invalid-prerequisite")
        val advanced = course("CS201", rule).expect(201).get("id").asString()
        // A prerequisite may not lead back to its own course.
        val cycle = call("PUT", "/api/v1/university/courses/${ids["CS101"]}", mapOf("departmentNodeId" to s.grades["CS"], "code" to "CS101", "title" to mapOf("ar" to "x"), "creditHours" to 3, "prerequisite" to mapOf("course" to "CS201")), owner)
        assertThat(cycle.raw).contains("prerequisite-cycle")

        fun section(course: String, term: String, code: String = "01", day: Int? = null) = call(
            "POST", "/api/v1/university/sections",
            mapOf("courseId" to course, "termId" to term, "code" to code, "capacity" to 30, "meetings" to listOfNotNull(day?.let { mapOf("dayOfWeek" to it, "startsAt" to "09:00", "endsAt" to "11:00") })), owner,
        ).expect(201).get("id").asString()
        val student = createStudent(s, "سلمى عادل", birth = "2006-01-01")
        fun register(section: String) = call("POST", "/api/v1/university/registrations", mapOf("sectionId" to section, "studentId" to student), owner, mapOf("Idempotency-Key" to key()))
        fun finish(section: String, letter: String) {
            register(section).expect(201)
            call("POST", "/api/v1/university/sections/$section/grades", listOf(mapOf("studentId" to student, "letter" to letter)), owner).expect(200)
        }
        val target = section(advanced, terms[1])

        val none = register(target)
        assertThat(none.status).isEqualTo(422)
        assertThat(none.body!!.get("missing").values().map { it.asString() }).containsExactly("MATH101 (C)", "CS101 / CS102")
        finish(section(ids.getValue("MATH101"), terms[0]), "D")
        finish(section(ids.getValue("CS102"), terms[0]), "B")
        val low = register(target)
        assertThat(low.status).isEqualTo(422)
        assertThat(low.body!!.get("missing").values().map { it.asString() }).containsExactly("MATH101 (C)")

        // Repeating the course with a C opens it.
        finish(section(ids.getValue("MATH101"), terms[1]), "C")
        assertThat(register(target).expect(201).get("status").asString()).isEqualTo("REGISTERED")

        // Credit limit and clashes are checked too.
        val heavy = course("CS300", credits = 16).expect(201).get("id").asString()
        assertThat(register(section(heavy, terms[1])).raw).contains("credit-limit")
        val a = course("CS301").expect(201).get("id").asString()
        val b = course("CS302").expect(201).get("id").asString()
        register(section(a, terms[1], day = 2)).expect(201)
        assertThat(register(section(b, terms[1], day = 2)).raw).contains("time-clash")
    }
}
