package app.taallam.mobile

import app.taallam.mobile.api.AttendanceStatus
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.attendance.AttendanceIntent
import app.taallam.mobile.feature.attendance.AttendanceStore
import app.taallam.mobile.feature.attendance.SubmitOutcome
import app.taallam.mobile.feature.notifications.NotificationsIntent
import app.taallam.mobile.feature.notifications.NotificationsStore
import app.taallam.mobile.feature.timetable.TimetableIntent
import app.taallam.mobile.feature.timetable.TimetableStore
import app.taallam.mobile.offline.MemoryLocalStore
import app.taallam.mobile.offline.OpQueue
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.client.request.HttpRequestData
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.OutgoingContent
import io.ktor.http.headersOf
import kotlinx.coroutines.CompletableJob
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import kotlinx.coroutines.test.runTest
import kotlinx.io.IOException
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertNull
import kotlin.test.assertTrue

/** AT-3.3: attendance taken offline is kept, sent once on reconnect, and a server-side correction is surfaced, not overwritten. */
class OfflineAttendanceTest {
    private class FakeServer {
        var online = true
        /** The server handles the next request but the answer never reaches the device. */
        var dropNextReply = false
        val requests = mutableListOf<HttpRequestData>()
        val bodies = mutableListOf<String>()
        var route: (String, String) -> Pair<HttpStatusCode, String> = { _, _ -> HttpStatusCode.NotFound to """{"code":"not-found"}""" }

        fun api(): TaallamApi {
            val engine = MockEngine { request ->
                if (!online) throw IOException("no connection")
                requests += request
                val body = (request.body as? OutgoingContent.ByteArrayContent)?.bytes()?.decodeToString() ?: ""
                bodies += body
                val path = request.url.encodedPath + (request.url.encodedQuery.takeIf { it.isNotEmpty() }?.let { "?$it" } ?: "")
                val (status, json) = route("${request.method.value} $path", body)
                if (dropNextReply) {
                    dropNextReply = false
                    throw IOException("connection reset")
                }
                respond(json, status, headersOf(HttpHeaders.ContentType, "application/json"))
            }
            val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
            return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
        }
    }

    private val roster = """{"items":[{"classSectionId":"c1","className":{"ar":"الأول أ"},"onDate":"2026-12-10",
        "students":[{"id":"s1","fullName":{"ar":"يوسف"}},{"id":"s2","fullName":{"ar":"مريم"}},{"id":"s3","fullName":{"ar":"عمر"},"hasMedicalAlert":true}],
        "lessons":[{"periodNo":1,"startsAt":"08:00","endsAt":"08:45","subjectId":"math"}]}],"tombstones":[],"nextCursor":"h1","hasMore":false}"""

    @Test
    fun attendanceTakenOfflineIsSentOnceOnReconnect() = runTest {
        val job = SupervisorJob()
        val scope = CoroutineScope(Dispatchers.Default + job)
        val server = FakeServer()
        val applied = mutableSetOf<String>()
        server.route = { route, body ->
            when {
                route == "GET /api/v1/sync/rosters" -> HttpStatusCode.OK to roster
                route == "GET /api/v1/sync/rosters?since=h1" -> HttpStatusCode.OK to """{"items":[],"tombstones":[],"nextCursor":"h1","hasMore":false}"""
                route == "POST /api/v1/sync/ops" -> {
                    val ops = Json.parseToJsonElement(body).jsonArray
                    HttpStatusCode.OK to ops.joinToString(",", "[", "]") { op ->
                        val id = op.jsonObject["opId"]!!.jsonPrimitive.content
                        val status = if (applied.add(id)) "APPLIED" else "DUPLICATE"
                        """{"opId":"$id","status":"$status"}"""
                    }
                }
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val local = MemoryLocalStore()
        val api = server.api()
        val queue = OpQueue(local, api::pushOps)

        // Online once: the rosters are saved on the device.
        val store = AttendanceStore(api, local, queue, scope)
        store.dispatch(AttendanceIntent.Load)
        job.idle()
        assertEquals(listOf("c1"), store.state.value.rosters.map { it.classSectionId })

        // In a dead zone, a new session (app restarted) still has the class and takes attendance.
        server.online = false
        val offline = AttendanceStore(api, local, queue, scope)
        offline.dispatch(AttendanceIntent.Load)
        job.idle()
        assertTrue(offline.state.value.offline)
        offline.dispatch(AttendanceIntent.Open("c1"))
        offline.dispatch(AttendanceIntent.Mark("s2", AttendanceStatus.ABSENT))
        assertEquals(1, offline.state.value.absentCount)
        offline.dispatch(AttendanceIntent.Submit)
        job.idle()
        assertEquals(SubmitOutcome.QUEUED, offline.state.value.lastSubmit)
        assertEquals(1, offline.state.value.pending)
        assertEquals(0, server.requests.count { it.url.encodedPath == "/api/v1/sync/ops" })

        // Back online, but the answer to the first send is lost: the server applied it, the device still holds it.
        server.online = true
        server.dropNextReply = true
        offline.dispatch(AttendanceIntent.Sync)
        job.idle()
        assertEquals(1, offline.state.value.pending)
        assertEquals(1, applied.size)

        // The replay carries the same op id: the server answers DUPLICATE and the queue empties without applying twice.
        offline.dispatch(AttendanceIntent.Sync)
        job.idle()
        assertEquals(0, offline.state.value.pending)
        assertEquals(1, applied.size)
        assertTrue(offline.state.value.issues.isEmpty())
        val sent = Json.parseToJsonElement(server.bodies.last()).jsonArray.single().jsonObject
        assertEquals("attendance.submit", sent["type"]!!.jsonPrimitive.content)
        val records = sent["payload"]!!.jsonObject["records"]!!.jsonArray.associate {
            it.jsonObject["studentId"]!!.jsonPrimitive.content to it.jsonObject["status"]!!.jsonPrimitive.content
        }
        assertEquals(mapOf("s1" to "PRESENT", "s2" to "ABSENT", "s3" to "PRESENT"), records)
        assertEquals("2026-12-10", sent["payload"]!!.jsonObject["onDate"]!!.jsonPrimitive.content)

        // Nothing left to send: another sync posts nothing.
        val before = server.requests.size
        offline.dispatch(AttendanceIntent.Sync)
        job.idle()
        assertEquals(before, server.requests.size)
    }

    @Test
    fun lostResponseIsRetriedAndAnOfficeCorrectionIsSurfaced() = runTest {
        val job = SupervisorJob()
        val scope = CoroutineScope(Dispatchers.Default + job)
        val server = FakeServer()
        var answer = 0
        server.route = { route, body ->
            when (route) {
                "GET /api/v1/sync/rosters" -> HttpStatusCode.OK to roster
                "POST /api/v1/sync/ops" -> {
                    answer++
                    val id = Json.parseToJsonElement(body).jsonArray.single().jsonObject["opId"]!!.jsonPrimitive.content
                    when (answer) {
                        1 -> HttpStatusCode.ServiceUnavailable to """{"code":"unavailable"}"""
                        else -> HttpStatusCode.OK to """[{"opId":"$id","status":"CONFLICT","serverVersion":{"studentId":"s1","status":"ABSENT"}}]"""
                    }
                }
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val local = MemoryLocalStore()
        val api = server.api()
        val queue = OpQueue(local, api::pushOps)
        val store = AttendanceStore(api, local, queue, scope)
        store.dispatch(AttendanceIntent.Load)
        job.idle()
        store.dispatch(AttendanceIntent.Open("c1"))
        store.dispatch(AttendanceIntent.Submit)
        job.idle()
        // The server failed: the op stays queued with the same id.
        assertEquals(1, store.state.value.pending)
        val firstId = Json.parseToJsonElement(server.bodies.last()).jsonArray.single().jsonObject["opId"]!!.jsonPrimitive.content

        store.dispatch(AttendanceIntent.Sync)
        job.idle()
        val secondId = Json.parseToJsonElement(server.bodies.last()).jsonArray.single().jsonObject["opId"]!!.jsonPrimitive.content
        assertEquals(firstId, secondId)
        assertEquals(0, store.state.value.pending)
        val issue = store.state.value.issues.single()
        assertEquals("CONFLICT", issue.status)
        assertEquals("ABSENT", issue.serverVersion!!.jsonObject["status"]!!.jsonPrimitive.content)

        store.dispatch(AttendanceIntent.DismissIssues)
        job.idle()
        assertTrue(store.state.value.issues.isEmpty())
        assertTrue(queue.issues.isEmpty())
    }

    @Test
    fun timetableOpensOfflineAndAppliesTombstones() = runTest {
        val job = SupervisorJob()
        val scope = CoroutineScope(Dispatchers.Default + job)
        val server = FakeServer()
        fun lesson(id: String, day: Int, period: Int) =
            """{"id":"$id","dayOfWeek":$day,"periodNo":$period,"startsAt":"08:00","endsAt":"08:45","subjectId":"m","subjectName":{"ar":"الرياضيات"},"teacherId":"t1","groupName":{"ar":"الأول أ"}}"""
        server.route = { route, _ ->
            when (route) {
                "GET /api/v1/sync/timetable?limit=500" ->
                    HttpStatusCode.OK to """{"items":[${lesson("l1", 7, 1)},${lesson("l2", 1, 2)},${lesson("l3", 7, 2)}],"tombstones":[],"nextCursor":"c1","hasMore":false}"""
                "GET /api/v1/sync/timetable?limit=500&since=c1" -> HttpStatusCode.OK to """{"items":[],"tombstones":["l3"],"nextCursor":"c2","hasMore":false}"""
                "GET /api/v1/sync/timetable?limit=500&since=c2" -> HttpStatusCode.BadRequest to """{"code":"invalid-cursor"}"""
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val local = MemoryLocalStore()
        val api = server.api()
        val store = TimetableStore(api, local, scope, now = { "2026-12-10T08:00:00Z" })
        store.dispatch(TimetableIntent.Load)
        job.idle()
        // Sunday first, each day by period.
        assertEquals(listOf(7 to listOf("l1", "l3"), 1 to listOf("l2")), store.state.value.days.map { (d, l) -> d to l.map { it.id } })

        store.dispatch(TimetableIntent.Refresh)
        job.idle()
        assertEquals(listOf("l1", "l2"), store.state.value.days.flatMap { it.second }.map { it.id })

        // Offline: the saved copy opens.
        server.online = false
        val offline = TimetableStore(api, local, scope)
        offline.dispatch(TimetableIntent.Load)
        job.idle()
        assertTrue(offline.state.value.offline)
        assertEquals(2, offline.state.value.days.flatMap { it.second }.size)
        assertEquals("2026-12-10T08:00:00Z", offline.state.value.syncedAt)

        // A cursor the server no longer accepts rebuilds the copy from the start.
        server.online = true
        offline.dispatch(TimetableIntent.Refresh)
        job.idle()
        assertNull(offline.state.value.error)
        assertEquals(listOf("l1", "l3", "l2"), offline.state.value.days.flatMap { it.second }.map { it.id })
    }

    @Test
    fun parentReadsTheAbsenceAlert() = runTest {
        val job = SupervisorJob()
        val scope = CoroutineScope(Dispatchers.Default + job)
        val server = FakeServer()
        server.route = { route, _ ->
            when (route) {
                "GET /api/v1/notifications" -> HttpStatusCode.OK to """{"items":[{"id":"n1","eventKey":"attendance.student-absent","category":"ATTENDANCE",
                    "title":"غياب يوسف","body":"تغيّب يوسف اليوم 10/12/2026","deepLink":"taallam://students/s1/attendance","createdAt":"2026-12-10T08:05:00Z"}],"unreadCount":1}"""
                "POST /api/v1/notifications/read" -> HttpStatusCode.NoContent to ""
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = NotificationsStore(server.api(), scope)
        store.dispatch(NotificationsIntent.Load)
        job.idle()
        assertEquals(1, store.state.value.unread)
        assertEquals("غياب يوسف", store.state.value.items.single().title)
        store.dispatch(NotificationsIntent.Read("n1"))
        job.idle()
        assertEquals(0, store.state.value.unread)
        assertEquals("""{"ids":["n1"]}""", server.bodies.last())
    }
}

/** Waits (in real time: the HTTP engine runs on its own threads) until every coroutine the store launched has finished. */
private suspend fun CompletableJob.idle() = withContext(Dispatchers.Default) {
    withTimeout(10_000) {
        while (children.any { it.isActive }) delay(5)
    }
}
