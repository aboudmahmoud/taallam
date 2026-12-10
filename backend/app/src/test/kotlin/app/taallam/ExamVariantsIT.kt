package app.taallam

import app.taallam.testsupport.ExamTest
import org.apache.poi.xssf.usermodel.XSSFWorkbook
import org.apache.poi.xwpf.usermodel.XWPFDocument
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import tools.jackson.databind.JsonNode
import java.io.ByteArrayInputStream
import java.io.ByteArrayOutputStream

/**
 * AT-6.1: three variants of a 20-question Arabic math exam; each variant's answer key matches its permutation (the
 * 1,000-seed property test is `VariantsPropertyTest`). Also the question and exam workflows (R11.3, R12.4), blueprints
 * (R12.1) and imports from Excel and Word (R11.4).
 */
class ExamVariantsIT : ExamTest() {

    @Test
    fun `approved exam has three frozen variants whose keys match their permutations`() {
        val c = examSetup("exv-alpha", 9101)
        val examId = c.exam.get("id").asString()
        assertThat(c.exam.get("status").asString()).isEqualTo("APPROVED")
        assertThat(c.exam.get("questionCount").asInt()).isEqualTo(20)
        assertThat(c.exam.get("totalMarks").decimalValue().toInt()).isEqualTo(12 + 4 + 2 + 3 + 2 + 2 + 4)

        val questions = c.exam.get("sections").values().flatMap { it.get("questions").values() }.associateBy { it.get("id").asString() }
        val variants = call("GET", "/api/v1/exams/$examId/variants", token = c.teacherToken).expect(200).values().toList()
        assertThat(variants.map { it.get("label").asString() }).containsExactly("A", "B", "C")
        assertThat(variants.all { it.get("frozen").asBoolean() }).isTrue()
        variants.forEach { v ->
            val printed = v.get("questions").values().toList()
            val key = v.get("answerKey").values().toList()
            assertThat(printed.map { it.get("number").asInt() }).isEqualTo((1..20).toList())
            // Sections keep their order: the 14 choice questions come first on every variant.
            assertThat(printed.take(14).map { questions.getValue(it.get("examQuestionId").asString()).get("type").asString() }).allMatch { it.endsWith("CHOICE") }
            printed.zip(key).forEach { (q, k) ->
                val source = questions.getValue(q.get("examQuestionId").asString())
                when (source.get("type").asString()) {
                    "SINGLE_CHOICE", "MULTIPLE_CHOICE" -> {
                        val order = q.get("options").values().map { it.asInt() }
                        val correctPrinted = k.get("correct").values().map { it.asInt() }
                        val options = source.get("options").values().toList()
                        assertThat(correctPrinted.map { options[order[it]].get("correct").asBoolean() }).allMatch { it }
                        assertThat(correctPrinted.size).isEqualTo(options.count { it.get("correct").asBoolean() })
                        // "لا شيء مما سبق" is fixed in last place.
                        if (source.get("type").asString() == "SINGLE_CHOICE") assertThat(order.last()).isEqualTo(3)
                    }
                    "MATCHING" -> {
                        val items = q.get("items").values().map { it.asInt() }
                        k.get("sequence").values().map { it.asInt() }.forEachIndexed { left, letter -> assertThat(items[letter]).isEqualTo(left) }
                    }
                    "ORDERING" -> {
                        val items = q.get("items").values().map { it.asInt() }
                        assertThat(k.get("sequence").values().map { items[it.asInt()] }).containsExactly(0, 1, 2)
                    }
                    "TRUE_FALSE" -> assertThat(k.get("answer").get("value").isBoolean).isTrue()
                    "NUMERIC" -> assertThat(k.get("answer").get("value").asInt()).isEqualTo(4)
                }
            }
        }
        assertThat(variants[1].get("questions").toString()).isNotEqualTo(variants[0].get("questions").toString())

        // Approved exams are frozen; the variants stay the same when read again.
        val frozen = call("PUT", "/api/v1/exams/$examId/structure", mapOf("sections" to emptyList<Any>()), c.teacherToken, ifMatch(c.exam))
        assertThat(frozen.status).isEqualTo(409)
        assertThat(frozen.body!!.get("code").asString()).isEqualTo("exam-not-draft")
        assertThat(call("GET", "/api/v1/exams/$examId/variants", token = c.ownerToken).expect(200).toString()).isEqualTo(
            call("GET", "/api/v1/exams/$examId/variants", token = c.teacherToken).expect(200).toString(),
        )
    }

    @Test
    fun `workflow rules question versions blueprints and visibility`() {
        val c = examSetup("exv-beta", 9102, approve = false)
        val math = c.s.subjects.getValue("MATH")
        val examId = c.exam.get("id").asString()

        // A teacher cannot approve; nobody approves their own work.
        val q1 = call("GET", "/api/v1/questions/${c.questionIds[0]}", token = c.teacherToken).expect(200)
        assertThat(call("POST", "/api/v1/questions/${c.questionIds[0]}/review", mapOf("action" to "RETIRE"), c.teacherToken, ifMatch(q1)).status).isEqualTo(200)
        val ownDraft = call("POST", "/api/v1/questions", questionBodies(math)[0], c.ownerToken).expect(201)
        val selfApprove = call("POST", "/api/v1/questions/${ownDraft.get("id").asString()}/review", mapOf("action" to "APPROVE"), c.ownerToken, ifMatch(ownDraft))
        assertThat(selfApprove.status).isEqualTo(422)
        assertThat(selfApprove.body!!.get("code").asString()).isEqualTo("self-approval")
        // The owner's unapproved draft is invisible to the teacher; approved questions of others are visible.
        assertThat(call("GET", "/api/v1/questions/${ownDraft.get("id").asString()}", token = c.teacherToken).status).isEqualTo(404)
        val bank = call("GET", "/api/v1/questions?subjectId=$math&limit=200", token = c.teacherToken).expect(200)
        assertThat(bank.get("items").values().map { it.get("id").asString() }).doesNotContain(ownDraft.get("id").asString()).contains(c.questionIds[1])

        // The exam still holds a retired question: submitting is refused until it is replaced.
        val refused = call("POST", "/api/v1/exams/$examId/review", mapOf("action" to "SUBMIT"), c.teacherToken, ifMatch(c.exam))
        assertThat(refused.status).isEqualTo(409)
        assertThat(refused.body!!.get("code").asString()).isEqualTo("question-retired")

        // Editing an approved question makes version 2 (back to DRAFT); the exam keeps version 1.
        val q2 = call("GET", "/api/v1/questions/${c.questionIds[1]}", token = c.teacherToken).expect(200)
        val body = questionBodies(math)[1].toMutableMap().apply { put("stem", doc("Q2S سؤال معدّل \$2 + 4\$")) }
        val edited = call("PUT", "/api/v1/questions/${c.questionIds[1]}", body, c.teacherToken, ifMatch(q2)).expect(200)
        assertThat(edited.get("versionNumber").asInt()).isEqualTo(2)
        assertThat(edited.get("status").asString()).isEqualTo("DRAFT")
        val inExam = call("GET", "/api/v1/exams/$examId", token = c.teacherToken).expect(200)
            .get("sections").values().flatMap { it.get("questions").values() }.first { it.get("questionId").asString() == c.questionIds[1] }
        assertThat(inExam.get("versionNumber").asInt()).isEqualTo(1)
        assertThat(inExam.get("latestVersionNumber").asInt()).isEqualTo(2)
        assertThat(call("GET", "/api/v1/questions/${c.questionIds[1]}/versions", token = c.teacherToken).expect(200).values()).hasSize(2)
        val inUse = call("DELETE", "/api/v1/questions/${c.questionIds[1]}", token = c.ownerToken)
        assertThat(inUse.status).isEqualTo(409)

        // Blueprint: 6 approved single-choice questions, drawn the same way from the same seed; a shortage is reported.
        var bp = call("POST", "/api/v1/exams", mapOf("title" to mapOf("ar" to "اختبار قصير"), "subjectId" to math, "gradeNodeId" to c.s.grades["G1"], "durationMin" to 20), c.teacherToken).expect(201)
        val rules = listOf(mapOf("type" to "SINGLE_CHOICE", "count" to 6, "marks" to 2), mapOf("type" to "TRUE_FALSE", "count" to 1))
        bp = call("POST", "/api/v1/exams/${bp.get("id").asString()}/blueprint", mapOf("rules" to rules, "seed" to 777), c.teacherToken, ifMatch(bp)).expect(200)
        val first = bp.get("sections").values().flatMap { it.get("questions").values().map { q -> q.get("questionId").asString() } }
        assertThat(first).hasSize(7)
        assertThat(bp.get("sections").values().map { it.get("title").get("ar").asString() }).containsExactly("اختر الإجابة الصحيحة", "ضع علامة (✓) أمام العبارة الصحيحة وعلامة (✗) أمام الخاطئة")
        assertThat(bp.get("totalMarks").decimalValue().toInt()).isEqualTo(13)
        bp = call("POST", "/api/v1/exams/${bp.get("id").asString()}/blueprint", mapOf("rules" to rules, "seed" to 777), c.teacherToken, ifMatch(bp)).expect(200)
        assertThat(bp.get("sections").values().flatMap { it.get("questions").values().map { q -> q.get("questionId").asString() } }).isEqualTo(first)
        val short = call("POST", "/api/v1/exams/${bp.get("id").asString()}/blueprint", mapOf("rules" to listOf(mapOf("type" to "ESSAY", "count" to 5))), c.teacherToken, ifMatch(bp))
        assertThat(short.status).isEqualTo(422)
        assertThat(short.body!!.get("code").asString()).isEqualTo("blueprint-short")

        // Submit → return with a note → resubmit → approve; the author cannot approve.
        bp = call("POST", "/api/v1/exams/${bp.get("id").asString()}/review", mapOf("action" to "SUBMIT"), c.teacherToken, ifMatch(bp)).expect(200)
        assertThat(call("POST", "/api/v1/exams/${bp.get("id").asString()}/review", mapOf("action" to "APPROVE"), c.teacherToken, ifMatch(bp)).status).isEqualTo(403)
        bp = call("POST", "/api/v1/exams/${bp.get("id").asString()}/review", mapOf("action" to "RETURN", "note" to "زد سؤالًا مقاليًا"), c.ownerToken, ifMatch(bp)).expect(200)
        assertThat(bp.get("status").asString()).isEqualTo("DRAFT")
        assertThat(bp.get("reviewNote").asString()).isEqualTo("زد سؤالًا مقاليًا")
        bp = call("POST", "/api/v1/exams/${bp.get("id").asString()}/review", mapOf("action" to "SUBMIT"), c.teacherToken, ifMatch(bp)).expect(200)
        bp = call("POST", "/api/v1/exams/${bp.get("id").asString()}/review", mapOf("action" to "APPROVE"), c.ownerToken, ifMatch(bp)).expect(200)
        assertThat(bp.get("status").asString()).isEqualTo("APPROVED")

        // A template copy is a new draft with the same questions.
        val copy = call("POST", "/api/v1/exams/${bp.get("id").asString()}/copy", mapOf("asTemplate" to true), c.teacherToken).expect(201)
        assertThat(copy.get("status").asString()).isEqualTo("DRAFT")
        assertThat(copy.get("isTemplate").asBoolean()).isTrue()
        assertThat(copy.get("sections").values().flatMap { it.get("questions").values().map { q -> q.get("questionId").asString() } }).isEqualTo(first)
    }

    @Test
    fun `questions import from the word template and from excel`() {
        provision("exv-gamma", "+201000009103")
        val (token, _) = loginOtp("exv-gamma", "+201000009103")
        val s = setupSchool(token, gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        val math = s.subjects.getValue("MATH")

        // The template itself is a valid file with four example questions.
        val (status, template) = getBytes("/api/v1/questions/import/word-template", token)
        assertThat(status).isEqualTo(200)
        val fileId = upload(token, "questions.docx", "application/vnd.openxmlformats-officedocument.wordprocessingml.document", template)
        val dry = call("POST", "/api/v1/questions/import/word", mapOf("fileId" to fileId, "subjectId" to math), token).expect(200)
        assertThat(dry.get("questions").asInt()).isEqualTo(4)
        assertThat(dry.get("problems").values()).isEmpty()
        assertThat(dry.get("committed").asBoolean()).isFalse()
        val done = call("POST", "/api/v1/questions/import/word", mapOf("fileId" to fileId, "subjectId" to math, "commit" to true), token).expect(200)
        assertThat(done.get("createdIds").values()).hasSize(4)
        val first = call("GET", "/api/v1/questions/${done.get("createdIds").get(0).asString()}", token = token).expect(200)
        assertThat(first.get("type").asString()).isEqualTo("SINGLE_CHOICE")
        assertThat(first.get("source").asString()).isEqualTo("IMPORT")
        assertThat(first.get("stem").toString()).contains("mathInline").contains("\\\\frac{1}{2}")
        val essay = call("GET", "/api/v1/questions/${done.get("createdIds").get(3).asString()}", token = token).expect(200)
        assertThat(essay.get("rubric").get("criteria").values()).hasSize(2)

        // A broken file reports every problem and saves nothing.
        val broken = XWPFDocument(ByteArrayInputStream(template)).use { doc ->
            val ps = doc.paragraphs
            // Mark the correct option of question 1 as a plain option: no correct answer left.
            ps.first { it.getStyleID() == "TaallamCorrect" }.setStyle("TaallamOption")
            ByteArrayOutputStream().also { doc.write(it) }.toByteArray()
        }
        val brokenId = upload(token, "broken.docx", "application/vnd.openxmlformats-officedocument.wordprocessingml.document", broken)
        val report = call("POST", "/api/v1/questions/import/word", mapOf("fileId" to brokenId, "subjectId" to math, "commit" to true), token).expect(200)
        assertThat(report.get("committed").asBoolean()).isFalse()
        assertThat(report.get("problems").values().map { it.get("question").asInt() }).containsExactly(1)

        // Excel: one row per question, with an invalid row reported.
        val headers = listOf("subjectCode", "type", "stem", "optionA", "optionB", "optionC", "correct", "answer", "marks", "difficulty")
        val xlsx = XSSFWorkbook().use { wb ->
            val sheet = wb.createSheet("الأسئلة")
            sheet.createRow(0).also { r -> headers.forEachIndexed { i, h -> r.createCell(i).setCellValue(h) } }
            listOf(
                listOf("MATH", "SINGLE_CHOICE", "ناتج \$3 \\times 4\$", "12", "7", "34", "أ", null, "1", "2"),
                listOf("MATH", "صح وخطأ", "الصفر عدد زوجي", null, null, null, null, "صح", "1", "1"),
                listOf("MATH", "NUMERIC", "نصف العدد ٩", null, null, null, null, "4.5 ± 0.01", "2", "3"),
                listOf("MATH", "SINGLE_CHOICE", "سؤال بلا إجابة صحيحة", "1", "2", null, null, null, "1", "2"),
            ).forEachIndexed { i, row -> sheet.createRow(i + 1).also { r -> row.forEachIndexed { c, v -> if (v != null) r.createCell(c).setCellValue(v) } } }
            ByteArrayOutputStream().also { wb.write(it) }.toByteArray()
        }
        val xlsxId = upload(token, "questions.xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", xlsx)
        val run = call("POST", "/api/v1/imports", mapOf("entity" to "QUESTIONS", "fileId" to xlsxId, "dryRun" to true), token).expect(202)
        awaitJob(token, run.get("jobId")?.asString() ?: run.get("id").asString())
        val commit = call("POST", "/api/v1/imports/${run.get("id").asString()}/commit", mapOf("skipInvalidRows" to true), token).expect(202)
        awaitJob(token, commit.get("jobId")?.asString() ?: commit.get("id").asString())
        val xlsxReport = call("GET", "/api/v1/imports/${commit.get("id").asString()}/report", token = token).expect(200)
        assertThat(xlsxReport.toString()).contains("options")
        val imported = call("GET", "/api/v1/questions?subjectId=$math&limit=200", token = token).expect(200).get("items").values()
            .filter { it.get("source").asString() == "IMPORT" }
        assertThat(imported).hasSize(4 + 3)
        val numeric = imported.first { it.get("type").asString() == "NUMERIC" && it.get("stem").toString().contains("نصف") }
        assertThat(numeric.get("answerSpec").get("value").decimalValue().toString()).isEqualTo("4.5")
        assertThat(imported.first { it.get("type").asString() == "TRUE_FALSE" && it.get("stem").toString().contains("الصفر") }.get("answerSpec").get("value").asBoolean()).isTrue()
        val choice: JsonNode = imported.first { it.get("stem").toString().contains("times") }
        assertThat(choice.get("options").get(0).get("correct").asBoolean()).isTrue()
    }
}
