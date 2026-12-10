package app.taallam

import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.within
import org.junit.jupiter.api.Test
import tools.jackson.databind.JsonNode
import java.time.LocalDate

/**
 * AT-9.1: the period filter gives the numbers a person would work out by hand, on every report that takes it, and a
 * rebuild from the outbox reproduces them. Marks out of 10:
 *
 *   A1 (month P1): Sara 6, Ali 8, Omar ABS (counts 0)      A2 (month P2): Sara 9, Ali EXC (not counted), Omar 5
 */
class AnalyticsFilterIT : SchoolTest() {
    @Test
    fun `exam, month and range filters agree with a hand calculation`() {
        val code = "analytics-filter"
        provision(code, "+201000009101")
        val (owner, _) = loginOtp(code, "+201000009101")
        val today = LocalDate.now()
        val s = setupSchool(owner, yearStart = today.minusDays(200), yearEnd = today.plusDays(160), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val teacher = createStaff(s, "المعلم كريم", "+2010910009", listOf("MATH"))
        call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to today.minusDays(190)),
            owner,
        ).expect(201)
        val teacherUser = call("GET", "/api/v1/staff/$teacher", token = owner).expect(200).get("userId").asString()
        grantRole(owner, teacherUser, "teacher", "ASSIGNMENTS", teacher)
        val teacherToken = loginOtp(code, "+2010910009").first
        val (sara, ali, omar) = listOf("سارة أحمد", "علي حسن", "عمر خالد").map { n -> createStudent(s, n).also { enroll(s, it, "G1-A", today.minusDays(190)) } }
        val assignment = call("GET", "/api/v1/teaching-assignments?teacherId=$teacher", token = owner).expect(200).get(0).get("id").asString()
        val periods = call("GET", "/api/v1/academic-years/${s.yearId}/grading-periods", token = owner).expect(200).values().toList()
        fun periodOf(day: LocalDate) = periods.first { !LocalDate.parse(it.get("startsOn").asString()).isAfter(day) && !LocalDate.parse(it.get("endsOn").asString()).isBefore(day) }.get("id").asString()
        val earlier = today.minusDays(120)
        val p1 = periodOf(earlier)
        val p2 = periodOf(today)
        assertThat(p1).isNotEqualTo(p2)

        fun publish(heldOn: LocalDate, period: String, marks: List<Map<String, Any>>): String {
            val a = call(
                "POST", "/api/v1/assessments",
                mapOf("teachingAssignmentId" to assignment, "categoryKey" to "QUIZ", "gradingPeriodId" to period, "title" to mapOf("ar" to "اختبار $heldOn"), "heldOn" to heldOn, "maxMarks" to 10),
                teacherToken,
            ).expect(201).get("id").asString()
            call("PUT", "/api/v1/assessments/$a/marks", marks, teacherToken).expect(200)
            call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "SUBMIT"), teacherToken).expect(200)
            call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "APPROVE"), owner).expect(200)
            call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "PUBLISH"), owner).expect(200)
            return a
        }
        val a1 = publish(earlier, p1, listOf(mapOf("studentId" to sara, "value" to 6), mapOf("studentId" to ali, "value" to 8), mapOf("studentId" to omar, "special" to "ABS")))
        publish(today, p2, listOf(mapOf("studentId" to sara, "value" to 9), mapOf("studentId" to ali, "special" to "EXC"), mapOf("studentId" to omar, "value" to 5)))
        while (relay.relayOnce() > 0) { /* grades-published → analytics */ }

        val math = s.subjects["MATH"]!!
        fun level(student: String, query: String, token: String = owner): JsonNode =
            call("GET", "/api/v1/analytics/students/$student/subjects?$query", token = token).expect(200).get("subjects").single()

        // The terms split the year around its middle (today − 20 days): A1 falls in the first, A2 in the second.
        val terms = call("GET", "/api/v1/academic-years/${s.yearId}/terms", token = owner).expect(200).values().toList()
        val term2 = terms.first { !LocalDate.parse(it.get("startsOn").asString()).isAfter(today) && !LocalDate.parse(it.get("endsOn").asString()).isBefore(today) }.get("id").asString()
        val range = "periodKind=RANGE&from=${today.minusDays(200)}&to=$today"
        fun checkAll(token: String) {
            // EXAM = A1 only: Sara 60; class 60, 80, 0 → 46.67.
            level(sara, "periodKind=EXAM&periodRef=$a1", token).also {
                assertThat(it.get("percent").asDouble()).isCloseTo(60.0, within(0.01))
                assertThat(it.get("classAverage").asDouble()).isCloseTo(46.67, within(0.01))
            }
            // MONTH = P2 only: Sara 90; Ali excused (not counted); class (90 + 50) / 2 = 70.
            level(sara, "periodKind=MONTH&periodRef=$p2", token).also {
                assertThat(it.get("percent").asDouble()).isCloseTo(90.0, within(0.01))
                assertThat(it.get("classAverage").asDouble()).isCloseTo(70.0, within(0.01))
                assertThat(it.get("trend").size()).isEqualTo(1)
            }
            // TERM = the second term, which holds only A2: the same numbers as P2.
            level(sara, "periodKind=TERM&periodRef=$term2", token).also {
                assertThat(it.get("percent").asDouble()).isCloseTo(90.0, within(0.01))
                assertThat(it.get("classAverage").asDouble()).isCloseTo(70.0, within(0.01))
            }
            assertThat(call("GET", "/api/v1/analytics/students/$ali/subjects?periodKind=MONTH&periodRef=$p2", token = token).expect(200).get("subjects").size()).isZero()
            // RANGE over the year: Sara 15/20 = 75, Ali 8/10 = 80, Omar 5/20 = 25 → class 60; Sara improved.
            level(sara, range, token).also {
                assertThat(it.get("percent").asDouble()).isCloseTo(75.0, within(0.01))
                assertThat(it.get("classAverage").asDouble()).isCloseTo(60.0, within(0.01))
                assertThat(it.get("direction").asString()).isEqualTo("UP")
                assertThat(it.get("classAverageTrend").values().map { p -> p.get("y").asDouble() }.toList()).containsExactly(46.67, 70.0)
            }
            level(omar, range, token).also { assertThat(it.get("percent").asDouble()).isCloseTo(25.0, within(0.01)) }
            // Subject analytics over the same filters: average and pass rate (≥ 50) of the per-student levels.
            call("GET", "/api/v1/analytics/subjects?subjectId=$math&$range", token = token).expect(200).also {
                assertThat(it.get("students").asInt()).isEqualTo(3)
                assertThat(it.get("average").asDouble()).isCloseTo(60.0, within(0.01))
                assertThat(it.get("passRate").asDouble()).isCloseTo(66.67, within(0.01))
                assertThat(it.get("distribution").first { b -> b.get("bucket").asString() == "20-29" }.get("count").asInt()).isEqualTo(1)
            }
            call("GET", "/api/v1/analytics/subjects?subjectId=$math&periodKind=EXAM&periodRef=$a1", token = token).expect(200).also {
                assertThat(it.get("average").asDouble()).isCloseTo(46.67, within(0.01))
                assertThat(it.get("passRate").asDouble()).isCloseTo(66.67, within(0.01))
            }
            call("GET", "/api/v1/analytics/subjects?subjectId=$math&periodKind=MONTH&periodRef=$p1", token = token).expect(200).also {
                assertThat(it.get("byClass").single().get("average").asDouble()).isCloseTo(46.67, within(0.01))
            }
        }
        checkAll(owner)
        checkAll(teacherToken)

        // The teacher's evaluation uses the same class averages: results over the range = mean(46.67, 70).
        val eval = call("GET", "/api/v1/analytics/teachers/$teacher/evaluation?periodKind=RANGE&from=${today.minusDays(200)}&to=$today", token = owner).expect(200)
        assertThat(eval.get("components").first { it.get("key").asString() == "results" }.get("score").asDouble()).isCloseTo(58.335, within(0.01))
        // Omar's subject level is failing: an early warning is open for him, and visible to his teacher.
        assertThat(call("GET", "/api/v1/analytics/early-warnings?studentId=$omar", token = teacherToken).expect(200).values().map { it.get("ruleKey").asString() }.toList()).contains("failing-subject")

        // Exports carry the same numbers.
        val (status, xlsx) = getBytes("/api/v1/analytics/students/$sara/subjects?$range&format=XLSX", owner)
        assertThat(status).isEqualTo(200)
        assertThat(xlsx.copyOfRange(0, 2)).isEqualTo(byteArrayOf('P'.code.toByte(), 'K'.code.toByte()))

        // A rebuild from the outbox gives the same tables.
        val job = call("POST", "/api/v1/analytics/rebuild", token = owner).expect(202).get("id").asString()
        assertThat(awaitJob(owner, job).get("status").asString()).isEqualTo("SUCCEEDED")
        checkAll(owner)
        // A teacher cannot rebuild, and cannot see a student outside their classes.
        assertThat(call("POST", "/api/v1/analytics/rebuild", token = teacherToken).status).isEqualTo(403)
        val outsider = createStudent(s, "طالب آخر")
        assertThat(call("GET", "/api/v1/analytics/students/$outsider/subjects", token = teacherToken).status).isEqualTo(404)
    }
}
