package app.taallam

import app.taallam.ai.internal.PiiScrubber
import app.taallam.testsupport.AddonTest
import app.taallam.testsupport.FakeAi
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired

/**
 * AT-12.AI: generated questions are saved as DRAFT with source AI and stay out of every exam until a person approves
 * them; what is sent to the model holds no student data; nothing is sent before the institution accepts the terms.
 */
class AiQuestionDraftIT : AddonTest() {
    @Autowired lateinit var ai: FakeAi

    @Test
    fun `AI drafts wait for a person`() {
        val a = addonSchool("ad-ai", 1210)
        val tenantId = tenancy.findTenantIdByCode(a.code)!!
        val math = a.s.subjects.getValue("MATH")
        val (teacher, teacherToken) = staffWith(a, "+201012100009", "أ. ماجد", "teacher", "ASSIGNMENTS")
        call("POST", "/api/v1/teaching-assignments", mapOf("academicYearId" to a.s.yearId, "teacherId" to teacher, "subjectId" to math, "classSectionId" to a.s.classes["G1-A"], "validFrom" to a.today.minusDays(30)), a.owner).expect(201)
        val syllabus = call(
            "POST", "/api/v1/syllabi",
            mapOf(
                "subjectId" to math, "gradeNodeId" to a.s.grades["G1"], "academicYearId" to a.s.yearId,
                "units" to listOf(
                    mapOf(
                        "code" to "U1", "title" to name("الأعداد"),
                        "lessons" to listOf(
                            mapOf(
                                "code" to "L1", "title" to name("الجمع (للاستفسار 01012345678)"), "plannedPeriods" to 2,
                                "objectives" to listOf(mapOf("code" to "O1", "text" to name("يجمع عددين"), "bloomLevel" to "APPLY")),
                            ),
                        ),
                    ),
                ),
            ),
            a.owner,
        ).expect(201)
        val lesson = syllabus.get("units").get(0).get("lessons").get(0).get("id").asString()
        fun ask(token: String = teacherToken, count: Int = 3) = call("POST", "/api/v1/questions/ai-drafts", mapOf("lessonId" to lesson, "count" to count, "language" to "ar", "types" to listOf("SINGLE_CHOICE", "TRUE_FALSE")), token)

        // Off by default; switched on it still needs the owner's agreement.
        assertThat(ask().status).isEqualTo(404)
        tenants.setFlags(tenantId, mapOf("ai" to true))
        assertThat(code(ask())).isEqualTo("ai-agreement-required")
        assertThat(call("PUT", "/api/v1/ai/settings", mapOf("termsVersion" to "2026-12"), teacherToken).status).isEqualTo(403)
        assertThat(code(call("PUT", "/api/v1/ai/settings", mapOf("termsVersion" to "1999"), a.owner))).isEqualTo("terms-outdated")
        assertThat(call("PUT", "/api/v1/ai/settings", mapOf("termsVersion" to "2026-12", "dailyLimit" to 1), a.owner).expect(200).get("accepted").asBoolean()).isTrue()
        assertThat(ai.sent).isEmpty()

        fun draft(type: String, stem: String, options: String = "[]", truth: Boolean = false) =
            """{"type":"$type","difficulty":2,"bloomLevel":"APPLY","objectiveCode":"O1","stem":"$stem","options":$options,"trueFalseAnswer":$truth,"numericAnswer":0,"acceptedAnswers":[],"blanks":[],"pairs":[],"orderedItems":[]}"""
        ai.answer = """{"questions":[
            ${draft("SINGLE_CHOICE", "ما ناتج \$2+3\$؟", """[{"text":"5","correct":true},{"text":"6","correct":false},{"text":"4","correct":false},{"text":"7","correct":false}]""")},
            ${draft("SINGLE_CHOICE", "سؤال بإجابتين", """[{"text":"1","correct":true},{"text":"2","correct":true}]""")},
            ${draft("TRUE_FALSE", "مجموع ١ و١ يساوي ٢", truth = true)}]}"""
        val job = awaitJob(teacherToken, ask().expect(202).get("id").asString())
        assertThat(job.get("status").asString()).withFailMessage(job.toString()).isEqualTo("SUCCEEDED")
        assertThat(job.get("result").get("created").asInt()).isEqualTo(2)
        assertThat(job.get("result").get("dropped").asInt()).isEqualTo(1)

        // What left the server: the lesson, and nobody's data.
        val sent = ai.sent.single()
        assertThat(sent).contains("يجمع عددين").contains("الجمع")
        assertThat(sent).doesNotContain("01012345678").doesNotContain("ليلى").doesNotContain("آدم").doesNotContain("ماجد").doesNotContain(a.pupil).doesNotContain("School").doesNotContain(tenantId.toString())

        val id = job.get("result").get("questionIds").get(0).asString()
        val q = call("GET", "/api/v1/questions/$id", token = teacherToken).expect(200)
        assertThat(q.get("status").asString() to q.get("source").asString()).isEqualTo("DRAFT" to "AI")
        assertThat(q.get("stem").toString()).contains("mathInline")

        // Not into an exam, not even by its author, until someone else approves it.
        val exam = call("POST", "/api/v1/exams", mapOf("title" to name("اختبار"), "subjectId" to math, "gradeNodeId" to a.s.grades["G1"], "academicYearId" to a.s.yearId, "durationMin" to 30, "variantCount" to 1, "mode" to "PAPER", "heldOn" to a.today.plusDays(5)), teacherToken).expect(201)
        fun version(n: tools.jackson.databind.JsonNode) = mapOf("If-Match" to "\"${n.get("version").asLong()}\"")
        fun use() = call("PUT", "/api/v1/exams/${exam.get("id").asString()}/structure", mapOf("sections" to listOf(mapOf("title" to name("أول"), "questions" to listOf(mapOf("questionId" to id))))), teacherToken, version(exam))
        assertThat(code(use())).isEqualTo("ai-question-not-approved")
        call("POST", "/api/v1/questions/$id/review", mapOf("action" to "APPROVE"), a.owner, version(q)).expect(200)
        use().expect(200)

        assertThat(code(ask())).isEqualTo("ai-daily-limit")
        assertThat(call("DELETE", "/api/v1/ai/settings", token = a.owner).status).isEqualTo(204)
        assertThat(code(ask())).isEqualTo("ai-agreement-required")
        assertThat(ai.sent).hasSize(1)
    }

    @Test
    fun `personal identifiers are removed from text and numbers of a lesson are not`() {
        assertThat(PiiScrubber.clean("اتصل ٠١٠١٢٣٤٥٦٧٨ أو +20 101 234 5678 أو a.b@school.edu.eg، قومي 30101011234567"))
            .isEqualTo("اتصل [removed] أو [removed] أو [removed]، قومي [removed]")
        assertThat(PiiScrubber.clean("احسب 1250 + 3400 وقرّب 3.14159265 إلى منزلتين")).isEqualTo("احسب 1250 + 3400 وقرّب 3.14159265 إلى منزلتين")
    }
}
