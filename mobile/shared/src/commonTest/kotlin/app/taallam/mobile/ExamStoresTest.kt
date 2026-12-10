package app.taallam.mobile

import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.exams.ExamIntent
import app.taallam.mobile.feature.exams.ExamPhase
import app.taallam.mobile.feature.exams.ExamStore
import app.taallam.mobile.feature.exams.Journal
import app.taallam.mobile.feature.exams.ResultsIntent
import app.taallam.mobile.feature.exams.ResultsStore
import app.taallam.mobile.offline.MemoryLocalStore
import app.taallam.mobile.ui.latinNumber
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.OutgoingContent
import io.ktor.http.headersOf
import io.ktor.utils.io.ByteReadChannel
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.delay
import kotlinx.coroutines.test.runTest
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import kotlinx.io.IOException
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertNotNull
import kotlin.test.assertNull
import kotlin.test.assertTrue
import kotlin.time.Clock

/** Step 7 on the phone: the exam journal survives going offline and a restart, and nothing is lost (AT-7.2/AT-7.3). */
class ExamStoresTest {
    private class FakeServer {
        var online = true
        val requests = mutableListOf<Triple<String, Map<String, String>, String>>()
        var route: (String, String) -> Pair<HttpStatusCode, String> = { _, _ -> HttpStatusCode.NotFound to """{"code":"not-found"}""" }

        fun api(): TaallamApi {
            val engine = MockEngine { request ->
                if (!online) throw IOException("no connection")
                val body = (request.body as? OutgoingContent.ByteArrayContent)?.bytes()?.decodeToString().orEmpty()
                val key = "${request.method.value} ${request.url.encodedPath}"
                requests += Triple(key, request.headers.entries().associate { it.key to it.value.first() }, body)
                val (status, reply) = route(key, body)
                respond(ByteReadChannel(reply.encodeToByteArray()), status, headersOf(HttpHeaders.ContentType, "application/json"))
            }
            val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
            return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
        }
    }

    private val now = Clock.System.now()
    private fun paper(status: String = "IN_PROGRESS", saved: String = "") = """{"attemptId":"att1","sittingId":"s1","title":{"ar":"امتحان"},"status":"$status","variantLabel":"A",
        "startedAt":"$now","deadlineAt":"${now.plus(kotlin.time.Duration.parse("1h"))}","serverTime":"$now","maxScore":3,
        "sections":[{"title":{"ar":"الأول"},"questions":[
          {"examQuestionId":"q1","number":1,"type":"SINGLE_CHOICE","marks":1,"options":[{"key":"0"},{"key":"1"}]},
          {"examQuestionId":"q2","number":2,"type":"ESSAY","marks":2$saved}]}]}"""

    private suspend fun until(check: () -> Boolean) = withContext(Dispatchers.Default) { withTimeout(5_000) { while (!check()) delay(10) } }

    @Test
    fun journalKeepsTheNewestAnswerAndResumesAboveTheServer() {
        val p = Json { ignoreUnknownKeys = true }.decodeFromString(app.taallam.mobile.api.AttemptPaper.serializer(), paper(saved = ""","savedResponse":{"text":"قديم"},"savedSeq":4"""))
        var j = Journal("att1").seed(p, now.toString())
        assertEquals(4, j.seq)
        assertTrue(j.pending().isEmpty())
        j = j.record("q1", ExamStore.choice(listOf("0")), "t").record("q1", ExamStore.choice(listOf("1")), "t")
        assertEquals(listOf("q1" to 6L), j.pending().map { it.examQuestionId to it.clientSeq })
        j = j.acknowledge(mapOf("q1" to 6)).acknowledge(mapOf("q1" to 5))
        assertTrue(j.pending().isEmpty())
        assertEquals(17.5, latinNumber("١٧٫٥"))
        assertEquals("1:00:00", ExamStore.clock(3_600_000))
    }

    @Test
    fun answersGivenOfflineSurviveARestartAndAreSentOnce() = runTest {
        val scope = CoroutineScope(Dispatchers.Default + SupervisorJob())
        val server = FakeServer()
        val held = mutableMapOf<String, Long>() // what the server keeps: newest sequence per question
        server.route = { key, body ->
            when (key) {
                "POST /api/v1/sittings/s1/attempts" -> HttpStatusCode.Created to paper()
                "GET /api/v1/attempts/att1" -> HttpStatusCode.OK to paper()
                "POST /api/v1/attempts/att1/answers" -> {
                    Json.parseToJsonElement(body).jsonArray.forEach { e ->
                        val id = e.jsonObject["examQuestionId"]!!.jsonPrimitive.content
                        held[id] = maxOf(held[id] ?: 0, e.jsonObject["clientSeq"]!!.jsonPrimitive.long)
                    }
                    HttpStatusCode.Accepted to """{"acknowledged":{${held.entries.joinToString(",") { "\"${it.key}\":${it.value}" }}},"serverTime":"$now"}"""
                }
                "POST /api/v1/attempts/att1/submit" -> HttpStatusCode.OK to """{"attemptId":"att1","status":"SUBMITTED","answered":2,"total":2}"""
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val local = MemoryLocalStore()
        val first = ExamStore(server.api(), local, scope, saveEveryMs = 0)
        first.dispatch(ExamIntent.Start("s1"))
        until { first.state.value.phase == ExamPhase.TAKING }
        assertTrue(server.requests.first().third.contains("\"deviceId\":\"${first.deviceId}\"")) // the attempt is bound to this install

        // The connection drops; the student keeps answering.
        server.online = false
        first.dispatch(ExamIntent.Answer("q1", ExamStore.choice(listOf("1"))))
        first.dispatch(ExamIntent.Answer("q2", ExamStore.text("نوحد المقامات")))
        first.flush()
        assertTrue(first.state.value.offline)
        assertEquals(2, first.state.value.unsent)

        // The app is killed and reopened, still offline at first, then back online.
        val second = ExamStore(server.api(), local, scope, saveEveryMs = 0)
        assertEquals(first.deviceId, second.deviceId)
        server.online = true
        second.dispatch(ExamIntent.Resume("att1"))
        until { second.state.value.phase == ExamPhase.TAKING }
        assertEquals(JsonPrimitive("نوحد المقامات"), second.state.value.answers["q2"]?.get("text"))
        second.flush()
        assertEquals(0, second.state.value.unsent)
        assertEquals(mapOf("q1" to 1L, "q2" to 2L), held)
        val saves = server.requests.filter { it.first == "POST /api/v1/attempts/att1/answers" }
        assertEquals(1, saves.size) // nothing reached the server while offline; one batch afterwards
        assertEquals(second.deviceId, saves.single().second["X-Device-Id"])

        // A changed answer goes with the submit, and the journal is cleared.
        second.dispatch(ExamIntent.Answer("q1", ExamStore.choice(listOf("0"))))
        second.dispatch(ExamIntent.Submit)
        until { second.state.value.phase == ExamPhase.DONE }
        val submitted = Json.parseToJsonElement(server.requests.last { it.first.endsWith("/submit") }.third).jsonArray
        assertEquals(listOf("q1"), submitted.map { it.jsonObject["examQuestionId"]!!.jsonPrimitive.content })
        assertEquals(3L, submitted.single().jsonObject["clientSeq"]!!.jsonPrimitive.long)
        assertNull(local.read("exam.journal.att1"))
        scope.coroutineContext[kotlinx.coroutines.Job]!!.cancel()
    }

    @Test
    fun aClosedAttemptShowsItsStatusInsteadOfAnError() = runTest {
        val scope = CoroutineScope(Dispatchers.Default + SupervisorJob())
        val server = FakeServer()
        var closed = false
        server.route = { key, _ ->
            when (key) {
                "POST /api/v1/sittings/s1/attempts" -> HttpStatusCode.Created to paper()
                "GET /api/v1/attempts/att1" -> HttpStatusCode.OK to paper(if (closed) "AUTO_SUBMITTED" else "IN_PROGRESS")
                "POST /api/v1/attempts/att1/answers" -> HttpStatusCode.Conflict to """{"code":"attempt-closed"}"""
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = ExamStore(server.api(), MemoryLocalStore(), scope, saveEveryMs = 0)
        store.dispatch(ExamIntent.Start("s1"))
        until { store.state.value.phase == ExamPhase.TAKING }
        closed = true
        store.dispatch(ExamIntent.Answer("q1", ExamStore.choice(listOf("0"))))
        store.flush()
        assertEquals(ExamPhase.DONE, store.state.value.phase)
        assertEquals("AUTO_SUBMITTED", store.state.value.doneStatus)
        scope.coroutineContext[kotlinx.coroutines.Job]!!.cancel()
    }

    @Test
    fun aParentAppealsAnExamResult() = runTest {
        val scope = CoroutineScope(Dispatchers.Default + SupervisorJob())
        val server = FakeServer()
        server.route = { key, _ ->
            when (key) {
                "GET /api/v1/results" -> HttpStatusCode.OK to """[{"studentId":"st1","subjectId":"math","periodKind":"MONTH","percent":80,"classSize":30},
                    {"studentId":"st1","subjectId":"math","periodKind":"EXAM","periodRef":"as1","percent":70,"classRank":2,"classSize":30}]"""
                "GET /api/v1/subjects" -> HttpStatusCode.OK to """[{"id":"math","code":"MATH","name":{"ar":"الرياضيات"}}]"""
                "GET /api/v1/appeals" -> HttpStatusCode.OK to """{"items":[]}"""
                "POST /api/v1/appeals" -> HttpStatusCode.Created to """{"id":"ap1","assessmentTitle":{"ar":"الشهري"},"reason":"x","status":"AWAITING_PAYMENT","fee":{"amountMinor":5000,"currency":"EGP"}}"""
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
        }
        val store = ResultsStore(server.api(), scope)
        store.dispatch(ResultsIntent.Load)
        until { store.state.value.results.size == 2 && !store.state.value.loading }
        val exam = store.state.value.results.first()
        assertEquals("EXAM", exam.periodKind) // exams first
        store.dispatch(ResultsIntent.OpenAppeal(exam))
        store.dispatch(ResultsIntent.Reason("قصير"))
        store.dispatch(ResultsIntent.SendAppeal)
        until { store.state.value.error != null }
        assertEquals("invalid-reason", store.state.value.error)
        store.dispatch(ResultsIntent.Reason("أرجو مراجعة السؤال الثالث"))
        store.dispatch(ResultsIntent.SendAppeal)
        until { store.state.value.filed != null }
        assertNotNull(store.state.value.appeals.singleOrNull { it.id == "ap1" })
        val body = Json.parseToJsonElement(server.requests.last { it.first == "POST /api/v1/appeals" }.third).jsonObject
        assertEquals(JsonObject(mapOf("assessmentId" to JsonPrimitive("as1"), "studentId" to JsonPrimitive("st1"), "reason" to JsonPrimitive("أرجو مراجعة السؤال الثالث"))), body)
        scope.coroutineContext[kotlinx.coroutines.Job]!!.cancel()
    }
}
