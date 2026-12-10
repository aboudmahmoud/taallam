package app.taallam

import app.taallam.testsupport.ChatSchool
import app.taallam.testsupport.ChatTest
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.AfterAll
import org.junit.jupiter.api.Test
import org.junit.jupiter.api.TestInstance
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.boot.builder.SpringApplicationBuilder
import org.springframework.context.ApplicationContext
import org.springframework.context.ConfigurableApplicationContext
import org.springframework.messaging.converter.JacksonJsonMessageConverter
import org.springframework.messaging.simp.stomp.StompFrameHandler
import org.springframework.messaging.simp.stomp.StompHeaders
import org.springframework.messaging.simp.stomp.StompSession
import org.springframework.messaging.simp.stomp.StompSessionHandlerAdapter
import org.springframework.messaging.simp.user.SimpUserRegistry
import org.springframework.scheduling.concurrent.ThreadPoolTaskScheduler
import org.springframework.web.socket.WebSocketHttpHeaders
import org.springframework.web.socket.client.standard.StandardWebSocketClient
import org.springframework.web.socket.messaging.WebSocketStompClient
import tools.jackson.databind.JsonNode
import java.lang.reflect.Type
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.ExecutionException
import java.util.concurrent.TimeUnit

/**
 * AT-8.1: two API instances on one database. A teacher connected to instance A and a student connected to instance B
 * chat in their class group; messages sent over STOMP and over REST reach both, in the same order (by sequence number),
 * with acknowledgements, read receipts and typing crossing instances through PostgreSQL NOTIFY. A classmate who is not
 * connected gets an in-app notification; a bad token cannot connect; problems come back on the sender's error queue.
 */
@TestInstance(TestInstance.Lifecycle.PER_CLASS)
class ChatRealtimeIT : ChatTest() {
    @Autowired lateinit var applicationContext: ApplicationContext
    private var second: ConfigurableApplicationContext? = null

    @AfterAll
    fun stopSecond() {
        second?.close()
    }

    /** Instance B: the same application, its own port and broker, the same database and keys (as command-line arguments, which win over application.yml). */
    private fun startSecond(): ConfigurableApplicationContext = SpringApplicationBuilder(TaallamApplication::class.java)
        .run(
            *(sharedProperties() + mapOf(
                "server.port" to "0",
                "taallam.outbox.poll-interval-ms" to "3600000",
                "taallam.delayed-events.poll-interval-ms" to "3600000",
                "taallam.notification.sweep-interval-ms" to "3600000",
                "taallam.exams.auto-submit-interval-ms" to "3600000",
                "taallam.finance.daily-cron" to "-",
            )).map { (k, v) -> "--$k=$v" }.toTypedArray(),
        )
        .also { second = it }

    private class Client(val session: StompSession) {
        val chat = CopyOnWriteArrayList<JsonNode>()
        val acks = CopyOnWriteArrayList<JsonNode>()
        val errors = CopyOnWriteArrayList<JsonNode>()
    }

    private fun stompClient() = WebSocketStompClient(StandardWebSocketClient()).apply {
        messageConverter = JacksonJsonMessageConverter(json)
        taskScheduler = ThreadPoolTaskScheduler().apply { initialize() }
    }

    private fun connect(port: Int, token: String, registry: SimpUserRegistry, userId: String): Client {
        val headers = StompHeaders().apply { add("Authorization", "Bearer $token") }
        val session = stompClient().connectAsync("ws://localhost:$port/ws", WebSocketHttpHeaders(), headers, object : StompSessionHandlerAdapter() {}).get(10, TimeUnit.SECONDS)
        val c = Client(session)
        fun collect(dest: String, into: MutableList<JsonNode>) = session.subscribe(dest, object : StompFrameHandler {
            override fun getPayloadType(headers: StompHeaders): Type = JsonNode::class.java
            override fun handleFrame(headers: StompHeaders, payload: Any?) {
                into.add(payload as JsonNode)
            }
        })
        collect("/user/queue/chat", c.chat)
        collect("/user/queue/acks", c.acks)
        collect("/user/queue/errors", c.errors)
        // Subscriptions are registered asynchronously: wait until the instance's broker knows all three.
        eventually { registry.getUser(userId)?.sessions?.sumOf { it.subscriptions.size } == 3 }
        return c
    }

    private fun messages(c: Client): List<JsonNode> = c.chat.filter { it.get("type").asString() == "message" }.map { it.get("message") }

    @Test
    fun `two instances deliver the same conversation in the same order`() {
        val c: ChatSchool = chatSchool("chatrt", 82)
        savePolicy(c) { it["quietHours"] = null }
        val b = startSecond()
        val portB = b.environment.getProperty("local.server.port")!!.toInt()
        val registryA = applicationContext.getBean(SimpUserRegistry::class.java)
        val registryB = b.getBean(SimpUserRegistry::class.java)

        val teacher = connect(port, c.teacherToken, registryA, c.teacherUser)
        val student = connect(portB, c.studentTokens[0], registryB, c.studentUsers[0])

        val conv = call("POST", "/api/v1/conversations", mapOf("kind" to "CLASS", "contextRef" to c.s.classes["G1-A"]), c.teacherToken).expect(201)
        val id = conv.get("id").asString()
        assertThat(conv.get("members").values().map { it.get("userId").asString() }).containsAll(c.studentUsers + c.teacherUser)
        eventually { student.chat.any { it.get("type").asString() == "conversation" && it.get("conversationId").asString() == id } }

        // Interleave STOMP sends from instance B with REST sends on instance A.
        for (i in 1..3) {
            student.session.send("/app/chat.send", mapOf("conversationId" to id, "clientMsgId" to "s-$i", "body" to "سؤال رقم $i"))
            call("POST", "/api/v1/conversations/$id/messages", mapOf("clientMsgId" to "t-$i", "body" to "إجابة رقم $i"), c.teacherToken).expect(201)
        }
        eventually { messages(teacher).size == 6 && messages(student).size == 6 && student.acks.size == 3 }
        val seqA = messages(teacher).map { it.get("seq").asLong() }
        val seqB = messages(student).map { it.get("seq").asLong() }
        assertThat(seqA).containsExactly(1L, 2L, 3L, 4L, 5L, 6L)
        assertThat(seqB).isEqualTo(seqA)
        assertThat(messages(teacher).map { it.get("id").asString() }).isEqualTo(messages(student).map { it.get("id").asString() })
        assertThat(student.acks.map { it.get("clientMsgId").asString() }).containsExactlyInAnyOrder("s-1", "s-2", "s-3")
        assertThat(student.acks.map { it.get("seq").asLong() }).allMatch { it in 1L..6L }

        // A resend after a lost acknowledgement does not create a second message.
        student.session.send("/app/chat.send", mapOf("conversationId" to id, "clientMsgId" to "s-1", "body" to "سؤال رقم 1"))
        eventually { student.acks.size == 4 }
        assertThat(call("GET", "/api/v1/conversations/$id/messages", token = c.teacherToken).expect(200).values().toList()).hasSize(6)

        // Read receipt from B reaches A; typing crosses both ways, never to the typist. The teacher writes last, because sending
        // counts as reading: had the student's own message been the newest, there would be nothing left for them to read.
        call("POST", "/api/v1/conversations/$id/messages", mapOf("clientMsgId" to "t-4", "body" to "إجابة أخيرة"), c.teacherToken).expect(201)
        eventually { messages(student).size == 7 }
        student.session.send("/app/chat.read", mapOf("conversationId" to id, "lastReadSeq" to 7))
        eventually { teacher.chat.any { it.get("type").asString() == "read" && it.get("userId").asString() == c.studentUsers[0] && it.get("seq").asLong() == 7L } }
        student.session.send("/app/chat.typing", mapOf("conversationId" to id))
        eventually { teacher.chat.any { it.get("type").asString() == "typing" && it.get("displayName").asString() == "أحمد محمود" } }
        teacher.session.send("/app/chat.typing", mapOf("conversationId" to id))
        eventually { student.chat.any { it.get("type").asString() == "typing" && it.get("userId").asString() == c.teacherUser } }
        assertThat(student.chat.none { it.get("type").asString() == "typing" && it.get("userId").asString() == c.studentUsers[0] }).isTrue()

        // Problems go to the sender's error queue with the clientMsgId.
        student.session.send("/app/chat.send", mapOf("conversationId" to id, "clientMsgId" to "s-bad", "body" to "يا غبي"))
        eventually { student.errors.any { it.get("clientMsgId").asString() == "s-bad" } }
        assertThat(student.errors.first { it.get("clientMsgId").asString() == "s-bad" }.get("code").asString()).isEqualTo("message-blocked")

        // An edit made on A shows on B.
        val firstId = messages(student).first().get("id").asString()
        call("PATCH", "/api/v1/messages/$firstId", mapOf("pinned" to true), c.teacherToken).expect(200)
        eventually { student.chat.any { it.get("type").asString() == "update" && it.get("message").get("pinned").asBoolean() } }

        // The classmate is not connected: an in-app notification instead.
        eventually {
            while (relay.relayOnce() > 0) { /* drain */ }
            call("GET", "/api/v1/notifications", token = c.studentTokens[1]).expect(200).get("items").values().any { it.get("eventKey").asString() == "chat.message" }
        }

        // No connection without a valid token.
        assertThatThrownBy {
            stompClient().connectAsync("ws://localhost:$portB/ws", WebSocketHttpHeaders(), StompHeaders().apply { add("Authorization", "Bearer forged") }, object : StompSessionHandlerAdapter() {})
                .get(10, TimeUnit.SECONDS)
        }.isInstanceOf(ExecutionException::class.java)

        teacher.session.disconnect()
        student.session.disconnect()
    }

    /**
     * AT-8.3 at the protocol level the web and mobile clients use (STOMP over a raw WebSocket, the same queues and
     * frames): admin↔teacher, student↔teacher (supervised), admin↔parent and a class group all deliver live, both ways.
     */
    @Test
    fun `every pair of roles delivers in real time`() {
        val c: ChatSchool = chatSchool("chatpairs", 83)
        savePolicy(c) { doc ->
            doc["quietHours"] = null
            @Suppress("UNCHECKED_CAST")
            doc["rules"] = (doc["rules"] as List<Map<String, Any?>>).map { r ->
                if (r["senderRole"] == "student" && r["recipientRole"] == "teacher") r + mapOf("fromTime" to "00:00", "toTime" to "23:59") else r
            }
        }
        val registry = applicationContext.getBean(SimpUserRegistry::class.java)
        fun userOf(token: String) = call("GET", "/api/v1/auth/me", token = token).expect(200).get("user").get("id").asString()
        val ownerUser = userOf(c.ownerToken)
        val parentUser = userOf(c.parentToken)
        val owner = connect(port, c.ownerToken, registry, ownerUser)
        val teacher = connect(port, c.teacherToken, registry, c.teacherUser)
        val supervisor = connect(port, c.supervisorToken, registry, c.supervisorUser)
        val parent = connect(port, c.parentToken, registry, parentUser)
        val students = c.studentTokens.mapIndexed { i, t -> connect(port, t, registry, c.studentUsers[i]) }

        fun direct(token: String, other: String) = call("POST", "/api/v1/conversations", mapOf("kind" to "DIRECT", "memberIds" to listOf(other)), token).expect(201).get("id").asString()
        fun exchange(conversation: String, from: Client, to: Client, body: String) {
            from.session.send("/app/chat.send", mapOf("conversationId" to conversation, "clientMsgId" to "$conversation-$body", "body" to body))
            eventually { messages(to).any { it.get("conversationId").asString() == conversation && it.get("body").asString() == body } }
        }

        val ownerTeacher = direct(c.ownerToken, c.teacherUser)
        exchange(ownerTeacher, owner, teacher, "اجتماع الساعة العاشرة")
        exchange(ownerTeacher, teacher, owner, "تمام")

        val studentTeacher = direct(c.studentTokens[0], c.teacherUser)
        exchange(studentTeacher, students[0], teacher, "سؤال عن الواجب")
        exchange(studentTeacher, teacher, students[0], "راجع الدرس الثالث")
        // Supervised: the branch supervisor follows it live, as an observer.
        eventually { messages(supervisor).count { it.get("conversationId").asString() == studentTeacher } == 2 }

        val ownerParent = direct(c.ownerToken, parentUser)
        exchange(ownerParent, owner, parent, "موعد مجلس الآباء")
        exchange(ownerParent, parent, owner, "سأحضر")

        val group = call("POST", "/api/v1/conversations", mapOf("kind" to "CLASS", "contextRef" to c.s.classes["G1-A"]), c.teacherToken).expect(201).get("id").asString()
        teacher.session.send("/app/chat.send", mapOf("conversationId" to group, "clientMsgId" to "g-1", "body" to "اختبار قصير غدًا"))
        eventually { students.all { s -> messages(s).any { it.get("conversationId").asString() == group } } }
        exchange(group, students[1], teacher, "حاضر")
        eventually { messages(students[0]).any { it.get("conversationId").asString() == group && it.get("body").asString() == "حاضر" } }

        // Nobody got a conversation they are not part of.
        assertThat(messages(parent).map { it.get("conversationId").asString() }.toSet()).containsExactly(ownerParent)
        assertThat(messages(students[1]).map { it.get("conversationId").asString() }.toSet()).containsExactly(group)
        (listOf(owner, teacher, supervisor, parent) + students).forEach { it.session.disconnect() }
    }
}
