package app.taallam

import app.taallam.testsupport.School
import app.taallam.testsupport.SchoolTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import tools.jackson.databind.JsonNode
import java.net.URI
import java.security.MessageDigest
import java.time.Instant
import java.time.LocalDate
import java.time.temporal.ChronoUnit
import java.util.HexFormat

/**
 * AT-5.2 (server side): a teacher publishes a lesson with an equation and an image to two classes; students there see
 * the published version (not later drafts) and can fetch the offline package; a third class cannot. Sharing to view or
 * copy, homework with files, resubmission rules, the late penalty and grading.
 */
class ContentHomeworkIT : SchoolTest() {
    private data class Setup(
        val s: School, val teacher: String, val teacherToken: String, val otherTeacher: String, val otherToken: String,
        val students: Map<String, String>, val studentTokens: Map<String, String>, val parentToken: String, val assignmentA: String,
    )

    private fun setup(code: String, base: Int): Setup {
        provision(code, "+20100000$base")
        val (token, _) = loginOtp(code, "+20100000$base")
        val today = LocalDate.now()
        val s = setupSchool(token, yearStart = today.minusDays(30), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        fun teacher(name: String, phone: String, classes: List<String>): Pair<String, String> {
            val id = createStaff(s, name, phone, listOf("MATH"))
            classes.forEach { c ->
                call(
                    "POST", "/api/v1/teaching-assignments",
                    mapOf("academicYearId" to s.yearId, "teacherId" to id, "subjectId" to s.subjects["MATH"], "classSectionId" to s.classes[c], "validFrom" to today.minusDays(30)),
                    token,
                ).expect(201)
            }
            val userId = call("GET", "/api/v1/staff/$id", token = token).expect(200).get("userId").asString()
            grantRole(token, userId, "teacher", "ASSIGNMENTS", id)
            return id to loginOtp(code, phone).first
        }
        val (t1, t1Token) = teacher("المعلمة هدى", "+2010${base}0009", listOf("G1-A", "G1-B"))
        val (t2, t2Token) = teacher("المعلم كريم", "+2010${base}0008", listOf("G1-C"))
        val studentRole = call("GET", "/api/v1/roles", token = token).expect(200).values().first { it.get("key").asString() == "student" }.get("id").asString()
        val students = linkedMapOf<String, String>()
        val tokens = linkedMapOf<String, String>()
        listOf("G1-A", "G1-B", "G1-C").forEachIndexed { i, c ->
            val id = createStudent(s, "طالب $c")
            enroll(s, id, c, today.minusDays(30))
            val phone = "+2010${base}00${i + 1}1"
            call(
                "POST", "/api/v1/users",
                mapOf("displayName" to "طالب $c", "phone" to phone, "personType" to "STUDENT", "personId" to id, "roles" to listOf(mapOf("roleId" to studentRole, "scopeType" to "SELF", "scopeId" to id))),
                token,
            ).expect(201)
            students[c] = id
            tokens[c] = loginOtp(code, phone).first
        }
        val parentPhone = "+2010${base}0077"
        call("POST", "/api/v1/students/${students["G1-A"]}/guardians", mapOf("guardian" to mapOf("fullName" to mapOf("ar" to "ولي أمر"), "phone" to parentPhone), "relation" to "MOTHER", "isPrimary" to true), token).expect(201)
        val assignmentA = call("GET", "/api/v1/teaching-assignments?teacherId=$t1", token = token).expect(200).values()
            .first { it.get("classSectionId").asString() == s.classes["G1-A"] }.get("id").asString()
        return Setup(s, t1, t1Token, t2, t2Token, students, tokens, loginOtp(code, parentPhone).first, assignmentA)
    }

    private fun doc(latex: String, imageId: String? = null) = mapOf(
        "type" to "doc",
        "content" to listOfNotNull(
            mapOf("type" to "heading", "attrs" to mapOf("level" to 2), "content" to listOf(mapOf("type" to "text", "text" to "نظرية فيثاغورس"))),
            mapOf("type" to "paragraph", "content" to listOf(mapOf("type" to "text", "text" to "المعادلة: "), mapOf("type" to "mathInline", "attrs" to mapOf("latex" to latex)))),
            imageId?.let { mapOf("type" to "image", "attrs" to mapOf("fileId" to it, "alt" to "مثلث")) },
        ),
    )

    private val png = byteArrayOf(0x89.toByte(), 0x50, 0x4E, 0x47, 0x0D, 0x0A, 0x1A, 0x0A) + ByteArray(64) { it.toByte() }

    @Test
    fun `published lesson reaches two classes with its equation and works offline`() {
        val c = setup("cnt-alpha", 8201)
        val image = upload(c.teacherToken, "triangle.png", "image/png", png, "CONTENT")
        val created = call(
            "POST", "/api/v1/content",
            mapOf("title" to mapOf("ar" to "فيثاغورس", "en" to "Pythagoras"), "kind" to "DOC", "subjectId" to c.s.subjects["MATH"], "body" to doc("a^2+b^2=c^2", image)),
            c.teacherToken,
        ).expect(201)
        val id = created.get("id").asString()
        assertThat(created.get("currentVersion").asInt()).isEqualTo(1)
        assertThat(created.get("publishedVersion").isNull).isTrue()

        // Before publishing, students see nothing.
        assertThat(call("GET", "/api/v1/content/$id", token = c.studentTokens["G1-A"]).status).isEqualTo(404)
        // The teacher cannot publish to a class they do not teach.
        assertThat(call("POST", "/api/v1/content/$id/publish", mapOf("classIds" to listOf(c.s.classes["G1-C"])), c.teacherToken).body!!.get("code").asString()).isEqualTo("class-not-taught")

        val published = call("POST", "/api/v1/content/$id/publish", mapOf("classIds" to listOf(c.s.classes["G1-A"], c.s.classes["G1-B"])), c.teacherToken).expect(200)
        assertThat(published.get("publishedVersion").asInt()).isEqualTo(1)
        assertThat(published.get("publishedTo").values().map { it.asString() }).containsExactlyInAnyOrder(c.s.classes["G1-A"], c.s.classes["G1-B"])

        for (cls in listOf("G1-A", "G1-B")) {
            val list = call("GET", "/api/v1/content?subjectId=${c.s.subjects["MATH"]}", token = c.studentTokens[cls]).expect(200).get("items").values().toList()
            assertThat(list.map { it.get("id").asString() }).containsExactly(id)
            val seen = call("GET", "/api/v1/content/$id", token = c.studentTokens[cls]).expect(200)
            assertThat(seen.get("body").toString()).contains("a^2+b^2=c^2")
            assertThat(seen.get("canEdit").asBoolean()).isFalse()
        }
        assertThat(call("GET", "/api/v1/content", token = c.studentTokens["G1-C"]).expect(200).get("items").values()).isEmpty()
        assertThat(call("GET", "/api/v1/content/$id", token = c.studentTokens["G1-C"]).status).isEqualTo(404)
        // The parent of a G1-A student reads it too.
        assertThat(call("GET", "/api/v1/content/$id", token = c.parentToken).expect(200).get("title").get("ar").asString()).isEqualTo("فيثاغورس")

        // A later draft stays private until it is published again.
        call(
            "PUT", "/api/v1/content/$id",
            mapOf("title" to mapOf("ar" to "فيثاغورس ٢"), "kind" to "DOC", "subjectId" to c.s.subjects["MATH"], "body" to doc("c=\\sqrt{a^2+b^2}", image)),
            c.teacherToken, mapOf("If-Match" to "\"${published.get("version").asLong()}\""),
        ).expect(200)
        val stillV1 = call("GET", "/api/v1/content/$id", token = c.studentTokens["G1-A"]).expect(200)
        assertThat(stillV1.get("title").get("ar").asString()).isEqualTo("فيثاغورس")
        assertThat(stillV1.get("shownVersion").asInt()).isEqualTo(1)

        // Offline package: the published body plus a signed, checksummed image link that downloads.
        val pkg = call("GET", "/api/v1/content/$id/offline-package", token = c.studentTokens["G1-A"]).expect(200)
        assertThat(pkg.get("version").asInt()).isEqualTo(1)
        assertThat(pkg.get("body").toString()).contains("a^2+b^2=c^2")
        val asset = pkg.get("assets").values().single()
        assertThat(asset.get("fileId").asString()).isEqualTo(image)
        val (status, bytes) = getBytes(URI(asset.get("url").asString()).let { it.rawPath + "?" + it.rawQuery }, c.studentTokens["G1-A"]!!)
        assertThat(status).isEqualTo(200)
        assertThat(HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(bytes))).isEqualTo(asset.get("sha256").asString())

        val v2 = call("POST", "/api/v1/content/$id/publish", mapOf("classIds" to listOf(c.s.classes["G1-A"])), c.teacherToken).expect(200)
        assertThat(v2.get("publishedVersion").asInt()).isEqualTo(2)
        assertThat(call("GET", "/api/v1/content/$id", token = c.studentTokens["G1-A"]).expect(200).get("title").get("ar").asString()).isEqualTo("فيثاغورس ٢")
        assertThat(call("GET", "/api/v1/content/$id", token = c.studentTokens["G1-B"]).status).isEqualTo(404)
        // The first version stays readable for the owner, unchanged.
        assertThat(call("GET", "/api/v1/content/$id?version=1", token = c.teacherToken).expect(200).get("body").toString()).contains("a^2+b^2=c^2")

        // Sharing: view first (no edit, no copy), then copy.
        assertThat(call("GET", "/api/v1/content/$id", token = c.otherToken).status).isEqualTo(404)
        call("POST", "/api/v1/content/$id/shares", mapOf("teacherId" to c.otherTeacher, "mode" to "VIEW"), c.teacherToken).expect(204)
        val viewed = call("GET", "/api/v1/content/$id", token = c.otherToken).expect(200)
        assertThat(viewed.get("canEdit").asBoolean()).isFalse()
        assertThat(call("PUT", "/api/v1/content/$id", mapOf("title" to mapOf("ar" to "x"), "kind" to "DOC", "subjectId" to c.s.subjects["MATH"], "body" to doc("x")), c.otherToken).body!!.get("code").asString())
            .isEqualTo("content-read-only")
        assertThat(call("POST", "/api/v1/content/$id/copy", token = c.otherToken).body!!.get("code").asString()).isEqualTo("copy-not-allowed")
        call("POST", "/api/v1/content/$id/shares", mapOf("teacherId" to c.otherTeacher, "mode" to "COPY"), c.teacherToken).expect(204)
        val copy = call("POST", "/api/v1/content/$id/copy", token = c.otherToken).expect(201)
        assertThat(copy.get("ownerTeacherId").asString()).isEqualTo(c.otherTeacher)
        assertThat(copy.get("canEdit").asBoolean()).isTrue()
        // The copy keeps the image; the new owner can publish it to their own class.
        val copied = call("POST", "/api/v1/content/${copy.get("id").asString()}/publish", mapOf("classIds" to listOf(c.s.classes["G1-C"])), c.otherToken).expect(200)
        assertThat(copied.get("publishedVersion").asInt()).isEqualTo(1)
        assertThat(call("GET", "/api/v1/content/${copy.get("id").asString()}/offline-package", token = c.studentTokens["G1-C"]).expect(200).get("assets").values()).hasSize(1)

        // Unsafe documents are refused.
        val bad = call(
            "POST", "/api/v1/content",
            mapOf("title" to mapOf("ar" to "رابط"), "kind" to "DOC", "subjectId" to c.s.subjects["MATH"], "body" to mapOf("type" to "doc", "content" to listOf(mapOf("type" to "paragraph", "content" to listOf(mapOf("type" to "text", "text" to "x", "marks" to listOf(mapOf("type" to "link", "attrs" to mapOf("href" to "javascript:alert(1)"))))))))),
            c.teacherToken,
        )
        assertThat(bad.status).isEqualTo(422)
        assertThat(bad.body!!.get("code").asString()).isEqualTo("invalid-document")
    }

    private fun homework(c: Setup, extra: Map<String, Any?> = emptyMap()): JsonNode = call(
        "POST", "/api/v1/homework",
        mapOf(
            "teachingAssignmentId" to c.assignmentA, "title" to mapOf("ar" to "تمارين صفحة ١٢"), "dueAt" to Instant.now().plus(3, ChronoUnit.DAYS),
            "maxMarks" to 10, "latePolicy" to "ACCEPT_WITH_PENALTY", "latePenaltyPctPerDay" to 10,
        ) + extra,
        c.teacherToken,
    ).expect(201)

    @Test
    fun `homework submission, resubmission rules, late penalty and grading`() {
        val c = setup("cnt-beta", 8202)
        val hw = homework(c)
        val hwId = hw.get("id").asString()
        assertThat(hw.get("status").asString()).isEqualTo("OPEN")

        // The G1-A student sees it as not submitted; the G1-B student does not see it.
        val mine = call("GET", "/api/v1/homework", token = c.studentTokens["G1-A"]).expect(200).get("items").values().single()
        assertThat(mine.get("mySubmissionStatus").asString()).isEqualTo("NOT_SUBMITTED")
        assertThat(call("GET", "/api/v1/homework", token = c.studentTokens["G1-B"]).expect(200).get("items").values()).isEmpty()
        assertThat(call("POST", "/api/v1/homework/$hwId/submissions", mapOf("text" to "x"), c.studentTokens["G1-B"]).status).isEqualTo(404)

        // Empty submissions are refused; a photo of the answer is accepted.
        assertThat(call("POST", "/api/v1/homework/$hwId/submissions", mapOf("text" to "  "), c.studentTokens["G1-A"]).body!!.get("code").asString()).isEqualTo("submission-empty")
        val photo = upload(c.studentTokens["G1-A"]!!, "answer.png", "image/png", png, "SUBMISSION")
        val sub = call("POST", "/api/v1/homework/$hwId/submissions", mapOf("text" to "الحل مرفق", "fileIds" to listOf(photo)), c.studentTokens["G1-A"], mapOf("Idempotency-Key" to "sub-1")).expect(201)
        assertThat(sub.get("late").asBoolean()).isFalse()
        // A lost response retried with the same key returns the same submission; a new attempt is refused.
        assertThat(call("POST", "/api/v1/homework/$hwId/submissions", mapOf("text" to "الحل مرفق", "fileIds" to listOf(photo)), c.studentTokens["G1-A"], mapOf("Idempotency-Key" to "sub-1")).expect(201).get("id").asString())
            .isEqualTo(sub.get("id").asString())
        assertThat(call("POST", "/api/v1/homework/$hwId/submissions", mapOf("text" to "مرة أخرى"), c.studentTokens["G1-A"]).body!!.get("code").asString()).isEqualTo("already-submitted")

        // The teacher sees the submission with its photo, which they can download.
        val subs = call("GET", "/api/v1/homework/$hwId/submissions", token = c.teacherToken).expect(200).values().toList()
        assertThat(subs).hasSize(1)
        val photoUrl = URI(subs[0].get("attachments").get(0).get("url").asString())
        assertThat(getBytes(photoUrl.rawPath + "?" + photoUrl.rawQuery, c.teacherToken).first).isEqualTo(200)
        assertThat(call("GET", "/api/v1/files/$photo", token = c.otherToken).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/files/$photo", token = c.teacherToken).status).isEqualTo(200)

        assertThat(call("POST", "/api/v1/submissions/${sub.get("id").asString()}/grade", mapOf("marks" to 11), c.teacherToken).body!!.get("code").asString()).isEqualTo("marks-out-of-range")
        val graded = call(
            "POST", "/api/v1/submissions/${sub.get("id").asString()}/grade",
            mapOf("marks" to 8.5, "feedback" to mapOf("type" to "doc", "content" to listOf(mapOf("type" to "paragraph", "content" to listOf(mapOf("type" to "text", "text" to "أحسنت")))))),
            c.teacherToken,
        ).expect(200)
        assertThat(graded.get("marks").decimalValue()).isEqualByComparingTo("8.5")
        assertThat(graded.get("penaltyApplied").decimalValue()).isEqualByComparingTo("0")
        assertThat(call("GET", "/api/v1/homework", token = c.parentToken).expect(200).get("items").values().single().get("mySubmissionStatus").asString()).isEqualTo("GRADED")
        // Another teacher cannot grade it.
        assertThat(call("POST", "/api/v1/submissions/${sub.get("id").asString()}/grade", mapOf("marks" to 1), c.otherToken).status).isIn(403, 404)

        // Late work: the due time moves 36 hours into the past (2 started days × 10% = 20%); parents may view but not submit.
        val late = homework(c, mapOf("title" to mapOf("ar" to "واجب متأخر"), "allowResubmit" to true))
        val lateId = late.get("id").asString()
        call(
            "PUT", "/api/v1/homework/$lateId",
            mapOf("teachingAssignmentId" to c.assignmentA, "title" to mapOf("ar" to "واجب متأخر"), "dueAt" to Instant.now().minus(36, ChronoUnit.HOURS), "maxMarks" to 10, "latePolicy" to "ACCEPT_WITH_PENALTY", "latePenaltyPctPerDay" to 10, "allowResubmit" to true),
            c.teacherToken, mapOf("If-Match" to "\"${late.get("version").asLong()}\""),
        ).expect(200)
        assertThat(call("POST", "/api/v1/homework/$lateId/submissions", mapOf("text" to "الحل"), c.parentToken).status).isEqualTo(403)
        val lateSub = call("POST", "/api/v1/homework/$lateId/submissions", mapOf("text" to "الحل"), c.studentTokens["G1-A"]).expect(201)
        assertThat(lateSub.get("late").asBoolean()).isTrue()
        // Resubmission closes at the due time even when allowed.
        assertThat(call("POST", "/api/v1/homework/$lateId/submissions", mapOf("text" to "تعديل"), c.studentTokens["G1-A"]).body!!.get("code").asString()).isEqualTo("resubmit-closed")
        val lateGraded = call("POST", "/api/v1/submissions/${lateSub.get("id").asString()}/grade", mapOf("marks" to 10), c.teacherToken).expect(200)
        assertThat(lateGraded.get("rawMarks").decimalValue()).isEqualByComparingTo("10")
        assertThat(lateGraded.get("marks").decimalValue()).isEqualByComparingTo("8")
        assertThat(lateGraded.get("penaltyApplied").decimalValue()).isEqualByComparingTo("2")

        // REJECT closes submissions at the due time; a return for revision reopens it for that student.
        val strict = homework(c, mapOf("title" to mapOf("ar" to "واجب صارم"), "latePolicy" to "REJECT"))
        val strictSub = call("POST", "/api/v1/homework/${strict.get("id").asString()}/submissions", mapOf("text" to "إجابة"), c.studentTokens["G1-A"]).expect(201)
        call(
            "PUT", "/api/v1/homework/${strict.get("id").asString()}",
            mapOf("teachingAssignmentId" to c.assignmentA, "title" to mapOf("ar" to "واجب صارم"), "dueAt" to Instant.now().minus(1, ChronoUnit.HOURS), "maxMarks" to 10, "latePolicy" to "REJECT"),
            c.teacherToken,
        ).expect(200)
        assertThat(call("GET", "/api/v1/homework/${strict.get("id").asString()}", token = c.teacherToken).expect(200).get("status").asString()).isEqualTo("CLOSED")
        call("POST", "/api/v1/submissions/${strictSub.get("id").asString()}/grade", mapOf("returnForRevision" to true), c.teacherToken).expect(200)
        val redo = call("POST", "/api/v1/homework/${strict.get("id").asString()}/submissions", mapOf("text" to "إجابة مصححة"), c.studentTokens["G1-A"]).expect(201)
        assertThat(redo.get("attempt").asInt()).isEqualTo(2)
        assertThat(redo.get("status").asString()).isEqualTo("SUBMITTED")

        // Graded homework cannot be deleted.
        assertThat(call("DELETE", "/api/v1/homework/$hwId", token = c.teacherToken).status).isEqualTo(409)
    }
}
