package app.taallam.mobile

import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.homework.HomeworkIntent
import app.taallam.mobile.feature.homework.HomeworkStore
import app.taallam.mobile.feature.homework.PickedFile
import app.taallam.mobile.feature.library.LibraryIntent
import app.taallam.mobile.feature.library.LibraryStore
import app.taallam.mobile.feature.plans.PlansIntent
import app.taallam.mobile.feature.plans.PlansStore
import app.taallam.mobile.offline.MemoryLocalStore
import app.taallam.mobile.offline.OpQueue
import app.taallam.mobile.ui.schoolToday
import app.taallam.mobile.util.Sha256
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.OutgoingContent
import io.ktor.http.headersOf
import io.ktor.utils.io.ByteReadChannel
import kotlinx.coroutines.CompletableJob
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import kotlinx.io.IOException
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertFalse
import kotlin.test.assertNotNull
import kotlin.test.assertNull
import kotlin.test.assertTrue
import kotlin.time.Clock
import kotlin.time.Instant

/** Step 5 on the phone: marking lessons taught offline (AT-5.1/R5.3), offline lesson reading (AT-5.2) and handing in homework. */
class LearningStoresTest {
    private class Reply(val status: HttpStatusCode, val body: ByteArray, val type: String = "application/json")

    private class FakeServer {
        var online = true
        var dropNextReply = false
        val requests = mutableListOf<Pair<String, Map<String, String>>>()
        var route: (String, ByteArray) -> Reply = { _, _ -> Reply(HttpStatusCode.NotFound, """{"code":"not-found"}""".encodeToByteArray()) }

        fun api(): TaallamApi {
            val engine = MockEngine { request ->
                if (!online) throw IOException("no connection")
                val body = when (val b = request.body) {
                    is OutgoingContent.ByteArrayContent -> b.bytes()
                    else -> ByteArray(0)
                }
                val path = request.url.encodedPath + (request.url.encodedQuery.takeIf { it.isNotEmpty() }?.let { "?$it" } ?: "")
                val key = "${request.method.value} $path"
                requests += key to request.headers.entries().associate { it.key to it.value.first() }
                val reply = route(key, body)
                if (dropNextReply) {
                    dropNextReply = false
                    throw IOException("connection reset")
                }
                respond(ByteReadChannel(reply.body), reply.status, headersOf(HttpHeaders.ContentType, reply.type))
            }
            val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
            return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
        }
    }

    private fun json(s: String) = Reply(HttpStatusCode.OK, s.encodeToByteArray())

    @Test
    fun lessonMarkedTaughtOfflineIsCountedOnceAfterReconnect() = runTest {
        val job = SupervisorJob()
        val scope = CoroutineScope(Dispatchers.Default + job)
        val server = FakeServer()
        val applied = mutableMapOf<String, String>() // opId → lessonId
        server.route = { route, body ->
            when (route) {
                "GET /api/v1/teaching-plans" -> json("""[{"id":"p1","syllabusId":"sy1","classSectionId":"c1","subjectId":"math","termId":"t1","status":"APPROVED",
                    "items":[{"lessonId":"l1","weekStart":"2026-11-29"},{"lessonId":"l2","weekStart":"2026-12-06"}]}]""")
                "GET /api/v1/teaching-assignments" -> json("""[{"id":"a1","subjectId":"math","classSectionId":"c1","className":{"ar":"الأول أ"},"subjectName":{"ar":"رياضيات","en":"Math"}}]""")
                "GET /api/v1/syllabi/sy1" -> json("""{"id":"sy1","subjectId":"math","gradeNodeId":"g1","academicYearId":"y1","units":[{"id":"u1","code":"U1","title":{"ar":"الأعداد"},"ordinal":1,
                    "lessons":[{"id":"l1","code":"L1","title":{"ar":"الجمع"},"ordinal":1},{"id":"l2","code":"L2","title":{"ar":"الطرح"},"ordinal":2}]}]}""")
                "GET /api/v1/teaching-plans/p1/deliveries" -> json(applied.values.distinct().joinToString(",", "[", "]") { """{"lessonId":"$it","taughtOn":"2026-12-10"}""" })
                "GET /api/v1/coverage?classId=c1&subjectId=math" -> json("""[{"planId":"p1","classSectionId":"c1","subjectId":"math","plannedToDate":2,"taughtToDate":${applied.size},"totalLessons":2,"weeksDelta":0.0,"status":"ON_TRACK"}]""")
                "POST /api/v1/sync/ops" -> {
                    val ops = Json.parseToJsonElement(body.decodeToString()).jsonArray
                    json(ops.joinToString(",", "[", "]") { op ->
                        val id = op.jsonObject["opId"]!!.jsonPrimitive.content
                        val lesson = op.jsonObject["payload"]!!.jsonObject["lessonId"]!!.jsonPrimitive.content
                        val status = if (applied.put(id, lesson) == null) "APPLIED" else "DUPLICATE"
                        """{"opId":"$id","status":"$status"}"""
                    })
                }
                else -> Reply(HttpStatusCode.NotFound, """{"code":"not-found"}""".encodeToByteArray())
            }
        }
        val local = MemoryLocalStore()
        val api = server.api()
        val queue = OpQueue(local, api::pushOps)

        val online = PlansStore(api, local, queue, scope)
        online.dispatch(PlansIntent.Load)
        job.idle()
        assertEquals(1, online.state.value.plans.size)
        assertEquals("الأول أ · رياضيات", online.state.value.plans.single().label?.ar)

        // Dead zone, app reopened: the plan and its lessons come from the device; the mark is queued.
        server.online = false
        val offline = PlansStore(api, local, queue, scope)
        offline.dispatch(PlansIntent.Load)
        job.idle()
        assertTrue(offline.state.value.offline)
        offline.dispatch(PlansIntent.Open("p1"))
        job.idle()
        assertEquals(listOf("L1", "L2"), offline.state.value.lessons.map { it.lesson.code })
        offline.dispatch(PlansIntent.MarkTaught("l1", "2026-12-10"))
        job.idle()
        assertEquals(1, offline.state.value.pending)
        assertTrue(offline.state.value.lessons.first().pending)
        assertEquals(1, offline.state.value.plans.single().taught)
        // Marking the same lesson again does not queue a second op.
        offline.dispatch(PlansIntent.MarkTaught("l1", "2026-12-10"))
        job.idle()
        assertEquals(1, queue.pendingCount)

        // Reconnect; the first reply is lost, the replay is a duplicate: one delivery on the server.
        server.online = true
        server.dropNextReply = true
        offline.dispatch(PlansIntent.Sync)
        job.idle()
        assertEquals(1, offline.state.value.pending)
        offline.dispatch(PlansIntent.Sync)
        job.idle()
        assertEquals(0, offline.state.value.pending)
        assertEquals(1, applied.size)
        val lesson = offline.state.value.lessons.first()
        assertTrue(lesson.taught)
        assertFalse(lesson.pending)
        assertEquals("ON_TRACK", offline.state.value.coverage?.status)
        job.cancel()
    }

    @Test
    fun savedLessonOpensOfflineAndACorruptDownloadIsRefused() = runTest {
        val job = SupervisorJob()
        val scope = CoroutineScope(Dispatchers.Default + job)
        val server = FakeServer()
        val image = byteArrayOf(1, 2, 3, 4, 5, 6, 7, 8)
        val pdf = "%PDF-1.7 worksheet".encodeToByteArray()
        var served = image
        val pkg = { """{"contentId":"k1","version":2,"title":{"ar":"الكسور"},"kind":"RICH_TEXT",
            "body":{"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"نصف"}]},{"type":"image","attrs":{"fileId":"f1"}}]},
            "assets":[{"fileId":"f1","fileName":"a.png","mime":"image/png","url":"http://files.test/f1?sig=x","sha256":"${Sha256.hex(image)}","size":${image.size}},
                      {"fileId":"f2","fileName":"ورقة.pdf","mime":"application/pdf","url":"http://files.test/f2?sig=y","sha256":"${Sha256.hex(pdf)}","size":${pdf.size}}]}""" }
        server.route = { route, _ ->
            when (route) {
                "GET /api/v1/content?limit=100" -> json("""{"items":[{"id":"k1","title":{"ar":"الكسور"},"kind":"RICH_TEXT","subjectId":"math","publishedVersion":2}]}""")
                "GET /api/v1/content/k1" -> json("""{"id":"k1","title":{"ar":"الكسور"},"kind":"RICH_TEXT","subjectId":"math","publishedVersion":2,"shownVersion":2,
                    "body":{"type":"doc","content":[]},"attachments":[]}""")
                "GET /api/v1/content/k1/offline-package" -> json(pkg())
                "GET /f1?sig=x" -> Reply(HttpStatusCode.OK, served, "image/png")
                "GET /f2?sig=y" -> Reply(HttpStatusCode.OK, pdf, "application/pdf")
                else -> Reply(HttpStatusCode.NotFound, """{"code":"not-found"}""".encodeToByteArray())
            }
        }
        val local = MemoryLocalStore()
        val api = server.api()

        // A tampered file (bytes differ from the published checksum) is not saved.
        served = byteArrayOf(9, 9, 9, 9, 9, 9, 9, 9)
        val store = LibraryStore(api, local, scope)
        store.dispatch(LibraryIntent.Load)
        job.idle()
        store.dispatch(LibraryIntent.Download("k1"))
        job.idle()
        assertEquals("download-corrupt", store.state.value.error)
        assertTrue(store.state.value.saved.isEmpty())

        served = image
        store.dispatch(LibraryIntent.Download("k1"))
        job.idle()
        assertNull(store.state.value.error)
        assertEquals(setOf("k1"), store.state.value.saved)
        // Signed file links are fetched without the bearer token.
        assertTrue(server.requests.filter { it.first.startsWith("GET /f") }.all { HttpHeaders.Authorization !in it.second })

        // Airplane mode, app reopened: the list falls back to saved lessons and the reader opens from the device.
        server.online = false
        val offline = LibraryStore(api, local, scope)
        offline.dispatch(LibraryIntent.Load)
        job.idle()
        assertTrue(offline.state.value.offline)
        assertEquals(listOf("k1"), offline.state.value.items.map { it.id })
        offline.dispatch(LibraryIntent.Open("k1"))
        job.idle()
        val reader = assertNotNull(offline.state.value.reader)
        assertTrue(reader.saved)
        assertTrue(image.contentEquals(reader.images["f1"]))
        assertEquals(listOf("ورقة.pdf"), reader.files.map { it.second })
        assertEquals(2, reader.version)

        offline.dispatch(LibraryIntent.Remove("k1"))
        assertTrue(offline.state.value.saved.isEmpty())
        assertNull(offline.state.value.reader)
        job.cancel()
    }

    @Test
    fun submissionRetryReusesUploadsAndIdempotencyKey() = runTest {
        val job = SupervisorJob()
        val scope = CoroutineScope(Dispatchers.Default + job)
        val server = FakeServer()
        var tickets = 0
        val submitted = mutableMapOf<String, String>() // idempotency key → submission id
        var mine = "NOT_SUBMITTED"
        server.route = { route, _ ->
            when (route) {
                "GET /api/v1/homework?limit=100" -> json("""{"items":[{"id":"h1","title":{"ar":"تمارين ص ١٢"},"dueAt":"2026-12-12T18:00:00Z","maxMarks":10,"status":"OPEN","mySubmissionStatus":"$mine"}]}""")
                "GET /api/v1/homework/h1" -> json("""{"id":"h1","title":{"ar":"تمارين ص ١٢"},"dueAt":"2026-12-12T18:00:00Z","maxMarks":10,"status":"OPEN","mySubmissionStatus":"$mine"}""")
                "GET /api/v1/homework/h1/submissions" -> json(if (submitted.isEmpty()) "[]" else """[{"id":"sub1","submittedAt":"2026-12-10T10:00:00Z","status":"SUBMITTED","attempt":1}]""")
                "POST /api/v1/files" -> { tickets++; json("""{"fileId":"file$tickets","uploadUrl":"http://api.test/api/v1/files/file$tickets/content?t=1"}""") }
                "POST /api/v1/homework/h1/submissions" -> {
                    val key = server.requests.last().second["Idempotency-Key"]!!
                    submitted.getOrPut(key) { "sub${submitted.size + 1}" }
                    mine = "SUBMITTED"
                    json("""{"id":"${submitted[key]}","submittedAt":"2026-12-10T10:00:00Z","status":"SUBMITTED","attempt":1}""")
                }
                else -> if (route.startsWith("PUT /api/v1/files/")) Reply(HttpStatusCode.NoContent, ByteArray(0))
                else Reply(HttpStatusCode.NotFound, """{"code":"not-found"}""".encodeToByteArray())
            }
        }
        val store = HomeworkStore(server.api(), scope)
        store.dispatch(HomeworkIntent.Load)
        job.idle()
        store.dispatch(HomeworkIntent.Open("h1"))
        job.idle()
        assertTrue(store.state.value.canSubmit)

        store.dispatch(HomeworkIntent.Submit)
        job.idle()
        assertEquals("submission-empty", store.state.value.error)

        store.dispatch(HomeworkIntent.Text("الإجابة ٤٢"))
        store.dispatch(HomeworkIntent.Attach(PickedFile("photo.jpg", "image/jpeg", byteArrayOf(1, 2, 3))))
        // The upload goes through, then the submit's reply is lost.
        server.dropNextReply = false
        val before = server.route
        var dropSubmitOnce = true
        server.route = { r, b -> if (r == "POST /api/v1/homework/h1/submissions" && dropSubmitOnce) { dropSubmitOnce = false; server.dropNextReply = true }; before(r, b) }
        store.dispatch(HomeworkIntent.Submit)
        job.idle()
        assertEquals("network", store.state.value.error)
        assertFalse(store.state.value.submitted)

        store.dispatch(HomeworkIntent.Submit)
        job.idle()
        assertTrue(store.state.value.submitted)
        assertEquals(1, tickets, "the photo is uploaded once")
        assertEquals(1, submitted.size, "both attempts carried the same idempotency key")
        assertEquals("SUBMITTED", store.state.value.open?.mySubmissionStatus)
        assertFalse(store.state.value.canSubmit)
        job.cancel()
    }

    @Test
    fun sha256MatchesStandardVectors() {
        assertEquals("e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855", Sha256.hex(ByteArray(0)))
        assertEquals("ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad", Sha256.hex("abc".encodeToByteArray()))
        assertEquals(
            "248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1",
            Sha256.hex("abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq".encodeToByteArray()),
        )
        assertEquals("cdc76e5c9914fb9281a1c7e284d73e67f1809a48a497200e046d39ccc7112cd0", Sha256.hex(ByteArray(1_000_000) { 'a'.code.toByte() }))
    }

    @Test
    fun schoolDateFollowsTheTenantTimeZone() {
        // 23:30 UTC on 9 Dec is already 10 Dec in Cairo (UTC+2).
        val clock = object : Clock { override fun now() = Instant.parse("2026-12-09T23:30:00Z") }
        assertEquals("2026-12-10", schoolToday("Africa/Cairo", clock))
        assertEquals("2026-12-09", schoolToday("UTC", clock))
    }
}

private suspend fun CompletableJob.idle() = withContext(Dispatchers.Default) {
    withTimeout(10_000) {
        while (children.any { it.isActive }) delay(5)
    }
}
