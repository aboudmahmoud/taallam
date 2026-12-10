package app.taallam

import app.taallam.communication.internal.AnnouncementScheduler
import app.taallam.testsupport.ChatTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import app.taallam.platform.persistence.TenantTransactions
import java.sql.Timestamp
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/**
 * The office tells the people it chooses something, now or later (R25), and answers requests about personal data
 * (Law 151/2020): the person asks, only the office answers, and no one learns of another family's request.
 */
class AnnouncementsPrivacyIT : ChatTest() {
    @Autowired lateinit var scheduler: AnnouncementScheduler
    @Autowired lateinit var tx: TenantTransactions
    @Autowired lateinit var jdbc: JdbcTemplate

    private fun inbox(token: String) = call("GET", "/api/v1/notifications?limit=100", token = token).expect(200).get("items").values().filter { it.get("eventKey").asString() == "announcement.sent" }.map { it.get("title").asString() }
    private fun key() = mapOf("Idempotency-Key" to UUID.randomUUID().toString())
    private fun announce(token: String, title: String, audience: Map<String, Any>, vararg more: Pair<String, Any>) =
        call("POST", "/api/v1/announcements", mapOf("title" to mapOf("ar" to title), "body" to mapOf("ar" to "التفاصيل داخل المدرسة"), "audience" to audience, *more), token, key())

    @Test
    fun `an announcement reaches the people chosen and nobody else`() {
        val c = chatSchool("annc", 87)
        fun send(title: String, audience: Map<String, Any>, vararg more: Pair<String, Any>) = awaitJob(c.ownerToken, announce(c.ownerToken, title, audience, *more).expect(202).get("id").asString()).get("result")

        assertThat(send("للأهالي", mapOf("roles" to listOf("parent"))).get("recipients").asInt()).isEqualTo(1)
        assertThat(inbox(c.parentToken)).containsExactly("للأهالي")
        assertThat(inbox(c.studentTokens[0])).isEmpty()
        assertThat(inbox(c.teacherToken)).isEmpty()

        // A class: its students and their parents; its teachers only when they are asked for.
        send("للفصل", mapOf("classIds" to listOf(c.s.classes["G1-A"])))
        assertThat(inbox(c.studentTokens[1])).containsExactly("للفصل")
        assertThat(inbox(c.parentToken)).contains("للفصل")
        assertThat(inbox(c.teacherToken)).isEmpty()
        send("لمعلمي الفصل", mapOf("classIds" to listOf(c.s.classes["G1-A"]), "roles" to listOf("teacher")))
        assertThat(inbox(c.teacherToken)).containsExactly("لمعلمي الفصل")
        assertThat(inbox(c.studentTokens[1])).doesNotContain("لمعلمي الفصل")

        assertThat(announce(c.ownerToken, "فارغ", mapOf("classIds" to listOf(c.s.classes["G1-B"]))).body!!.get("code").asString()).isEqualTo("no-recipients")
        assertThat(announce(c.ownerToken, "بريد", mapOf("roles" to listOf("parent")), "channels" to listOf("EMAIL")).body!!.get("code").asString()).isEqualTo("channel-not-available")
        listOf(c.teacherToken, c.parentToken, c.studentTokens[0]).forEach { assertThat(announce(it, "لا", mapOf("roles" to listOf("parent"))).status).isEqualTo(403) }
        assertThat(call("GET", "/api/v1/announcements", token = c.ownerToken).expect(200).values().map { it.get("title").get("ar").asString() }).containsExactly("لمعلمي الفصل", "للفصل", "للأهالي")

        // Another institution's class does not exist here, and nothing leaks there.
        val other = chatSchool("annd", 88)
        assertThat(announce(c.ownerToken, "غريب", mapOf("classIds" to listOf(other.s.classes["G1-A"]))).status).isEqualTo(404)
        assertThat(inbox(other.parentToken)).isEmpty()
        assertThat(call("GET", "/api/v1/announcements", token = other.ownerToken).expect(200).size()).isEqualTo(0)

        // A branch manager reaches only their own branch, whatever they ask for.
        val second = call("POST", "/api/v1/branches", mapOf("code" to "B2", "name" to mapOf("ar" to "الفرع الثاني")), c.ownerToken).expect(201).get("id").asString()
        val manager = createStaff(c.s, "مدير الفرع", "+201087000066")
        grantRole(c.ownerToken, call("GET", "/api/v1/staff/$manager", token = c.ownerToken).expect(200).get("userId").asString(), "branch-manager", "BRANCH", second)
        val managerToken = loginOtp("annc", "+201087000066").first
        assertThat(announce(managerToken, "ليس فرعك", mapOf("classIds" to listOf(c.s.classes["G1-A"]))).status).isEqualTo(404)
        assertThat(announce(managerToken, "الكل", mapOf("roles" to listOf("parent"))).body!!.get("code").asString()).isEqualTo("no-recipients")
        assertThat(call("GET", "/api/v1/announcements", token = managerToken).expect(200).size()).isEqualTo(0)
    }

    @Test
    fun `a scheduled announcement waits for its time and is sent once`() {
        val c = chatSchool("annt", 89)
        val later = Instant.now().plusSeconds(3_600)
        assertThat(announce(c.ownerToken, "فات", mapOf("roles" to listOf("parent")), "scheduledAt" to Instant.now().minusSeconds(60)).body!!.get("code").asString()).isEqualTo("invalid-schedule")
        awaitJob(c.ownerToken, announce(c.ownerToken, "غدًا", mapOf("roles" to listOf("parent")), "scheduledAt" to later).expect(202).get("id").asString())
        scheduler.sweep()
        assertThat(inbox(c.parentToken)).isEmpty()

        tx.asSystem(tenancy.findTenantIdByCode("annt")!!) { jdbc.update("update communication.announcement set scheduled_at = ?", Timestamp.from(Instant.now().minusSeconds(1))) }
        repeat(2) { scheduler.sweep() }
        assertThat(inbox(c.parentToken)).containsExactly("غدًا")
        val sent = call("GET", "/api/v1/announcements", token = c.ownerToken).expect(200).single()
        assertThat(sent.get("recipients").asInt()).isEqualTo(1)
        assertThat(sent.get("sentAt").isNull).isFalse()
    }

    @Test
    fun `people ask about their data and the office answers`() {
        val c = chatSchool("priv", 86)
        fun ask(token: String, subject: String, kind: String = "ACCESS", details: String? = null) =
            call("POST", "/api/v1/privacy/requests", mapOf("kind" to kind, "subjectUserId" to subject, "details" to details), token)

        // A parent asks for their child; not for someone else's, and not twice.
        val r = ask(c.parentToken, c.studentUsers[0]).expect(201)
        assertThat(r.get("status").asString()).isEqualTo("RECEIVED")
        assertThat(Instant.parse(r.get("dueAt").asString())).isAfter(Instant.now().plusSeconds(5 * 86_400))
        assertThat(ask(c.parentToken, c.studentUsers[1]).status).isEqualTo(404)
        assertThat(ask(c.parentToken, c.studentUsers[0]).status).isEqualTo(409)
        assertThat(ask(c.parentToken, c.studentUsers[0], "CORRECTION").body!!.get("code").asString()).isEqualTo("details-required")
        ask(c.studentTokens[1], c.studentUsers[1], "DELETION").expect(201)

        // Each sees their own, the office all.
        assertThat(call("GET", "/api/v1/privacy/requests", token = c.parentToken).expect(200).size()).isEqualTo(1)
        assertThat(call("GET", "/api/v1/privacy/requests", token = c.teacherToken).expect(200).size()).isEqualTo(0)
        assertThat(call("GET", "/api/v1/privacy/requests", token = c.ownerToken).expect(200).size()).isEqualTo(2)

        val path = "/api/v1/privacy/requests/${r.get("id").asString()}"
        listOf(c.parentToken, c.teacherToken, c.supervisorToken).forEach { assertThat(call("PATCH", path, mapOf("status" to "COMPLETED", "response" to "تم"), it).status).isEqualTo(403) }
        assertThat(call("PATCH", path, mapOf("status" to "COMPLETED"), c.ownerToken).body!!.get("code").asString()).isEqualTo("response-required")
        call("PATCH", path, mapOf("status" to "IN_PROGRESS"), c.ownerToken, mapOf("If-Match" to "\"0\"")).expect(200)
        assertThat(call("PATCH", path, mapOf("status" to "VERIFYING"), c.ownerToken, mapOf("If-Match" to "\"0\"")).status).isEqualTo(409)
        call("PATCH", path, mapOf("status" to "COMPLETED", "response" to "النسخة جاهزة في شؤون الطلاب"), c.ownerToken).expect(200)
        assertThat(call("PATCH", path, mapOf("status" to "REJECTED", "response" to "لا"), c.ownerToken).status).isEqualTo(409)
        val mine = call("GET", "/api/v1/privacy/requests", token = c.parentToken).expect(200).single()
        assertThat(mine.get("response").asString()).isEqualTo("النسخة جاهزة في شؤون الطلاب")
        assertThat(call("GET", "/api/v1/notifications", token = c.parentToken).expect(200).toString()).contains("privacy.request-answered")
        ask(c.parentToken, c.studentUsers[0]).expect(201) // a new one after the answer
    }

    @Test
    fun `an answer is due within six working days`() {
        assertThat(app.taallam.support.internal.PrivacyService.dueBy(LocalDate.of(2026, 12, 10))).isEqualTo(LocalDate.of(2026, 12, 20)) // Thursday → Sunday week
    }
}
