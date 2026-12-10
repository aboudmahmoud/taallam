package app.taallam.mobile

import app.taallam.mobile.api.ChatEvent
import app.taallam.mobile.api.ChatMessage
import app.taallam.mobile.api.SendAck
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.chat.ChatIntent
import app.taallam.mobile.feature.chat.ChatLine
import app.taallam.mobile.feature.chat.ChatLines
import app.taallam.mobile.feature.chat.ChatRealtime
import app.taallam.mobile.feature.chat.ChatStore
import app.taallam.mobile.feature.chat.LineState
import app.taallam.mobile.feature.chat.LiveEvent
import app.taallam.mobile.feature.chat.LiveStatus
import app.taallam.mobile.feature.chat.StompCodec
import app.taallam.mobile.feature.chat.StompFrame
import app.taallam.mobile.feature.chat.toLine
import app.taallam.mobile.feature.homework.PickedFile
import app.taallam.mobile.feature.tickets.TicketsIntent
import app.taallam.mobile.feature.tickets.TicketsStore
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.client.request.HttpRequestData
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.OutgoingContent
import io.ktor.http.content.TextContent
import io.ktor.http.headersOf
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.runTest
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertNull
import kotlin.test.assertTrue

/** Step 8 on the phone: chat (live and REST fallback, photos, voice notes, receipts) and tickets. */
class ChatStoresTest {
    private class FakeRealtime : ChatRealtime {
        override val status = MutableStateFlow(LiveStatus.OFFLINE)
        override val events = MutableSharedFlow<LiveEvent>(extraBufferCapacity = 16)
        val sent = mutableListOf<Pair<String, String>>()
        override fun start(scope: CoroutineScope) = Unit
        override fun stop() = Unit
        override fun send(destination: String, json: String): Boolean {
            if (status.value != LiveStatus.CONNECTED) return false
            sent += destination to json
            return true
        }
    }

    private fun api(requests: MutableList<HttpRequestData>, route: (String, String) -> Pair<HttpStatusCode, String>): TaallamApi {
        val engine = MockEngine { request ->
            requests += request
            val body = when (val b = request.body) {
                is TextContent -> b.text
                is OutgoingContent.ByteArrayContent -> b.bytes().decodeToString()
                else -> ""
            }
            val query = request.url.encodedQuery.takeIf { it.isNotEmpty() }?.let { "?$it" } ?: ""
            val (status, reply) = route("${request.method.value} ${request.url.encodedPath}$query", body)
            respond(reply, status, headersOf(HttpHeaders.ContentType, "application/json"))
        }
        val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
        return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
    }

    private fun msg(seq: Long, body: String, sender: String = "t1", client: String = "c$seq", kind: String = "TEXT", files: String = "") =
        """{"id":"m$seq","conversationId":"k1","seq":$seq,"clientMsgId":"$client","senderId":"$sender","senderName":"أ. منى","kind":"$kind","body":${if (body.isEmpty()) "null" else "\"$body\""},
           "attachments":[$files],"sentAt":"2026-12-10T08:0$seq:00Z"}"""

    private val conversation = """{"id":"k1","kind":"DIRECT","title":{"ar":"أ. منى"},"unreadCount":1,"myRole":"MEMBER","lastReadSeq":1,
        "members":[{"userId":"u1","displayName":"ولي الأمر","role":"MEMBER","lastReadSeq":1},{"userId":"t1","displayName":"أ. منى","role":"MEMBER","lastReadSeq":2}]}"""

    @Test
    fun stompFramesRoundTripAndSplitAcrossChunks() {
        val text = StompCodec.encode(StompFrame("SEND", mapOf("destination" to "/app/chat.send", "note" to "a:b\nc"), """{"body":"مرحبا"}"""))
        val (frames, rest) = StompCodec.decode("\n" + text)
        assertEquals("", rest)
        assertEquals(StompFrame("SEND", mapOf("destination" to "/app/chat.send", "note" to "a:b\nc"), """{"body":"مرحبا"}"""), frames.single())
        assertTrue(StompCodec.encode(StompFrame("CONNECT", mapOf("Authorization" to "Bearer a:b"))).contains("Authorization:Bearer a:b"), "CONNECT headers are not escaped")
        val (first, tail) = StompCodec.decode("MESSAGE\nsubscription:sub-0\n\nأ\u0000MESSAGE\nsubscription:sub-1\n\nب")
        assertEquals(listOf("أ"), first.map { it.body })
        assertEquals("sub-1", StompCodec.decode(tail + "\u0000").first.single().headers["subscription"])
        val body = "سلام\u0000x"
        val sized = StompCodec.decode("MESSAGE\ncontent-length:${body.encodeToByteArray().size}\n\n$body\u0000").first.single()
        assertEquals(body, sized.body, "content-length counts UTF-8 bytes and allows a NUL inside")
    }

    @Test
    fun linesMergeBySeqAndPendingOnesFollow() {
        val stored = { seq: Long, body: String, client: String -> ChatLine(client, "m$seq", seq, "t1", body = body, sentAt = "x") }
        var list = ChatLines.merge(emptyList(), listOf(stored(2, "ب", "c2"), stored(1, "أ", "c1")))
        list = list + ChatLine("mine", senderId = "u1", body = "جديد", sentAt = "x", state = LineState.SENDING) +
            ChatLine("lost", senderId = "u1", body = "x", sentAt = "x", state = LineState.SENDING)
        list = ChatLines.merge(list, listOf(stored(3, "جديد", "mine"), stored(2, "ب (معدلة)", "c2")))
        list = ChatLines.fail(list, "lost", "chat-quiet-hours")
        assertEquals(listOf("أ", "ب (معدلة)", "جديد", "x"), list.map { it.body })
        assertEquals(LineState.FAILED, list.last().state)
        assertEquals(3, ChatLines.lastSeq(list))
    }

    @Test
    fun liveChatSendsOverStompReceivesAndShowsPolicyRefusals() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        val live = FakeRealtime().apply { status.value = LiveStatus.CONNECTED }
        val server = api(requests) { route, _ ->
            when (route) {
                "GET /api/v1/conversations?limit=200" -> HttpStatusCode.OK to """{"items":[$conversation]}"""
                "GET /api/v1/conversations/k1" -> HttpStatusCode.OK to conversation
                "GET /api/v1/conversations/k1/messages?limit=100" -> HttpStatusCode.OK to "[${msg(1, "صباح الخير")},${msg(2, "أهلًا")}]"
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = ChatStore(server, { "u1" }, backgroundScope, live)
        store.dispatch(ChatIntent.Load)
        store.state.first { it.conversations.isNotEmpty() }
        store.dispatch(ChatIntent.Open("k1"))
        store.state.first { it.lines.size == 2 }
        // Opening reads up to the newest message, over the live connection.
        store.state.first { it.open?.lastReadSeq == 2L }
        assertTrue(live.sent.any { it.first == "/app/chat.read" && it.second.contains(""""lastReadSeq":2""") })

        live.events.emit(LiveEvent.Event(ChatEvent("typing", "k1", userId = "t1", displayName = "أ. منى")))
        store.state.first { it.typing["k1"] == "أ. منى" }
        live.events.emit(LiveEvent.Event(ChatEvent("message", "k1", message = kotlinx.serialization.json.Json.decodeFromString(ChatMessage.serializer(), msg(3, "هل وصل الواجب؟")))))
        val got = store.state.first { it.lines.size == 3 }
        assertNull(got.typing["k1"], "a message ends the typing indicator")

        store.dispatch(ChatIntent.Send("نعم وصل"))
        val sending = store.state.first { s -> s.lines.any { it.state == LineState.SENDING } }.lines.last()
        assertTrue(live.sent.any { it.first == "/app/chat.send" && it.second.contains(sending.clientMsgId) && it.second.contains(""""conversationId":"k1"""") })
        live.events.emit(LiveEvent.Ack(SendAck(sending.clientMsgId, "k1", id = "m4", seq = 4)))
        store.state.first { s -> s.lines.last().seq == 4L && s.lines.last().state == LineState.SENT }

        store.dispatch(ChatIntent.Send("رسالة ثانية"))
        val second = store.state.first { s -> s.lines.last().state == LineState.SENDING }.lines.last()
        live.events.emit(LiveEvent.Failed(SendAck(second.clientMsgId, "k1", code = "chat-quiet-hours")))
        val failed = store.state.first { s -> s.lines.last().state == LineState.FAILED }.lines.last()
        assertEquals("chat-quiet-hours", failed.error)
        assertTrue(requests.none { it.url.encodedPath.endsWith("/messages") && it.method.value == "POST" }, "nothing went over REST while live")

        // The teacher reads my message: the direct chat shows it as seen.
        live.events.emit(LiveEvent.Event(ChatEvent("read", "k1", userId = "t1", seq = 4)))
        val read = store.state.first { s -> s.open?.members?.first { it.userId == "t1" }?.lastReadSeq == 4L }
        assertTrue(ChatLines.seen(read.open!!, read.lines.first { it.seq == 4L }, "u1"))
    }

    @Test
    fun offlineSendsGoOverRestOnceAndReconnectFillsTheGap() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        val live = FakeRealtime()
        val stored = mutableMapOf<String, String>() // clientMsgId → message
        var failNext = true
        val server = api(requests) { route, body ->
            when {
                route == "GET /api/v1/conversations?limit=200" -> HttpStatusCode.OK to """{"items":[$conversation]}"""
                route == "GET /api/v1/conversations/k1" -> HttpStatusCode.OK to conversation
                route == "GET /api/v1/conversations/k1/messages?limit=100" -> HttpStatusCode.OK to "[${msg(1, "صباح الخير")}]"
                route == "GET /api/v1/conversations/k1/messages?limit=200&afterSeq=2" -> HttpStatusCode.OK to "[${msg(3, "فاتك هذا")}]"
                route == "POST /api/v1/files" -> HttpStatusCode.Created to """{"fileId":"f1","uploadUrl":"http://api.test/api/v1/files/f1/content"}"""
                route == "PUT /api/v1/files/f1/content" -> HttpStatusCode.OK to "{}"
                route == "POST /api/v1/conversations/k1/messages" -> {
                    if (failNext) {
                        failNext = false
                        HttpStatusCode.ServiceUnavailable to """{"code":"unavailable"}"""
                    } else {
                        val client = Regex(""""clientMsgId":"([^"]+)"""").find(body)!!.groupValues[1]
                        val voice = body.contains(""""kind":"VOICE"""")
                        HttpStatusCode.Created to stored.getOrPut(client) {
                            if (voice) msg(2, "", sender = "u1", client = client, kind = "VOICE", files = """{"fileId":"f1","mime":"audio/mp4"}""")
                            else msg(2, "مرحبا", sender = "u1", client = client)
                        }
                    }
                }
                route.endsWith("/read") -> HttpStatusCode.NoContent to ""
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = ChatStore(server, { "u1" }, backgroundScope, live)
        store.dispatch(ChatIntent.Load)
        store.state.first { it.conversations.isNotEmpty() }
        store.dispatch(ChatIntent.Open("k1"))
        store.state.first { it.lines.size == 1 }

        // A voice note while offline: uploaded as a CHAT file, then sent over REST; the first try fails.
        store.dispatch(ChatIntent.SendFile(PickedFile("voice.m4a", "audio/mp4", byteArrayOf(0, 0, 0, 24, 102, 116, 121, 112)), "VOICE", 4200))
        val failed = store.state.first { s -> s.lines.lastOrNull()?.state == LineState.FAILED }.lines.last()
        assertEquals("unavailable", failed.error)
        assertEquals(4200, failed.durationMs)
        store.dispatch(ChatIntent.Retry(failed.clientMsgId))
        val sent = store.state.first { s -> s.lines.lastOrNull()?.seq == 2L }.lines.last()
        assertEquals(listOf("f1"), sent.fileIds)
        assertEquals("VOICE", sent.kind)
        val uploads = requests.count { it.url.encodedPath == "/api/v1/files" }
        assertEquals(1, uploads, "a retry resends without uploading the note again")
        val posts = requests.filter { it.url.encodedPath == "/api/v1/conversations/k1/messages" && it.method.value == "POST" }
        assertEquals(2, posts.size)
        assertEquals(1, posts.map { Regex(""""clientMsgId":"([^"]+)"""").find((it.body as TextContent).text)!!.groupValues[1] }.distinct().size, "the retry keeps the same clientMsgId")
        assertTrue((posts.first().body as TextContent).text.contains(""""fileIds":["f1"]"""))

        // Offline receipts go over REST.
        store.state.first { it.open?.lastReadSeq == 2L }
        withContext(Dispatchers.Default) { withTimeout(5000) { while (requests.none { it.url.encodedPath == "/api/v1/conversations/k1/read" }) delay(10) } }

        // Back online: what was missed comes from REST after the last seq held.
        live.status.value = LiveStatus.CONNECTED
        live.events.emit(LiveEvent.Connected)
        val filled = store.state.first { it.lines.size == 3 }
        assertEquals(listOf(1L, 2L, 3L), filled.lines.map { it.seq })
        assertEquals("فاتك هذا", filled.lines.last().body)
    }

    @Test
    fun parentRaisesATicketCommentsAndRatesTheResolution() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        var status = "OPEN"
        var version = 1
        fun ticket() = """{"id":"x1","number":"T-2026-000001","kind":"COMPLAINT","subject":"تأخر الحافلة","body":"الحافلة تتأخر","raisedBy":"u1","status":"$status","priority":"NORMAL",
            "slaDueAt":"2026-12-13T08:00:00Z","createdAt":"2026-12-10T08:00:00Z","version":$version,"comments":[{"id":"k1","authorName":"ولي الأمر","body":"أرجو الاهتمام","createdAt":"2026-12-10T08:05:00Z"}]}"""
        val server = api(requests) { route, body ->
            when (route) {
                "GET /api/v1/tickets?limit=200" -> HttpStatusCode.OK to """{"items":[]}"""
                "POST /api/v1/tickets" -> HttpStatusCode.Created to ticket()
                "GET /api/v1/tickets/x1" -> HttpStatusCode.OK to ticket()
                "POST /api/v1/tickets/x1/comments" -> HttpStatusCode.Created to """{"id":"k2","body":"x","createdAt":"2026-12-10T09:00:00Z"}"""
                "PATCH /api/v1/tickets/x1" -> {
                    status = if (body.contains("CLOSED")) "CLOSED" else "OPEN"
                    version++
                    HttpStatusCode.OK to ticket()
                }
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = TicketsStore(server, this)
        store.dispatch(TicketsIntent.Load)
        store.state.first { !it.loading }
        store.dispatch(TicketsIntent.Create("COMPLAINT", " ", "x"))
        assertEquals("subject-required", store.state.value.error)
        store.dispatch(TicketsIntent.Create("COMPLAINT", "تأخر الحافلة", "الحافلة تتأخر"))
        store.state.first { it.open?.id == "x1" && !it.busy }
        store.dispatch(TicketsIntent.Comment("هل من جديد؟"))
        store.state.first { !it.busy && requests.any { r -> r.url.encodedPath.endsWith("/comments") } }

        status = "RESOLVED"
        store.dispatch(TicketsIntent.Open("x1"))
        store.state.first { it.open?.status == "RESOLVED" }
        store.dispatch(TicketsIntent.Rate(5))
        store.state.first { it.open?.status == "CLOSED" }
        val patch = requests.single { it.method.value == "PATCH" }
        assertEquals("\"1\"", patch.headers[HttpHeaders.IfMatch])
        val text = (patch.body as TextContent).text
        assertTrue(text.contains(""""status":"CLOSED"""") && text.contains(""""satisfaction":5"""), text)
    }

    @Test
    fun storedMessagesKeepTheirAttachments() {
        val m = kotlinx.serialization.json.Json { ignoreUnknownKeys = true }.decodeFromString(
            ChatMessage.serializer(), msg(5, "", kind = "IMAGE", files = """{"fileId":"img1","mime":"image/jpeg","size":1200}"""),
        )
        assertEquals(listOf("img1"), m.toLine().fileIds)
    }
}
