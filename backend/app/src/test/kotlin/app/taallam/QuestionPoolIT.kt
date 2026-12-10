package app.taallam

import app.taallam.testsupport.ExamTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test

/** R14.4 question pools: sets of one subject's questions that a blueprint draws from. */
class QuestionPoolIT : ExamTest() {
    @Test
    fun `an exam is drawn from a pool only`() {
        val e = examSetup("pools", 3301)
        val math = e.s.subjects.getValue("MATH")
        val six = e.questionIds.take(6)
        fun body(name: String, ids: List<String>) = mapOf("subjectId" to math, "name" to mapOf("ar" to name), "questionIds" to ids)

        val pool = call("POST", "/api/v1/question-pools", body("مجموعة الجمع", six), e.teacherToken).expect(201)
        assertThat(pool.get("questionIds").values().map { it.asString() }).containsExactlyElementsOf(six)
        assertThat(pool.get("approved").asInt()).isEqualTo(6)
        val id = pool.get("id").asString()
        assertThat(call("GET", "/api/v1/question-pools?subjectId=$math", token = e.ownerToken).expect(200).values().single().get("canEdit").asBoolean()).isTrue()

        // The blueprint takes questions of the pool and nothing else, and says when the pool is too small.
        val exam = call(
            "POST", "/api/v1/exams",
            mapOf("title" to mapOf("ar" to "اختبار من مجموعة"), "subjectId" to math, "gradeNodeId" to e.s.grades["G1"], "academicYearId" to e.s.yearId, "durationMin" to 30, "mode" to "ONLINE"), e.teacherToken,
        ).expect(201)
        val examId = exam.get("id").asString()
        val short = call("POST", "/api/v1/exams/$examId/blueprint", mapOf("rules" to listOf(mapOf("poolId" to id, "count" to 7))), e.teacherToken, ifMatch(exam))
        assertThat(short.status).isEqualTo(422)
        assertThat(short.body!!.get("code").asString()).isEqualTo("blueprint-short")
        val drawn = call("POST", "/api/v1/exams/$examId/blueprint", mapOf("rules" to listOf(mapOf("poolId" to id, "count" to 4))), e.teacherToken, ifMatch(exam)).expect(200)
        val picked = drawn.get("sections").values().flatMap { it.get("questions").values() }.map { it.get("questionId").asString() }
        assertThat(picked).hasSize(4).isSubsetOf(six)

        // Changes need the live version; the pool keeps its subject; unknown questions are refused.
        val changed = call("PUT", "/api/v1/question-pools/$id", body("مجموعة الجمع", six.take(2)), e.teacherToken, ifMatch(pool)).expect(200)
        assertThat(changed.get("questionIds").size()).isEqualTo(2)
        assertThat(call("PUT", "/api/v1/question-pools/$id", body("قديم", six), e.teacherToken, ifMatch(pool)).status).isEqualTo(412)
        assertThat(call("POST", "/api/v1/question-pools", body("خطأ", listOf(id)), e.teacherToken).status).isEqualTo(404)

        // Another institution sees nothing of it; a teacher cannot change the department's pool.
        val other = examSetup("pools-other", 3302, approve = false)
        assertThat(call("GET", "/api/v1/question-pools/$id", token = other.ownerToken).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/question-pools", token = other.ownerToken).expect(200).size()).isZero()
        assertThat(call("POST", "/api/v1/question-pools", mapOf("subjectId" to other.s.subjects["MATH"], "name" to mapOf("ar" to "x"), "questionIds" to six.take(1)), other.ownerToken).status).isEqualTo(404)
        val office = call("POST", "/api/v1/question-pools", body("مجموعة القسم", six), e.ownerToken).expect(201)
        val locked = call("DELETE", "/api/v1/question-pools/${office.get("id").asString()}", token = e.teacherToken)
        assertThat(locked.body!!.get("code").asString()).isEqualTo("pool-read-only")
        call("DELETE", "/api/v1/question-pools/$id", token = e.teacherToken).expect(204)
        assertThat(call("GET", "/api/v1/question-pools/$id", token = e.teacherToken).status).isEqualTo(404)
    }
}
