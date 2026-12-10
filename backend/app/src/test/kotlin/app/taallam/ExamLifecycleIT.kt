package app.taallam

import app.taallam.assessment.internal.OnlineExamService
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.ExamSetup
import app.taallam.testsupport.ExamTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import tools.jackson.databind.JsonNode
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.time.temporal.ChronoUnit

/**
 * AT-7.2: an online exam taken from a mobile client simulator (device id, local journal with sequence numbers, replay
 * after reconnecting) → auto-grading and essay marking → teacher submits, supervisor approves, administrator publishes
 * → the parent appeals → another teacher re-marks → accepted → totals, rank and the report card revision are updated,
 * and the audit trail holds every step.
 */
class ExamLifecycleIT : ExamTest() {
    @Autowired lateinit var online: OnlineExamService
    @Autowired lateinit var tx: TenantTransactions
    @Autowired lateinit var jdbc: JdbcTemplate

    private class Class7(
        val x: ExamSetup, val code: String, val students: List<String>, val studentTokens: List<String>, val parentToken: String,
        val teacher2Id: String, val teacher2Token: String, val assignment: String, val monthPeriod: String,
    )

    private fun setup(code: String, base: Int): Class7 {
        val x = examSetup(code, base, mode = "BOTH")
        val s = x.s
        val today = LocalDate.now()
        val studentRole = call("GET", "/api/v1/roles", token = x.ownerToken).expect(200).values().first { it.get("key").asString() == "student" }.get("id").asString()
        val names = listOf("أحمد محمود", "مريم حسن", "يوسف علي")
        val students = ArrayList<String>()
        val tokens = ArrayList<String>()
        names.forEachIndexed { i, n ->
            val id = createStudent(s, n)
            enroll(s, id, "G1-A", today.minusDays(20))
            val phone = "+2010${base}00${i + 1}1"
            call(
                "POST", "/api/v1/users",
                mapOf("displayName" to n, "phone" to phone, "personType" to "STUDENT", "personId" to id, "roles" to listOf(mapOf("roleId" to studentRole, "scopeType" to "SELF", "scopeId" to id))),
                x.ownerToken,
            ).expect(201)
            students += id
            tokens += loginOtp(code, phone).first
        }
        val parentPhone = "+2010${base}0077"
        call("POST", "/api/v1/students/${students[0]}/guardians", mapOf("guardian" to mapOf("fullName" to mapOf("ar" to "والدة أحمد"), "phone" to parentPhone), "relation" to "MOTHER", "isPrimary" to true), x.ownerToken).expect(201)
        val teacher2 = createStaff(s, "المعلم كريم", "+2010${base}0008", listOf("MATH"))
        val t2User = call("GET", "/api/v1/staff/$teacher2", token = x.ownerToken).expect(200).get("userId").asString()
        grantRole(x.ownerToken, t2User, "teacher", "ASSIGNMENTS", teacher2)
        val assignment = call("GET", "/api/v1/teaching-assignments?teacherId=${x.teacherId}", token = x.ownerToken).expect(200).values()
            .first { it.get("classSectionId").asString() == s.classes["G1-A"] }.get("id").asString()
        val month = call("GET", "/api/v1/academic-years/${s.yearId}/grading-periods", token = x.ownerToken).expect(200).values().first {
            !LocalDate.parse(it.get("startsOn").asString()).isAfter(today) && !LocalDate.parse(it.get("endsOn").asString()).isBefore(today)
        }.get("id").asString()
        return Class7(x, code, students, tokens, loginOtp(code, parentPhone).first, teacher2, loginOtp(code, "+2010${base}0008").first, assignment, month)
    }

    /** The right response for every printed question of a variant, from its answer key. */
    private fun correctAnswers(key: JsonNode): Map<String, Map<String, Any?>> = key.values().associate { k ->
        val type = k.get("type").asString()
        val ints = { name: String -> k.get(name).values().map { it.asInt() } }
        k.get("examQuestionId").asString() to when (type) {
            "SINGLE_CHOICE", "MULTIPLE_CHOICE" -> mapOf("keys" to ints("correct").map { it.toString() })
            "TRUE_FALSE" -> mapOf("value" to k.get("answer").get("value").asBoolean())
            "MATCHING" -> mapOf("pairs" to ints("sequence").withIndex().associate { (left, right) -> left.toString() to right })
            "ORDERING" -> mapOf("order" to ints("sequence"))
            "NUMERIC" -> mapOf("number" to k.get("answer").get("value").asInt())
            else -> mapOf("text" to "نوحّد المقامات: ١/٢ = ٣/٦ و ١/٣ = ٢/٦ فيكون الناتج ٥/٦")
        }
    }

    private fun save(token: String, attempt: String, device: String, items: List<Map<String, Any?>>) =
        call("POST", "/api/v1/attempts/$attempt/answers", items, token, mapOf("X-Device-Id" to device))

    private fun audit(token: String, action: String): Int =
        call("GET", "/api/v1/audit-events?action=$action&limit=200", token = token).expect(200).get("items").size()

    @Test
    fun `online exam to published result, appeal, re-mark and new report card revision`() {
        val c = setup("lifecycle", 71)
        val x = c.x
        val examId = x.exam.get("id").asString()
        val now = Instant.now()

        // Teacher: the gradebook assessment and the sitting that feeds it.
        val assessment = call(
            "POST", "/api/v1/assessments",
            mapOf("teachingAssignmentId" to c.assignment, "categoryKey" to "MONTHLY", "gradingPeriodId" to c.monthPeriod, "title" to mapOf("ar" to "امتحان الشهر الأول"),
                "heldOn" to LocalDate.now(), "maxMarks" to 20, "examId" to examId),
            x.teacherToken,
        ).expect(201)
        val assessmentId = assessment.get("id").asString()
        val sitting = call(
            "POST", "/api/v1/exams/$examId/sittings",
            mapOf("assessmentId" to assessmentId, "classIds" to listOf(x.s.classes["G1-A"]), "windowStart" to now.minusSeconds(60), "windowEnd" to now.plus(2, ChronoUnit.HOURS),
                "showResultsAt" to now.minusSeconds(1)),
            x.teacherToken,
        ).expect(201)
        val sittingId = sitting.get("id").asString()
        assertThat(sitting.get("durationMinutes").asInt()).isEqualTo(60)
        // A G1-B class is not offered the sitting; paper-only exams cannot be scheduled online.
        assertThat(call("GET", "/api/v1/me/exams", token = c.studentTokens[0]).expect(200).values().map { it.get("id").asString() }).containsExactly(sittingId)

        // The parent sees their child's exam, without a way into it; another family's child does not exist for them.
        val child = call("GET", "/api/v1/students/${c.students[0]}/exams", token = c.parentToken).expect(200).single()
        assertThat(child.get("id").asString()).isEqualTo(sittingId)
        assertThat(child.get("myAttemptId")?.isNull ?: true).isTrue()
        assertThat(call("GET", "/api/v1/students/${c.students[1]}/exams", token = c.parentToken).status).isEqualTo(404)

        // ── Student 1 on a phone (mobile client simulator).
        val phone = "android-7f3a"
        val paper = call("POST", "/api/v1/sittings/$sittingId/attempts", mapOf("deviceId" to phone, "clientTime" to now), c.studentTokens[0]).expect(201)
        val attempt = paper.get("attemptId").asString()
        val label = paper.get("variantLabel").asString()
        val questions = paper.get("sections").values().flatMap { it.get("questions").values() }
        assertThat(questions).hasSize(20)
        assertThat(paper.toString()).doesNotContain("\"correct\"") // no key on the student's paper
        assertThat(Instant.parse(paper.get("deadlineAt").asString())).isBetween(now.plus(59, ChronoUnit.MINUTES), now.plus(61, ChronoUnit.MINUTES))
        // Single active session: a laptop cannot open the same attempt.
        assertThat(call("POST", "/api/v1/sittings/$sittingId/attempts", mapOf("deviceId" to "laptop"), c.studentTokens[0]).status).isEqualTo(409)

        val key = call("GET", "/api/v1/exams/$examId/variants", token = x.teacherToken).expect(200).values().first { it.get("label").asString() == label }.get("answerKey")
        val answers = correctAnswers(key)
        val ids = questions.map { it.get("examQuestionId").asString() }
        // The local journal: a wrong first answer to Q1 (seq 1), then the right one (seq 2), sent in a batch.
        val typeOf = questions.associate { it.get("examQuestionId").asString() to it.get("type").asString() }
        val q1 = ids.first { typeOf[it] == "SINGLE_CHOICE" }
        val essay = ids.single { typeOf[it] == "ESSAY" }
        val wrongQ1 = mapOf("keys" to listOf(((answers.getValue(q1)["keys"] as List<*>).single().toString().toInt() + 1).mod(4).toString()))
        val first = save(c.studentTokens[0], attempt, phone, listOf(
            mapOf("examQuestionId" to q1, "clientSeq" to 1, "clientSavedAt" to now, "response" to wrongQ1),
            mapOf("examQuestionId" to q1, "clientSeq" to 2, "clientSavedAt" to now.plusSeconds(1), "response" to answers.getValue(q1)),
        )).expect(202)
        assertThat(first.get("acknowledged").get(q1).asLong()).isEqualTo(2)
        // Reconnecting, the phone replays an older journal entry: it must not overwrite the newer answer.
        assertThat(save(c.studentTokens[0], attempt, phone, listOf(mapOf("examQuestionId" to q1, "clientSeq" to 1, "clientSavedAt" to now, "response" to wrongQ1)))
            .expect(202).get("acknowledged").get(q1).asLong()).isEqualTo(2)
        // Everything but the essay, in two batches, with a focus-loss event in between.
        var seq = 10L
        ids.filter { it != q1 && it != essay }.chunked(9).forEach { chunk ->
            save(c.studentTokens[0], attempt, phone, chunk.map { mapOf("examQuestionId" to it, "clientSeq" to seq++, "clientSavedAt" to Instant.now(), "response" to answers.getValue(it)) }).expect(202)
        }
        call("POST", "/api/v1/attempts/$attempt/events", listOf(mapOf("kind" to "APP_BACKGROUNDED", "at" to Instant.now()), mapOf("kind" to "FOCUS_RETURNED", "at" to Instant.now())), c.studentTokens[0], mapOf("X-Device-Id" to phone)).expect(204)
        // Resuming shows the saved answers.
        val resumed = call("GET", "/api/v1/attempts/$attempt", token = c.studentTokens[0]).expect(200)
        assertThat(resumed.get("sections").values().flatMap { it.get("questions").values() }.count { it.get("savedResponse") != null && !it.get("savedResponse").isNull }).isEqualTo(19)
        // Submit carries the last unacknowledged journal entry (the essay).
        val submitted = call("POST", "/api/v1/attempts/$attempt/submit", listOf(mapOf("examQuestionId" to essay, "clientSeq" to 99, "clientSavedAt" to Instant.now(), "response" to answers.getValue(essay))), c.studentTokens[0], mapOf("X-Device-Id" to phone)).expect(200)
        assertThat(submitted.get("status").asString()).isEqualTo("SUBMITTED")
        assertThat(submitted.get("answered").asInt()).isEqualTo(20)
        // Submitting again is harmless.
        assertThat(call("POST", "/api/v1/attempts/$attempt/submit", null, c.studentTokens[0]).expect(200).get("status").asString()).isEqualTo("SUBMITTED")
        assertThat(save(c.studentTokens[0], attempt, phone, listOf(mapOf("examQuestionId" to q1, "clientSeq" to 500, "clientSavedAt" to Instant.now(), "response" to wrongQ1))).status).isEqualTo(409)

        // ── Student 3 starts, answers one question and leaves: the sweeper submits after the deadline and grace.
        val p3 = call("POST", "/api/v1/sittings/$sittingId/attempts", mapOf("deviceId" to "tablet-9"), c.studentTokens[2]).expect(201)
        val key3 = correctAnswers(call("GET", "/api/v1/exams/$examId/variants", token = x.teacherToken).expect(200).values().first { it.get("label").asString() == p3.get("variantLabel").asString() }.get("answerKey"))
        val firstQ3 = p3.get("sections").values().flatMap { it.get("questions").values() }.first { it.get("type").asString() == "SINGLE_CHOICE" }
        save(c.studentTokens[2], p3.get("attemptId").asString(), "tablet-9", listOf(mapOf("examQuestionId" to firstQ3.get("examQuestionId").asString(), "clientSeq" to 1, "clientSavedAt" to Instant.now(), "response" to key3.getValue(firstQ3.get("examQuestionId").asString())))).expect(202)
        val tenant = tenancy.findTenantIdByCode(c.code)!!
        assertThat(tx.asSystem(tenant) { online.autoSubmitDue(Instant.now().plus(62, ChronoUnit.MINUTES)) }).isEqualTo(1)

        // Monitor: student 1 submitted with one flag, student 3 graded automatically, student 2 never started.
        val monitor = call("GET", "/api/v1/sittings/$sittingId/monitor", token = x.teacherToken).expect(200).values().associateBy { it.get("studentId").asString() }
        assertThat(monitor.getValue(c.students[0]).get("integrityFlags").asInt()).isEqualTo(1)
        assertThat(monitor.getValue(c.students[1]).get("status").asString()).isEqualTo("NOT_STARTED")
        assertThat(monitor.getValue(c.students[2]).get("status").asString()).isEqualTo("GRADED")

        // ── Essay marking (blind): one item waiting.
        val queue = call("GET", "/api/v1/grading-queue?sittingId=$sittingId", token = x.teacherToken).expect(200)
        assertThat(queue.size()).isEqualTo(1)
        assertThat(queue.get(0).get("anonymizedStudentLabel").asString()).startsWith("#")
        assertThat(queue.get(0).toString()).doesNotContain(c.students[0])
        assertThat(call("POST", "/api/v1/attempts/$attempt/essay-grades", mapOf("examQuestionId" to essay, "marks" to 5), x.teacherToken).status).isEqualTo(422) // above 4
        call("POST", "/api/v1/attempts/$attempt/essay-grades", mapOf("examQuestionId" to essay, "marks" to 3, "rubricScores" to mapOf("0" to 2, "1" to 1), "feedback" to "الناتج غير مبسط"), x.teacherToken).expect(200)
        while (relay.relayOnce() > 0) { /* attempt-graded → marks */ }
        // 29 marks in all: 25 objective + 3 for the essay = 28 → 28 / 29 × 20 = 19.31. Student 3: 1 / 29 × 20 = 0.69.
        val done = call("GET", "/api/v1/attempts/$attempt", token = c.studentTokens[0]).expect(200)
        assertThat(done.get("status").asString()).isEqualTo("GRADED")
        assertThat(done.get("score").decimalValue()).isEqualByComparingTo("28")

        // ── Grade entry: the online marks are in the sheet; the teacher marks student 2 absent and submits.
        var sheet = call("GET", "/api/v1/assessments/$assessmentId/marks", token = x.teacherToken).expect(200)
        val rows = sheet.get("rows").values().associateBy { it.get("student").get("id").asString() }
        assertThat(rows.getValue(c.students[0]).get("value").decimalValue()).isEqualByComparingTo("19.31")
        assertThat(rows.getValue(c.students[2]).get("value").decimalValue()).isEqualByComparingTo("0.69")
        assertThat(call("POST", "/api/v1/assessments/$assessmentId/workflow", mapOf("action" to "SUBMIT"), x.teacherToken).status).isEqualTo(422) // student 2 missing
        assertThat(call("PUT", "/api/v1/assessments/$assessmentId/marks", listOf(mapOf("studentId" to c.students[1], "value" to 21)), x.teacherToken).status).isEqualTo(422)
        sheet = call("PUT", "/api/v1/assessments/$assessmentId/marks", listOf(mapOf("studentId" to c.students[1], "special" to "ABS")), x.teacherToken, mapOf("If-Match" to sheet.get("etag").asString())).expect(200)
        call("POST", "/api/v1/assessments/$assessmentId/workflow", mapOf("action" to "SUBMIT"), x.teacherToken).expect(200)
        assertThat(call("POST", "/api/v1/assessments/$assessmentId/workflow", mapOf("action" to "APPROVE"), x.teacherToken).status).isEqualTo(422) // teachers do not approve
        assertThat(call("PUT", "/api/v1/assessments/$assessmentId/marks", listOf(mapOf("studentId" to c.students[1], "value" to 3)), x.teacherToken).status).isEqualTo(409) // locked
        call("POST", "/api/v1/assessments/$assessmentId/workflow", mapOf("action" to "APPROVE", "comment" to "مراجَع"), x.ownerToken).expect(200)
        // Nothing is visible to the family before publishing.
        assertThat(call("GET", "/api/v1/results?studentId=${c.students[0]}", token = c.parentToken).expect(200).size()).isEqualTo(0)
        call("POST", "/api/v1/assessments/$assessmentId/workflow", mapOf("action" to "PUBLISH"), x.ownerToken).expect(200)
        while (relay.relayOnce() > 0) { /* results-published notifications */ }

        // ── Results: 96.55 %, 3.45 % and 0 % (absent counts zero by default); ranks 1, 2, 3; class average 33.33.
        fun exam(token: String, student: String) = call("GET", "/api/v1/results?studentId=$student&periodKind=EXAM&periodRef=$assessmentId", token = token).expect(200).single()
        var r1 = exam(c.parentToken, c.students[0])
        assertThat(r1.get("percent").decimalValue()).isEqualByComparingTo("96.55")
        assertThat(r1.get("classRank").asInt()).isEqualTo(1)
        assertThat(r1.get("classSize").asInt()).isEqualTo(3)
        assertThat(r1.get("classAverage").decimalValue()).isEqualByComparingTo("33.33")
        assertThat(exam(x.ownerToken, c.students[2]).get("classRank").asInt()).isEqualTo(2)
        assertThat(exam(x.ownerToken, c.students[1]).get("percent").decimalValue()).isEqualByComparingTo("0")
        val month = call("GET", "/api/v1/results?studentId=${c.students[0]}&periodKind=MONTH&periodRef=${c.monthPeriod}", token = c.parentToken).expect(200).single()
        assertThat(month.get("percent").decimalValue()).isEqualByComparingTo("96.55")
        // A parent cannot read another family's results.
        assertThat(call("GET", "/api/v1/results?studentId=${c.students[1]}", token = c.parentToken).status).isEqualTo(404)

        // ── Report cards for the month (needs a PDF engine).
        val pdf = CHROMIUM != null
        if (pdf) {
            val job = call("POST", "/api/v1/report-cards", mapOf("gradingPeriodId" to c.monthPeriod, "classIds" to listOf(x.s.classes["G1-A"])), x.ownerToken).expect(202)
            assertThat(awaitJob(x.ownerToken, job.get("id").asString()).get("status").asString()).isEqualTo("SUCCEEDED")
            assertThat(call("GET", "/api/v1/report-cards?studentId=${c.students[0]}", token = c.parentToken).expect(200).values().map { it.get("revision").asInt() }).containsExactly(1)
            // The office prints the whole class as one PDF: one card per student, in name order (desktop 7.10).
            val (status, merged) = getBytes("/api/v1/report-cards/print?gradingPeriodId=${c.monthPeriod}&classId=${x.s.classes["G1-A"]}", x.ownerToken)
            assertThat(status).isEqualTo(200)
            org.apache.pdfbox.Loader.loadPDF(merged).use { assertThat(it.numberOfPages).isEqualTo(c.students.size) }
            assertThat(getBytes("/api/v1/report-cards/print?gradingPeriodId=${c.monthPeriod}&classId=${x.s.classes["G1-A"]}", c.parentToken).first).isEqualTo(404)
        }

        // ── Appeal. With a fee the appeal waits for payment; the parent withdraws, the school drops the fee, the parent files again.
        val markId = sheet.get("rows").values().first { it.get("student").get("id").asString() == c.students[0] }.get("markId").asString()
        call("PUT", "/api/v1/grading/settings", mapOf("appealWindowDays" to 7, "appealFeeMinor" to 5000, "currency" to "EGP"), x.ownerToken).expect(200)
        val paid = call("POST", "/api/v1/appeals", mapOf("markId" to markId, "reason" to "أرى أن إجابة السؤال المقالي تستحق الدرجة كاملة"), c.parentToken).expect(201)
        assertThat(paid.get("status").asString()).isEqualTo("AWAITING_PAYMENT")
        assertThat(paid.get("fee").get("amountMinor").asLong()).isEqualTo(5000)
        assertThat(paid.get("invoiceId").isNull).isFalse()
        call("POST", "/api/v1/appeals/${paid.get("id").asString()}/transition", mapOf("action" to "WITHDRAW"), c.parentToken).expect(200)
        call("PUT", "/api/v1/grading/settings", mapOf("appealWindowDays" to 7, "appealFeeMinor" to 0, "currency" to "EGP"), x.ownerToken).expect(200)
        var appeal = call("POST", "/api/v1/appeals", mapOf("markId" to markId, "reason" to "أرى أن إجابة السؤال المقالي تستحق الدرجة كاملة"), c.parentToken).expect(201)
        val appealId = appeal.get("id").asString()
        assertThat(appeal.get("status").asString()).isEqualTo("SUBMITTED")
        assertThat(call("POST", "/api/v1/appeals", mapOf("markId" to markId, "reason" to "تظلم ثانٍ على نفس الدرجة"), c.parentToken).status).isEqualTo(409)
        fun step(token: String, body: Map<String, Any?>) = call("POST", "/api/v1/appeals/$appealId/transition", body, token)
        step(x.ownerToken, mapOf("action" to "START_REVIEW")).expect(200)
        assertThat(step(x.ownerToken, mapOf("action" to "ASSIGN_REMARKER", "remarkerIds" to listOf(x.teacherId))).status).isEqualTo(422) // not the original teacher
        step(x.ownerToken, mapOf("action" to "ASSIGN_REMARKER", "remarkerIds" to listOf(c.teacher2Id))).expect(200)
        assertThat(step(x.teacherToken, mapOf("action" to "SUBMIT_REMARK", "remarkValue" to 20)).status).isEqualTo(404) // not a re-marker
        step(c.teacher2Token, mapOf("action" to "SUBMIT_REMARK", "remarkValue" to 20, "reason" to "الحل صحيح ومكتمل")).expect(200)
        appeal = step(x.ownerToken, mapOf("action" to "DECIDE", "decision" to "ACCEPTED", "reason" to "إعادة التصحيح أثبتت استحقاق الدرجة")).expect(200)
        assertThat(appeal.get("status").asString()).isEqualTo("ACCEPTED")
        assertThat(appeal.get("currentValue").decimalValue()).isEqualByComparingTo("20")
        assertThat(appeal.get("history").values().map { it.get("to").asString() }).containsSubsequence("SUBMITTED", "UNDER_REVIEW", "REMARKED", "ACCEPTED")
        while (relay.relayOnce() > 0) { /* grade-amended → report cards */ }

        // ── Totals, rank and report card revision follow the amendment.
        r1 = exam(c.parentToken, c.students[0])
        assertThat(r1.get("percent").decimalValue()).isEqualByComparingTo("100")
        assertThat(r1.get("classAverage").decimalValue()).isEqualByComparingTo("34.48") // (100 + 3.45 + 0) / 3
        assertThat(r1.get("classRank").asInt()).isEqualTo(1)
        val history = call("GET", "/api/v1/marks/$markId/history", token = x.ownerToken).expect(200)
        assertThat(history.single().get("appealId").asString()).isEqualTo(appealId)
        assertThat(history.single().get("oldValue").decimalValue()).isEqualByComparingTo("19.31")
        if (pdf) {
            val revisions = call("GET", "/api/v1/report-cards?studentId=${c.students[0]}", token = c.parentToken).expect(200).values().map { it.get("revision").asInt() }
            assertThat(revisions).containsExactly(1, 2)
        }

        // ── The audit trail holds every step.
        listOf(
            "exams.sitting.schedule", "exams.attempt.start", "exams.attempt.submit", "exams.attempt.auto-submit", "exams.attempt.essay-grade",
            "grading.assessment.create", "grading.marks.save", "grading.batch.submit", "grading.batch.approve", "grading.batch.publish",
            "grading.appeal.file", "grading.appeal.withdraw", "grading.appeal.start-review", "grading.appeal.assign-remarker", "grading.appeal.submit-remark",
            "grading.appeal.decide", "grading.mark.amend",
        ).forEach { assertThat(audit(x.ownerToken, it)).describedAs(it).isGreaterThan(0) }
        if (pdf) assertThat(audit(x.ownerToken, "grading.report-card.issue")).isEqualTo(4) // three cards, then student 1's revision 2
        // The parent was told at each appeal step.
        assertThat(jdbcCount(tenant, "select count(*) from notification.notification where event_key = 'grading.appeal-updated'")).isGreaterThanOrEqualTo(5)
    }

    @Test
    fun `a device silent for two minutes may take the attempt over and late answers are refused`() {
        val c = setup("takeover", 72)
        val examId = c.x.exam.get("id").asString()
        val now = Instant.now()
        val sitting = call(
            "POST", "/api/v1/exams/$examId/sittings",
            mapOf("classIds" to listOf(c.x.s.classes["G1-A"]), "windowStart" to now.minusSeconds(60), "windowEnd" to now.plus(1, ChronoUnit.HOURS), "durationMinutes" to 30, "offlineGraceSeconds" to 60),
            c.x.teacherToken,
        ).expect(201).get("id").asString()
        // Extra time for student 2 (accommodation): 30 + 15 minutes.
        call("PUT", "/api/v1/sittings/$sitting/accommodations", listOf(mapOf("studentId" to c.students[1], "extraMinutes" to 15)), c.x.teacherToken).expect(204)
        val p2 = call("POST", "/api/v1/sittings/$sitting/attempts", mapOf("deviceId" to "a"), c.studentTokens[1]).expect(201)
        assertThat(Instant.parse(p2.get("deadlineAt").asString())).isAfter(now.plus(44, ChronoUnit.MINUTES))

        val p1 = call("POST", "/api/v1/sittings/$sitting/attempts", mapOf("deviceId" to "phone"), c.studentTokens[0]).expect(201)
        val attempt = p1.get("attemptId").asString()
        assertThat(call("POST", "/api/v1/sittings/$sitting/attempts", mapOf("deviceId" to "laptop"), c.studentTokens[0]).status).isEqualTo(409)
        val tenant = tenancy.findTenantIdByCode(c.code)!!
        tx.asSystem(tenant) { jdbc.update("update assessment.attempt set last_seen_at = now() - interval '3 minutes' where id = ?::uuid", attempt) }
        val taken = call("POST", "/api/v1/sittings/$sitting/attempts", mapOf("deviceId" to "laptop"), c.studentTokens[0]).expect(201)
        assertThat(taken.get("attemptId").asString()).isEqualTo(attempt)
        // The phone is now superseded.
        val q = p1.get("sections").get(0).get("questions").get(0).get("examQuestionId").asString()
        assertThat(save(c.studentTokens[0], attempt, "phone", listOf(mapOf("examQuestionId" to q, "clientSeq" to 1, "clientSavedAt" to now, "response" to mapOf("keys" to listOf("0"))))).status).isEqualTo(409)
        assertThat(call("GET", "/api/v1/sittings/$sitting/monitor", token = c.x.teacherToken).expect(200).values()
            .first { it.get("studentId").asString() == c.students[0] }.get("integrityFlags").asInt()).isEqualTo(1) // NEW_DEVICE
        // Past the deadline and grace, a save closes the attempt instead.
        tx.asSystem(tenant) { jdbc.update("update assessment.attempt set deadline_at = now() - interval '2 minutes' where id = ?::uuid", attempt) }
        assertThat(save(c.studentTokens[0], attempt, "laptop", listOf(mapOf("examQuestionId" to q, "clientSeq" to 2, "clientSavedAt" to Instant.now(), "response" to mapOf("keys" to listOf("0"))))).status).isEqualTo(409)
        assertThat(call("GET", "/api/v1/attempts/$attempt", token = c.studentTokens[0]).expect(200).get("status").asString()).isIn("AUTO_SUBMITTED", "GRADED")
        // A parent cannot sit the exam for the child.
        assertThat(call("POST", "/api/v1/sittings/$sitting/attempts", mapOf("deviceId" to "p"), c.parentToken).status).isEqualTo(403)
        // Teachers of another class do not see the sitting's monitor.
        assertThat(call("GET", "/api/v1/sittings/$sitting/monitor", token = c.teacher2Token).status).isEqualTo(404)
        assertThat(BigDecimal.ONE).isNotNull()
    }

    private fun jdbcCount(tenant: java.util.UUID, sql: String): Int = tx.asSystem(tenant) { jdbc.queryForObject(sql, Int::class.java)!! }
}
