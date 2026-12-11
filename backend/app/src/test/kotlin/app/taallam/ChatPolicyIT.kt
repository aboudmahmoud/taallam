package app.taallam

import app.taallam.testsupport.ChatTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.time.LocalTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter

/**
 * AT-8.2: the chat policy at work — a student cannot open a private chat with a classmate; a student writes to a teacher
 * only inside the allowed hours (a window that excludes the current time is rejected); the student–teacher chat is
 * supervised and the branch supervisor reads it but cannot write in it; strangers cannot see it; profanity is blocked;
 * resends are idempotent; read receipts, Arabic-normalized search and reports work.
 */
class ChatPolicyIT : ChatTest() {
    private val hhmm = DateTimeFormatter.ofPattern("HH:mm")

    private fun studentTeacherWindow(from: LocalTime, to: LocalTime): (MutableMap<String, Any?>) -> Unit = { doc ->
        doc["quietHours"] = null
        @Suppress("UNCHECKED_CAST")
        val rules = (doc["rules"] as List<Map<String, Any?>>).map { r ->
            if (r["senderRole"] == "student" && r["recipientRole"] == "teacher") r + mapOf("fromTime" to from.format(hhmm), "toTime" to to.format(hhmm)) else r
        }
        doc["rules"] = rules
    }

    @Test
    fun `policy, supervision and moderation`() {
        val c = chatSchool("chatp", 81)
        val now = LocalTime.now(ZoneId.of("Africa/Cairo"))
        val (student, classmate) = c.studentTokens

        // Quiet hours off, and a student–teacher window that excludes now (the test runs at any hour).
        savePolicy(c, studentTeacherWindow(now.plusHours(2), now.plusHours(3)))

        // A student may not open a private chat with a classmate.
        val dm = call("POST", "/api/v1/conversations", mapOf("kind" to "DIRECT", "memberIds" to listOf(c.studentUsers[1])), student)
        assertThat(dm.status).isEqualTo(403)
        assertThat(dm.body!!.get("code").asString()).isEqualTo("chat-direct-not-allowed")

        // Outside the allowed hours the student cannot reach the teacher.
        val late = call("POST", "/api/v1/conversations", mapOf("kind" to "DIRECT", "memberIds" to listOf(c.teacherUser)), student)
        assertThat(late.status).isEqualTo(403)
        assertThat(late.body!!.get("code").asString()).isEqualTo("chat-outside-hours")

        // The student's contacts: the class teacher (not reachable now) and the branch supervisor; never the classmate.
        val contacts = call("GET", "/api/v1/chat/contacts", token = student).expect(200).values().associateBy { it.get("userId").asString() }
        assertThat(contacts.keys).contains(c.teacherUser, c.supervisorUser).doesNotContain(c.studentUsers[1])
        assertThat(contacts.getValue(c.teacherUser).get("allowedNow").asBoolean()).isFalse()
        assertThat(contacts.getValue(c.teacherUser).get("reason").asString()).isEqualTo("chat-outside-hours")
        assertThat(call("GET", "/api/v1/chat/contacts?q=" + java.net.URLEncoder.encode("مريم", Charsets.UTF_8), token = c.teacherToken).expect(200).values().map { it.get("userId").asString() })
            .contains(c.studentUsers[1])

        // Inside them the chat opens, supervised, with the branch supervisor as observer.
        savePolicy(c, studentTeacherWindow(now.minusHours(1), now.plusHours(1)))
        val conv = call("POST", "/api/v1/conversations", mapOf("kind" to "DIRECT", "memberIds" to listOf(c.teacherUser)), student).expect(201)
        assertThat(conv.get("supervised").asBoolean()).isTrue()
        val id = conv.get("id").asString()
        assertThat(conv.get("members").values().map { it.get("role").asString() }).contains("OBSERVER")
        // Opening it again returns the same conversation.
        assertThat(call("POST", "/api/v1/conversations", mapOf("kind" to "DIRECT", "memberIds" to listOf(c.teacherUser)), student).expect(201).get("id").asString()).isEqualTo(id)

        val first = call("POST", "/api/v1/conversations/$id/messages", mapOf("clientMsgId" to "m-1", "body" to "مرحباً يا أستاذة، عندي سؤال في الكسور"), student).expect(201)
        assertThat(first.get("seq").asLong()).isEqualTo(1)
        val again = call("POST", "/api/v1/conversations/$id/messages", mapOf("clientMsgId" to "m-1", "body" to "مرحباً يا أستاذة، عندي سؤال في الكسور"), student).expect(201)
        assertThat(again.get("id").asString()).isEqualTo(first.get("id").asString())
        val rude = call("POST", "/api/v1/conversations/$id/messages", mapOf("clientMsgId" to "m-2", "body" to "أنت غَبي"), student)
        assertThat(rude.status).isEqualTo(422)
        assertThat(rude.body!!.get("code").asString()).isEqualTo("message-blocked")
        call("POST", "/api/v1/conversations/$id/messages", mapOf("clientMsgId" to "t-1", "body" to "أهلاً، تفضل"), c.teacherToken).expect(201)

        // The supervisor reads the conversation but cannot write in it.
        val seen = call("GET", "/api/v1/conversations", token = c.supervisorToken).expect(200).get("items").values().first { it.get("id").asString() == id }
        assertThat(seen.get("myRole").asString()).isEqualTo("OBSERVER")
        assertThat(call("GET", "/api/v1/conversations/$id/messages", token = c.supervisorToken).expect(200).values().map { it.get("seq").asLong() }).containsExactly(1L, 2L)
        val write = call("POST", "/api/v1/conversations/$id/messages", mapOf("clientMsgId" to "s-1", "body" to "تنبيه"), c.supervisorToken)
        assertThat(write.status).isEqualTo(403)
        assertThat(write.body!!.get("code").asString()).isEqualTo("observer-read-only")

        // People outside it get 404 — the classmate and the parent.
        assertThat(call("GET", "/api/v1/conversations/$id", token = classmate).status).isEqualTo(404)
        assertThat(call("GET", "/api/v1/conversations/$id/messages", token = c.parentToken).status).isEqualTo(404)

        // Read receipts: the teacher's reply counts as read up to 2; the student reads it too.
        call("POST", "/api/v1/conversations/$id/read", mapOf("lastReadSeq" to 2), student).expect(204)
        val msgs = call("GET", "/api/v1/conversations/$id/messages", token = c.teacherToken).expect(200).values().toList()
        assertThat(msgs.map { it.get("readCount").asInt() }).containsExactly(1, 1)
        assertThat(call("GET", "/api/v1/conversations", token = student).expect(200).get("items").values().first { it.get("id").asString() == id }.get("unreadCount").asInt()).isZero()

        // Search ignores tashkeel and alef/ta-marbuta variants.
        val hits = call("GET", "/api/v1/chat/search?q=" + java.net.URLEncoder.encode("مرحبا الكسور", Charsets.UTF_8), token = c.teacherToken).expect(200)
        assertThat(hits.values().map { it.get("id").asString() }).containsExactly(first.get("id").asString())
        assertThat(call("GET", "/api/v1/chat/search?q=" + java.net.URLEncoder.encode("مرحبا", Charsets.UTF_8), token = classmate).expect(200).values().toList()).isEmpty()

        // A report reaches moderation; actioning it hides the message from members.
        call("POST", "/api/v1/messages/${first.get("id").asString()}/report", mapOf("reason" to "INAPPROPRIATE", "note" to "test"), c.teacherToken).expect(201)
        val report = call("GET", "/api/v1/chat/moderation/reports?status=OPEN", token = c.ownerToken).expect(200).values().first { it.get("messageId").asString() == first.get("id").asString() }
        assertThat(report.get("reporterName").asString()).isEqualTo("المعلمة سارة")
        call("POST", "/api/v1/chat/moderation/reports/${report.get("id").asString()}/decision", mapOf("status" to "ACTIONED"), c.ownerToken).expect(200)
        val hidden = call("GET", "/api/v1/conversations/$id/messages", token = student).expect(200).values().first()
        assertThat(hidden.get("deleted").asBoolean()).isTrue()
        assertThat(hidden.get("body").isNull).isTrue()

        // A stale policy version is refused.
        val stale = call("PUT", "/api/v1/chat/policy", mapOf("rules" to emptyList<Any>()), c.ownerToken, mapOf("If-Match" to "\"1\""))
        assertThat(stale.status).isEqualTo(412)
    }
}
