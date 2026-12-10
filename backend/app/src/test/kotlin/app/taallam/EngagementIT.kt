package app.taallam

import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.within
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import tools.jackson.databind.JsonNode
import java.time.LocalDate

/**
 * R27.1: engagement includes what a student read and the class days on which they used the app, and the level of a
 * subject carries the letter of the school's scale. Two items are published to the class; Sara opens one of them.
 */
class EngagementIT : SchoolTest() {
    @Autowired lateinit var jdbc: JdbcTemplate
    @Autowired lateinit var tx: TenantTransactions

    private fun count(table: String, code: String): Int = tx.asSystem(tenancy.findTenantIdByCode(code)!!) { jdbc.queryForObject("select count(*) from $table", Int::class.java)!! }

    @Test
    fun `reading, app use and letters reach the student's analytics`() {
        val code = "engagement"
        provision(code, "+201000009401")
        val (owner, _) = loginOtp(code, "+201000009401")
        val today = schoolToday()
        val s = setupSchool(owner, yearStart = today.minusDays(30), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val teacher = createStaff(s, "المعلمة هدى", "+2010930009", listOf("MATH"))
        val assignment = call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to today.minusDays(30)),
            owner,
        ).expect(201).get("id").asString()
        grantRole(owner, call("GET", "/api/v1/staff/$teacher", token = owner).expect(200).get("userId").asString(), "teacher", "ASSIGNMENTS", teacher)
        val teacherToken = loginOtp(code, "+2010930009").first

        val sara = createStudent(s, "سارة")
        val ali = createStudent(s, "علي") // never signs in
        listOf(sara, ali).forEach { enroll(s, it, "G1-A", today.minusDays(30)) }
        val role = call("GET", "/api/v1/roles", token = owner).expect(200).values().first { it.get("key").asString() == "student" }.get("id").asString()
        call(
            "POST", "/api/v1/users",
            mapOf("displayName" to "سارة", "phone" to "+2010930011", "personType" to "STUDENT", "personId" to sara, "roles" to listOf(mapOf("roleId" to role, "scopeType" to "SELF", "scopeId" to sara))),
            owner,
        ).expect(201)
        val saraToken = loginOtp(code, "+2010930011").first
        loginOtp(code, "+2010930011") // a second sign-in on the same day counts once

        val items = listOf("الكسور", "الجمع").map { title ->
            val id = call(
                "POST", "/api/v1/content",
                mapOf(
                    "title" to mapOf("ar" to title), "kind" to "DOC", "subjectId" to s.subjects["MATH"],
                    "body" to mapOf("type" to "doc", "content" to listOf(mapOf("type" to "paragraph", "content" to listOf(mapOf("type" to "text", "text" to title))))),
                ),
                teacherToken,
            ).expect(201).get("id").asString()
            call("POST", "/api/v1/content/$id/publish", mapOf("classIds" to listOf(s.classes["G1-A"])), teacherToken).expect(200)
            id
        }
        repeat(2) { call("GET", "/api/v1/content/${items[0]}", token = saraToken).expect(200) }
        call("GET", "/api/v1/content/${items[0]}/offline-package", token = saraToken).expect(200)
        // Staff opening an item is not a student reading it.
        call("GET", "/api/v1/content/${items[1]}", token = teacherToken).expect(200)
        assertThat(count("content.content_view", code)).isEqualTo(1)
        assertThat(count("identity.student_activity", code)).isEqualTo(1)

        call(
            "POST", "/api/v1/attendance/sessions",
            mapOf("classSectionId" to s.classes["G1-A"], "onDate" to today, "mode" to "DAILY", "records" to listOf(mapOf("studentId" to sara, "status" to "PRESENT"), mapOf("studentId" to ali, "status" to "PRESENT"))),
            owner,
        ).expect(201)
        // A letter scale for the year: 90 and above is A, 50 to 89.99 is C.
        call(
            "POST", "/api/v1/grading-schemes",
            mapOf(
                "academicYearId" to s.yearId, "scaleKind" to "LETTER", "passThreshold" to 50, "rounding" to "HALF_UP", "decimals" to 2,
                "categories" to listOf(mapOf("key" to "QUIZ", "name" to mapOf("ar" to "اختبار"), "weight" to 100, "aggregation" to "AVERAGE")),
                "bands" to listOf(mapOf("minPct" to 90, "maxPct" to 100, "letter" to "A"), mapOf("minPct" to 50, "maxPct" to 89.99, "letter" to "C"), mapOf("minPct" to 0, "maxPct" to 49.99, "letter" to "F")),
            ),
            owner,
        ).expect(201)
        val period = call("GET", "/api/v1/academic-years/${s.yearId}/grading-periods", token = owner).expect(200).values()
            .first { !LocalDate.parse(it.get("startsOn").asString()).isAfter(today) && !LocalDate.parse(it.get("endsOn").asString()).isBefore(today) }.get("id").asString()
        val a = call(
            "POST", "/api/v1/assessments",
            mapOf("teachingAssignmentId" to assignment, "categoryKey" to "QUIZ", "gradingPeriodId" to period, "title" to mapOf("ar" to "اختبار"), "heldOn" to today, "maxMarks" to 10),
            teacherToken,
        ).expect(201).get("id").asString()
        call("PUT", "/api/v1/assessments/$a/marks", listOf(mapOf("studentId" to sara, "value" to 9.5), mapOf("studentId" to ali, "value" to 6)), teacherToken).expect(200)
        call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "SUBMIT"), teacherToken).expect(200)
        call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "APPROVE"), owner).expect(200)
        call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "PUBLISH"), owner).expect(200)
        while (relay.relayOnce() > 0) { /* → analytics */ }

        fun engagement(student: String): JsonNode = call("GET", "/api/v1/analytics/students/$student/engagement?bucket=WEEK", token = owner).expect(200)
        fun letter(student: String) = call("GET", "/api/v1/analytics/students/$student/subjects?periodKind=RANGE", token = owner).expect(200).get("subjects").single().get("letter").asString()
        fun check() {
            engagement(sara).also { e ->
                val c = e.get("components")
                assertThat(c.get("contentViews").asDouble()).isEqualTo(50.0)
                assertThat(c.get("appUsage").asDouble()).isEqualTo(100.0)
                assertThat(c.get("attendance").asDouble()).isEqualTo(100.0)
                // Attendance 100 (32), exams 100 (24), reading 50 (12), app use 100 (8); no homework was due.
                assertThat(e.get("score").asDouble()).isCloseTo((3200 + 2400 + 600 + 800) / 76.0, within(0.01))
                val week = e.get("series").values().last()
                assertThat(week.get("contentViews").asInt()).isEqualTo(1)
                assertThat(week.get("appActiveDays").asInt()).isEqualTo(1)
            }
            // Someone who never signed in is not measured on reading or app use: the score rests on the rest.
            engagement(ali).get("components").also {
                assertThat(it.get("appUsage").isNull).isTrue()
                assertThat(it.get("contentViews").isNull).isTrue()
                assertThat(it.get("attendance").asDouble()).isEqualTo(100.0)
            }
            assertThat(letter(sara)).isEqualTo("A")
            assertThat(letter(ali)).isEqualTo("C")
        }
        check()
        val job = call("POST", "/api/v1/analytics/rebuild", token = owner).expect(202).get("id").asString()
        assertThat(awaitJob(owner, job).get("status").asString()).isEqualTo("SUCCEEDED")
        check()
    }
}
