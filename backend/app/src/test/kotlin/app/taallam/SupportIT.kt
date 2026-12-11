package app.taallam

import app.taallam.platform.persistence.TenantTransactions
import app.taallam.support.internal.SupportSweeps
import app.taallam.testsupport.ChatTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/**
 * M10: a parent's complaint worked by the office and a teacher under an SLA, with internal notes hidden from the parent,
 * a rating, and the overdue reminder; a student's question on a lesson answered by the teacher (classmates read the
 * thread without names); an improvement plan visible to the parent only once it is marked visible; homework triggers.
 */
class SupportIT : ChatTest() {
    @Autowired lateinit var sweeps: SupportSweeps
    @Autowired lateinit var tx: TenantTransactions
    @Autowired lateinit var jdbc: JdbcTemplate

    private fun notified(token: String, event: String): Boolean {
        while (relay.relayOnce() > 0) { /* drain */ }
        return call("GET", "/api/v1/notifications", token = token).expect(200).get("items").values().any { it.get("eventKey").asString() == event }
    }

    private fun etag(node: tools.jackson.databind.JsonNode) = mapOf("If-Match" to "\"${node.get("version").asLong()}\"")

    @Test
    fun `tickets with SLA, lesson questions, improvement plans and homework notices`() {
        val c = chatSchool("supp", 83)
        val tenant = tenancy.findTenantIdByCode("supp")!!

        // ── a complaint from the parent ──
        val t = call("POST", "/api/v1/tickets", mapOf("kind" to "COMPLAINT", "category" to "TRANSPORT", "subject" to "تأخر الباص", "body" to "الباص يتأخر كل يوم نصف ساعة"), c.parentToken).expect(201)
        val id = t.get("id").asString()
        assertThat(t.get("number").asString()).matches("T-\\d{4}-000001")
        assertThat(t.get("studentName").asString()).isEqualTo("أحمد محمود")
        val created = Instant.parse(t.get("createdAt").asString())
        assertThat(Duration.between(created, Instant.parse(t.get("slaDueAt").asString())).toHours()).isEqualTo(72)
        assertThat(call("GET", "/api/v1/tickets/$id", token = c.studentTokens[1]).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/tickets", token = c.ownerToken).expect(200).get("items").values().map { it.get("id").asString() }).contains(id)

        // The parent cannot set the priority; the office assigns it to the teacher as urgent.
        assertThat(call("PATCH", "/api/v1/tickets/$id", mapOf("priority" to "URGENT"), c.parentToken).status).isEqualTo(403)
        val urgent = call("PATCH", "/api/v1/tickets/$id", mapOf("priority" to "URGENT", "assigneeId" to c.teacherUser), c.ownerToken, etag(t)).expect(200)
        assertThat(Duration.between(created, Instant.parse(urgent.get("slaDueAt").asString())).toHours()).isEqualTo(4)
        assertThat(urgent.get("assigneeName").asString()).isEqualTo("المعلمة سارة")
        assertThat(call("PATCH", "/api/v1/tickets/$id", mapOf("status" to "WAITING"), c.ownerToken, etag(t)).status).isEqualTo(412)
        eventually { notified(c.teacherToken, "support.ticket-assigned") }

        // The teacher answers (first response) and adds an internal note the parent never sees.
        call("POST", "/api/v1/tickets/$id/comments", mapOf("body" to "سنتابع مع مسؤول النقل اليوم"), c.teacherToken).expect(201)
        call("POST", "/api/v1/tickets/$id/comments", mapOf("body" to "السائق تغيّر الأسبوع الماضي", "internal" to true), c.teacherToken).expect(201)
        assertThat(call("POST", "/api/v1/tickets/$id/comments", mapOf("body" to "x", "internal" to true), c.parentToken).status).isEqualTo(403)
        val parentView = call("GET", "/api/v1/tickets/$id", token = c.parentToken).expect(200)
        assertThat(parentView.get("comments").values().map { it.get("body").asString() }).containsExactly("سنتابع مع مسؤول النقل اليوم")
        assertThat(parentView.get("status").asString()).isEqualTo("IN_PROGRESS")
        assertThat(parentView.get("firstResponseAt").isNull).isFalse()
        assertThat(call("GET", "/api/v1/tickets/$id", token = c.teacherToken).expect(200).get("comments").values().toList()).hasSize(2)
        eventually { notified(c.parentToken, "support.ticket-updated") }

        // Resolved by the teacher; the parent rates and closes it.
        assertThat(call("PATCH", "/api/v1/tickets/$id", mapOf("satisfaction" to 5), c.parentToken).status).isEqualTo(422)
        call("PATCH", "/api/v1/tickets/$id", mapOf("status" to "RESOLVED"), c.teacherToken).expect(200)
        val closed = call("PATCH", "/api/v1/tickets/$id", mapOf("status" to "CLOSED", "satisfaction" to 5), c.parentToken).expect(200)
        assertThat(closed.get("satisfaction").asInt()).isEqualTo(5)
        assertThat(closed.get("resolvedAt").isNull).isFalse()

        // An overdue ticket is announced once to its assignee.
        val late = call("POST", "/api/v1/tickets", mapOf("kind" to "REQUEST", "subject" to "شهادة قيد", "body" to "أحتاج شهادة قيد للنادي"), c.parentToken).expect(201)
        call("PATCH", "/api/v1/tickets/${late.get("id").asString()}", mapOf("assigneeId" to c.teacherUser), c.ownerToken).expect(200)
        tx.asSystem(tenant) { jdbc.update("update support.ticket set sla_due_at = now() - interval '1 hour' where id = ?", UUID.fromString(late.get("id").asString())) }
        assertThat(tx.asSystem(tenant) { sweeps.overdueTickets() }).isEqualTo(1)
        assertThat(tx.asSystem(tenant) { sweeps.overdueTickets() }).isZero()
        eventually { notified(c.teacherToken, "support.ticket-overdue") }
        assertThat(call("GET", "/api/v1/tickets/${late.get("id").asString()}", token = c.ownerToken).expect(200).get("overdue").asBoolean()).isTrue()

        // ── a question on a lesson ──
        val syllabus = call(
            "POST", "/api/v1/syllabi",
            mapOf(
                "subjectId" to c.s.subjects["MATH"], "gradeNodeId" to c.s.grades["G1"], "academicYearId" to c.s.yearId,
                "units" to listOf(mapOf("code" to "U1", "title" to mapOf("ar" to "الكسور"), "lessons" to listOf(mapOf("code" to "U1-L1", "title" to mapOf("ar" to "جمع الكسور"), "plannedPeriods" to 2)))),
            ),
            c.ownerToken,
        ).expect(201)
        val lesson = syllabus.get("units").get(0).get("lessons").get(0).get("id").asString()
        val q = call("POST", "/api/v1/lessons/$lesson/questions", mapOf("body" to "كيف نجمع كسرين مختلفي المقام؟"), c.studentTokens[0]).expect(201)
        assertThat(q.get("mine").asBoolean()).isTrue()
        assertThat(call("POST", "/api/v1/lessons/$lesson/questions", mapOf("body" to "سؤال"), c.teacherToken).status).isEqualTo(403)
        eventually { notified(c.teacherToken, "support.lesson-question") }
        // The classmate reads the thread without the asker's name.
        val seen = call("GET", "/api/v1/lessons/$lesson/questions", token = c.studentTokens[1]).expect(200).values().single()
        assertThat(seen.get("askedByName").isNull).isTrue()
        assertThat(seen.get("mine").asBoolean()).isFalse()
        assertThat(seen.get("lessonTitle").get("ar").asString()).isNotBlank()
        assertThat(call("POST", "/api/v1/lesson-questions/${q.get("id").asString()}/answers", mapOf("body" to "نوحّد المقامات"), c.parentToken).status).isEqualTo(403)
        val answered = call("POST", "/api/v1/lesson-questions/${q.get("id").asString()}/answers", mapOf("body" to "نوحّد المقامات أولًا ثم نجمع البسطين"), c.teacherToken).expect(201)
        assertThat(answered.get("status").asString()).isEqualTo("ANSWERED")
        assertThat(answered.get("answers").get(0).get("authorName").asString()).isEqualTo("المعلمة سارة")
        eventually { notified(c.studentTokens[0], "support.lesson-answered") }
        assertThat(call("GET", "/api/v1/lessons/$lesson/questions", token = c.parentToken).expect(200).values().single().get("answers").values().toList()).hasSize(1)

        // ── an improvement plan ──
        val student0 = c.studentIds[0]
        val today = LocalDate.now()
        val plan = call(
            "POST", "/api/v1/improvement-plans",
            mapOf(
                "studentId" to student0, "startsOn" to today, "reviewsOn" to today.plusDays(30), "parentVisible" to false,
                "goals" to listOf(mapOf("description" to mapOf("ar" to "إتقان جمع الكسور"), "measure" to "٨ من ١٠ في الاختبار القصير", "followUps" to listOf(mapOf("dueOn" to today.plusDays(14))))),
            ),
            c.teacherToken,
        ).expect(201)
        assertThat(plan.get("goals").get(0).get("id").isNull).isFalse()
        assertThat(plan.get("ownerName").asString()).isEqualTo("المعلمة سارة")
        assertThat(call("GET", "/api/v1/improvement-plans?studentId=$student0", token = c.parentToken).expect(200).values().toList()).isEmpty()
        assertThat(call("POST", "/api/v1/improvement-plans", mapOf("studentId" to student0, "startsOn" to today, "reviewsOn" to today, "goals" to emptyList<Any>()), c.parentToken).status).isEqualTo(403)
        val visible = call("PUT", "/api/v1/improvement-plans/${plan.get("id").asString()}", json.convertValue(plan, Map::class.java) + mapOf("parentVisible" to true, "reviewsOn" to today), c.teacherToken, etag(plan)).expect(200)
        assertThat(visible.get("version").asLong()).isEqualTo(plan.get("version").asLong() + 1)
        assertThat(call("GET", "/api/v1/improvement-plans?studentId=$student0", token = c.parentToken).expect(200).values().toList()).hasSize(1)
        eventually { notified(c.parentToken, "support.plan-updated") }
        assertThat(tx.asSystem(tenant) { sweeps.reviewsDue() }).isEqualTo(1)
        assertThat(tx.asSystem(tenant) { sweeps.reviewsDue() }).isZero()
        eventually { notified(c.teacherToken, "support.plan-review-due") }

        // ── homework reaches the student and the parent ──
        val assignment = call("GET", "/api/v1/teaching-assignments", token = c.ownerToken).expect(200).values().first().get("id").asString()
        call(
            "POST", "/api/v1/homework",
            mapOf("teachingAssignmentId" to assignment, "title" to mapOf("ar" to "تمارين الكسور"), "dueAt" to Instant.now().plus(Duration.ofDays(2)), "maxMarks" to 10),
            c.teacherToken,
        ).expect(201)
        eventually { notified(c.parentToken, "content.homework-assigned") && notified(c.studentTokens[0], "content.homework-assigned") }
    }
}
