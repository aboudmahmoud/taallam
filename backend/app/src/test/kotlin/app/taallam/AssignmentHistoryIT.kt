package app.taallam

import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.time.LocalDate

/** AT-2.3: a teacher change mid-year closes the old assignment; rosters and assignments as of an earlier date show the past. */
class AssignmentHistoryIT : SchoolTest() {

    @Test
    fun `teacher change keeps history and moves the data scope`() {
        provision("assign-alpha", "+201000004001")
        val (token, _) = loginOtp("assign-alpha", "+201000004001")
        val today = LocalDate.now()
        val start = today.minusDays(60)
        val s = setupSchool(token, yearStart = start, yearEnd = today.plusDays(250), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))

        val early = createStudent(s, "طالب قديم")
        enroll(s, early, "G1-A", start)
        val late = createStudent(s, "طالب جديد", gender = "FEMALE")
        enroll(s, late, "G1-A", today.minusDays(5))

        val teacherA = createStaff(s, "المعلم أ", "+201000004101", listOf("MATH"))
        val teacherB = createStaff(s, "المعلم ب", "+201000004102", listOf("MATH"))
        val a = call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacherA, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to start),
            token,
        ).expect(201)
        // A second primary for the same subject and class is a conflict: use reassign.
        assertThat(
            call(
                "POST", "/api/v1/teaching-assignments",
                mapOf("academicYearId" to s.yearId, "teacherId" to teacherB, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to today),
                token,
            ).status,
        ).isEqualTo(409)

        val change = today.minusDays(10)
        val b = call("POST", "/api/v1/teaching-assignments/${a.get("id").asString()}/reassign", mapOf("newTeacherId" to teacherB, "effectiveFrom" to change), token).expect(200)
        assertThat(b.get("teacherName").get("ar").asString()).isEqualTo("المعلم ب")
        assertThat(b.get("validFrom").asString()).isEqualTo(change.toString())

        val history = call("GET", "/api/v1/teaching-assignments?classId=${s.classes["G1-A"]}", token = token).expect(200).values()
        assertThat(history).hasSize(2)
        val old = history.first { it.get("teacherId").asString() == teacherA }
        assertThat(old.get("validTo").asString()).isEqualTo(change.minusDays(1).toString())

        val before = call("GET", "/api/v1/teaching-assignments?classId=${s.classes["G1-A"]}&asOf=${today.minusDays(30)}", token = token).expect(200).values()
        assertThat(before.map { it.get("teacherId").asString() }).containsExactly(teacherA)
        val now = call("GET", "/api/v1/teaching-assignments?classId=${s.classes["G1-A"]}&asOf=$today", token = token).expect(200).values()
        assertThat(now.map { it.get("teacherId").asString() }).containsExactly(teacherB)

        // Roster as of an earlier date: only the student enrolled then.
        val pastRoster = call("GET", "/api/v1/teaching-assignments/${b.get("id").asString()}/roster?asOf=${today.minusDays(30)}", token = token).expect(200)
        assertThat(pastRoster.values().map { it.get("id").asString() }).containsExactly(early)
        val roster = call("GET", "/api/v1/teaching-assignments/${b.get("id").asString()}/roster", token = token).expect(200)
        assertThat(roster.values().map { it.get("id").asString() }).containsExactlyInAnyOrder(early, late)

        // The ASSIGNMENTS data scope follows the current assignment: B sees the class, A no longer does.
        fun teacherToken(staffId: String, phone: String): String {
            val userId = call("GET", "/api/v1/staff/$staffId", token = token).expect(200).get("userId").asString()
            grantRole(token, userId, "teacher", "ASSIGNMENTS", staffId)
            return loginOtp("assign-alpha", phone).first
        }
        val tokenB = teacherToken(teacherB, "+201000004102")
        val tokenA = teacherToken(teacherA, "+201000004101")
        assertThat(call("GET", "/api/v1/students", token = tokenB).expect(200).get("items").size()).isEqualTo(2)
        assertThat(call("GET", "/api/v1/students/$early", token = tokenB).status).isEqualTo(200)
        assertThat(call("GET", "/api/v1/students", token = tokenA).expect(200).get("items").size()).isZero()
        assertThat(call("GET", "/api/v1/students/$early", token = tokenA).status).isEqualTo(404)
        // Teachers see only their own assignments.
        val mine = call("GET", "/api/v1/teaching-assignments", token = tokenB).expect(200).values()
        assertThat(mine.map { it.get("teacherId").asString() }.toSet()).containsExactly(teacherB)

        // Workload: G1 math has 4 weekly periods in the fixture.
        assertThat(call("GET", "/api/v1/staff/$teacherB", token = token).expect(200).get("currentWeeklyPeriods").asInt()).isEqualTo(4)
        assertThat(call("GET", "/api/v1/staff/$teacherA", token = token).expect(200).get("currentWeeklyPeriods").asInt()).isZero()
    }

    @Test
    fun `elective groups span classes and scope their teacher`() {
        provision("assign-beta", "+201000004002")
        val (token, _) = loginOtp("assign-beta", "+201000004002")
        val today = LocalDate.now()
        val s = setupSchool(token, yearStart = today.minusDays(30), yearEnd = today.plusDays(250), gradeCodes = setOf("G1"), subjectCodes = setOf("FRE", "GER"))
        val s1 = createStudent(s, "طالب 1").also { enroll(s, it, "G1-A", today.minusDays(30)) }
        val s2 = createStudent(s, "طالب 2").also { enroll(s, it, "G1-B", today.minusDays(30)) }
        createStudent(s, "طالب 3").also { enroll(s, it, "G1-C", today.minusDays(30)) }
        val group = call(
            "POST", "/api/v1/elective-groups",
            mapOf("academicYearId" to s.yearId, "subjectId" to s.subjects["FRE"], "name" to mapOf("ar" to "فرنسي"), "weeklyPeriods" to 3, "studentIds" to listOf(s1, s2)),
            token,
        ).expect(201)
        val teacher = createStaff(s, "معلمة الفرنسي", "+201000004201", listOf("FRE"))
        val a = call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["FRE"], "electiveGroupId" to group.get("id").asString(), "validFrom" to today.minusDays(30)),
            token,
        ).expect(201)
        assertThat(a.get("className").get("ar").asString()).isEqualTo("فرنسي")
        // The group is for French; assigning German to it is rejected.
        assertThat(
            call(
                "POST", "/api/v1/teaching-assignments",
                mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["GER"], "electiveGroupId" to group.get("id").asString(), "validFrom" to today),
                token,
            ).status,
        ).isEqualTo(422)
        val roster = call("GET", "/api/v1/teaching-assignments/${a.get("id").asString()}/roster", token = token).expect(200)
        assertThat(roster.values().map { it.get("id").asString() }).containsExactlyInAnyOrder(s1, s2)

        val userId = call("GET", "/api/v1/staff/$teacher", token = token).expect(200).get("userId").asString()
        grantRole(token, userId, "teacher", "ASSIGNMENTS", teacher)
        val t = loginOtp("assign-beta", "+201000004201").first
        val visible = call("GET", "/api/v1/students", token = t).expect(200).get("items").values().map { it.get("id").asString() }
        assertThat(visible).containsExactlyInAnyOrder(s1, s2)
        assertThat(call("GET", "/api/v1/staff/$teacher", token = token).expect(200).get("currentWeeklyPeriods").asInt()).isEqualTo(3)
    }
}
