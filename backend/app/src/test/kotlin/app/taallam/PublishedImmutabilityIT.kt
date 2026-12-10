package app.taallam

import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.dao.DataAccessException
import org.springframework.jdbc.core.JdbcTemplate
import java.math.BigDecimal
import java.time.LocalDate
import java.util.UUID

/**
 * AT-7.4: once a batch is published, its marks cannot be changed or deleted with SQL, not even by the application's
 * own database role; only the audited amendment path (which sets `taallam.mark_amendment` for its transaction) can.
 */
class PublishedImmutabilityIT : SchoolTest() {
    @Autowired lateinit var tx: TenantTransactions
    @Autowired lateinit var jdbc: JdbcTemplate

    @Test
    fun `a direct update or delete of a published mark is rejected by the trigger`() {
        val code = "immutable"
        provision(code, "+201000007301")
        val (owner, _) = loginOtp(code, "+201000007301")
        val today = LocalDate.now()
        val s = setupSchool(owner, yearStart = today.minusDays(30), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val teacher = createStaff(s, "المعلمة منى", "+2010730009", listOf("MATH"))
        call(
            "POST", "/api/v1/teaching-assignments",
            mapOf("academicYearId" to s.yearId, "teacherId" to teacher, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes["G1-A"], "validFrom" to today.minusDays(30)),
            owner,
        ).expect(201)
        val teacherUser = call("GET", "/api/v1/staff/$teacher", token = owner).expect(200).get("userId").asString()
        grantRole(owner, teacherUser, "teacher", "ASSIGNMENTS", teacher)
        val teacherToken = loginOtp(code, "+2010730009").first
        val students = listOf("سارة أحمد", "علي حسن").map { n -> createStudent(s, n).also { enroll(s, it, "G1-A", today.minusDays(20)) } }
        val assignment = call("GET", "/api/v1/teaching-assignments?teacherId=$teacher", token = owner).expect(200).get(0).get("id").asString()
        val period = call("GET", "/api/v1/academic-years/${s.yearId}/grading-periods", token = owner).expect(200).values().first {
            !LocalDate.parse(it.get("startsOn").asString()).isAfter(today) && !LocalDate.parse(it.get("endsOn").asString()).isBefore(today)
        }.get("id").asString()

        val a = call(
            "POST", "/api/v1/assessments",
            mapOf("teachingAssignmentId" to assignment, "categoryKey" to "QUIZ", "gradingPeriodId" to period, "title" to mapOf("ar" to "اختبار قصير"), "heldOn" to today, "maxMarks" to 10),
            teacherToken,
        ).expect(201).get("id").asString()
        call("PUT", "/api/v1/assessments/$a/marks", listOf(mapOf("studentId" to students[0], "value" to 7), mapOf("studentId" to students[1], "value" to 9)), teacherToken).expect(200)
        val tenant = tenancy.findTenantIdByCode(code)!!
        val markId = tx.asSystem(tenant) { jdbc.queryForObject("select id from grading.mark where student_id = ?::uuid", UUID::class.java, students[0])!! }

        // Before publishing, SQL may change a mark (the application does so through the grid).
        tx.asSystem(tenant) { jdbc.update("update grading.mark set comment = 'draft note' where id = ?", markId) }

        call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "SUBMIT"), teacherToken).expect(200)
        call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "APPROVE"), owner).expect(200)
        call("POST", "/api/v1/assessments/$a/workflow", mapOf("action" to "PUBLISH"), owner).expect(200)

        assertThatThrownBy { tx.asSystem(tenant) { jdbc.update("update grading.mark set value = 10 where id = ?", markId) } }
            .isInstanceOf(DataAccessException::class.java).hasMessageContaining("published")
        assertThatThrownBy { tx.asSystem(tenant) { jdbc.update("update grading.mark set special = 'ABS', value = null where id = ?", markId) } }
            .isInstanceOf(DataAccessException::class.java)
        assertThatThrownBy { tx.asSystem(tenant) { jdbc.update("delete from grading.mark where id = ?", markId) } }
            .isInstanceOf(DataAccessException::class.java)
        // The amendment flag is transaction-local: setting it in one transaction does not open the next.
        tx.asSystem(tenant) { jdbc.queryForObject("select set_config('taallam.mark_amendment', 'on', true)", String::class.java) }
        assertThatThrownBy { tx.asSystem(tenant) { jdbc.update("update grading.mark set value = 10 where id = ?", markId) } }
            .isInstanceOf(DataAccessException::class.java)
        assertThat(tx.asSystem(tenant) { jdbc.queryForObject("select value from grading.mark where id = ?", BigDecimal::class.java, markId) }).isEqualByComparingTo("7")

        // The grid refuses too, and the amendment path works and is recorded.
        assertThat(call("PUT", "/api/v1/assessments/$a/marks", listOf(mapOf("studentId" to students[0], "value" to 8)), teacherToken).status).isEqualTo(409)
        call("POST", "/api/v1/marks/$markId/amendments", mapOf("newValue" to 8, "reason" to "خطأ في رصد الدرجة"), owner).expect(201)
        assertThat(tx.asSystem(tenant) { jdbc.queryForObject("select value from grading.mark where id = ?", BigDecimal::class.java, markId) }).isEqualByComparingTo("8")
        assertThat(call("GET", "/api/v1/marks/$markId/history", token = owner).expect(200).single().get("oldValue").decimalValue()).isEqualByComparingTo("7")
        // A teacher's amendment waits for a reviewer and changes nothing until approved.
        val pending = call("POST", "/api/v1/marks/$markId/amendments", mapOf("newValue" to 9, "reason" to "إعادة جمع الدرجات"), teacherToken).expect(201)
        assertThat(pending.get("status").asString()).isEqualTo("PENDING")
        assertThat(tx.asSystem(tenant) { jdbc.queryForObject("select value from grading.mark where id = ?", BigDecimal::class.java, markId) }).isEqualByComparingTo("8")
        assertThat(call("POST", "/api/v1/mark-amendments/${pending.get("id").asString()}/decision", mapOf("approve" to true), teacherToken).status).isIn(404, 422)
        call("POST", "/api/v1/mark-amendments/${pending.get("id").asString()}/decision", mapOf("approve" to true), owner).expect(200)
        assertThat(tx.asSystem(tenant) { jdbc.queryForObject("select value from grading.mark where id = ?", BigDecimal::class.java, markId) }).isEqualByComparingTo("9")
    }
}
