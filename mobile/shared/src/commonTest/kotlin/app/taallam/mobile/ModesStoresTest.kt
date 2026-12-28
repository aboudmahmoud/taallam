package app.taallam.mobile

import androidx.compose.ui.graphics.Color
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.login.LoginIntent
import app.taallam.mobile.feature.login.LoginStep
import app.taallam.mobile.feature.login.LoginStore
import app.taallam.mobile.feature.nursery.NurseryIntent
import app.taallam.mobile.feature.nursery.NurseryStore
import app.taallam.mobile.feature.university.UniversityIntent
import app.taallam.mobile.feature.university.UniversityStore
import app.taallam.mobile.feature.university.WindowPhase
import app.taallam.mobile.feature.university.ruleText
import app.taallam.mobile.ui.parseColor
import app.taallam.mobile.ui.permits
import app.taallam.mobile.ui.textOn
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.client.request.HttpRequestData
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.TextContent
import io.ktor.http.headersOf
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.runTest
import kotlinx.datetime.LocalDate
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertFalse
import kotlin.test.assertNull
import kotlin.test.assertTrue
import kotlin.time.Instant

/** Nursery, university and branded builds (Step 11). */
class ModesStoresTest {
    private fun api(requests: MutableList<HttpRequestData>, answer: (String, HttpRequestData) -> Pair<HttpStatusCode, String>?): TaallamApi {
        val engine = MockEngine { request ->
            requests += request
            val (status, body) = answer("${request.method.value} ${request.url.encodedPath}", request) ?: (HttpStatusCode.NotFound to """{"code":"not-found"}""")
            respond(body, status, headersOf(HttpHeaders.ContentType, "application/json"))
        }
        val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
        return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
    }

    private fun HttpRequestData.text() = (body as TextContent).text
    private fun ok(body: String) = HttpStatusCode.OK to body

    @Test
    fun aGuardianReadsTheDayAndManagesWhoCollects() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        var added = false
        val store = NurseryStore(api(requests) { r, q ->
            when (r) {
                "GET /api/v1/students" -> ok("""{"items":[{"id":"c1","fullName":{"ar":"ليلى"}},{"id":"c2","fullName":{"ar":"عمر"}}]}""")
                "GET /api/v1/nursery/daily-reports" -> ok(
                    if (q.url.parameters["studentId"] == "c1" && q.url.parameters["day"] == "2026-12-10")
                        """[{"id":"r","studentId":"c1","day":"2026-12-10","mood":"HAPPY","status":"SENT","entries":[{"kind":"MEAL","at":"10:00","data":{"meal":"أرز","amount":"كله"}}]}]"""
                    else "[]",
                )
                "GET /api/v1/nursery/pickup-authorizations" -> ok(if (added) """[{"id":"a1","studentId":"c1","fullName":"سعاد","phone":"+201001234567","source":"ADDED"}]""" else "[]")
                "POST /api/v1/nursery/pickup-authorizations" -> { added = true; HttpStatusCode.Created to """{"id":"a1","studentId":"c1","fullName":"سعاد","phone":"+201001234567"}""" }
                "POST /api/v1/nursery/pickup-authorizations/a1/code" -> HttpStatusCode.Created to """{"expiresAt":"2026-12-10T12:00:00Z","code":"123456"}"""
                "DELETE /api/v1/nursery/pickup-authorizations/a1" -> { added = false; HttpStatusCode.NoContent to "" }
                else -> null
            }
        }, this, LocalDate(2026, 12, 10))
        store.dispatch(NurseryIntent.Load)
        val loaded = store.state.first { it.report != null && !it.busy }
        assertEquals("أرز · كله", loaded.report!!.entries.single().text)

        store.dispatch(NurseryIntent.MoveDay(1)) // tomorrow has no report
        assertEquals(LocalDate(2026, 12, 10), store.state.value.day)

        store.dispatch(NurseryIntent.NameChanged("سعاد"))
        store.dispatch(NurseryIntent.PhoneChanged("12"))
        store.dispatch(NurseryIntent.AddPerson)
        assertEquals("invalid-phone", store.state.value.error)
        store.dispatch(NurseryIntent.PhoneChanged("01001234567"))
        store.dispatch(NurseryIntent.AddPerson)
        store.state.first { it.people.size == 1 && !it.busy }
        assertTrue(requests.single { it.method.value == "POST" }.text().contains(""""phone":"+201001234567""""))

        store.dispatch(NurseryIntent.AskCode("a1"))
        assertEquals("a1" to "123456", store.state.first { it.code != null && !it.busy }.code)
        store.dispatch(NurseryIntent.ConfirmRemove) // not asked yet: nothing is removed
        assertTrue(requests.none { it.method.value == "DELETE" })
        store.dispatch(NurseryIntent.AskRemove("a1"))
        store.dispatch(NurseryIntent.ConfirmRemove)
        assertNull(store.state.first { it.people.isEmpty() && !it.busy }.code)

        store.dispatch(NurseryIntent.SelectChild("c2"))
        assertNull(store.state.value.report, "the first child's day is gone at once")
        assertNull(store.state.first { !it.busy }.report)
    }

    @Test
    fun aStudentIsToldTheRuleThenRegistersAndDrops() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        var n = 0
        var answer = HttpStatusCode.UnprocessableEntity to """{"code":"prerequisite-unmet"}"""
        var mine = "[]"
        fun reg(status: String) = """{"id":"r1","sectionId":"x1","status":"$status","courseCode":"CS201","courseTitle":{"ar":"خوارزميات"},"creditHours":3}"""
        val store = UniversityStore(api(requests) { r, _ ->
            when (r) {
                "GET /api/v1/branches" -> ok("""[{"id":"b1","name":{"ar":"الرئيسي"}}]""")
                "GET /api/v1/academic-years" -> ok("""[{"id":"y1","startsOn":"2026-09-01","endsOn":"2027-06-30","status":"ACTIVE"}]""")
                "GET /api/v1/academic-years/y1/terms" -> ok("""[{"id":"t0","name":{"ar":"الصيف"},"startsOn":"2026-07-01","endsOn":"2026-08-30"},{"id":"t1","name":{"ar":"الخريف"},"startsOn":"2026-09-01","endsOn":"2027-01-30"}]""")
                "GET /api/v1/university/courses" -> ok("[]")
                "GET /api/v1/university/sections" -> ok("""[{"id":"x1","courseId":"c9","termId":"t1","code":"01","capacity":30,"enrolled":3,"courseCode":"CS201","courseTitle":{"ar":"خوارزميات"},"creditHours":3,"meetings":[]}]""")
                "GET /api/v1/university/registrations" -> ok(mine)
                "GET /api/v1/university/registration-windows/t1" -> ok("""{"opensAt":"2026-12-01T00:00:00Z","closesAt":"2026-12-20T00:00:00Z","withdrawUntil":"2026-12-30T00:00:00Z"}""")
                "GET /api/v1/university/students/s1/standing" -> ok("""{"studentId":"s1","cumulativeGpa":3.1,"creditsEarned":30,"standing":"GOOD","maxCredits":18}""")
                "POST /api/v1/university/registrations" -> answer
                "POST /api/v1/university/registrations/r1/drop" -> { mine = "[${reg("DROPPED")}]"; ok(reg("DROPPED")) }
                else -> null
            }
        }, { "s1" }, this, { Instant.parse("2026-12-10T10:00:00Z") }, { "key-${++n}" })
        store.dispatch(UniversityIntent.Load)
        val s = store.state.first { it.standing != null && !it.busy }
        assertEquals("t1", s.termId)
        assertEquals(WindowPhase.OPEN, s.phase)

        store.dispatch(UniversityIntent.Register("x1"))
        assertEquals("prerequisite-unmet", store.state.first { it.error != null && !it.busy }.error)
        answer = HttpStatusCode.ServiceUnavailable to "{}"
        store.dispatch(UniversityIntent.Register("x1"))
        store.state.first { it.error == "unknown" && !it.busy }
        answer = HttpStatusCode.Created to reg("REGISTERED")
        mine = "[${reg("REGISTERED")}]"
        store.dispatch(UniversityIntent.Register("x1"))
        val done = store.state.first { it.mine.isNotEmpty() && !it.busy }
        assertEquals(3.0, done.load)
        assertTrue(done.available.isEmpty())
        // A refusal ends its key; a server failure keeps it, so the retry cannot register twice.
        assertEquals(listOf("key-1", "key-2", "key-2"), requests.filter { it.url.encodedPath == "/api/v1/university/registrations" && it.method.value == "POST" }.map { it.headers["Idempotency-Key"] })

        store.dispatch(UniversityIntent.AskDrop("r1"))
        store.dispatch(UniversityIntent.ConfirmDrop)
        val dropped = store.state.first { it.dropping == null && !it.busy }
        assertEquals(0.0, dropped.load)
        assertEquals(1, dropped.available.size)
    }

    @Test
    fun prerequisitesReadAsOnTheWeb() {
        val rule = Json.parseToJsonElement("""{"all":[{"course":"MATH101","minGrade":"C"},{"any":[{"course":"CS101"},{"course":"CS102"}]}]}""") as JsonObject
        assertEquals("MATH101 (C) + (CS101 / CS102)", ruleText(rule))
        assertEquals("", ruleText(null))
    }

    @Test
    fun aBrandedBuildOpensOnItsInstitutionAndStaysThere() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        val client = api(requests) { r, _ -> if (r == "GET /api/v1/public/tenants/nile/branding") ok("""{"tenantCode":"nile","name":{"ar":"مدرسة النيل"},"primaryColor":"#1F4E9C"}""") else null }
        val store = LoginStore(client, TokenStore(), this, { "ar" }, "test", "nile")
        val s = store.state.first { it.institutionName.isNotEmpty() }
        assertEquals("مدرسة النيل", s.institutionName)
        assertEquals("#1F4E9C", s.primaryColor)
        store.dispatch(LoginIntent.ChangeTenant)
        assertEquals(LoginStep.PHONE, store.state.value.step)
        assertEquals("nile", store.state.value.tenantCode)
    }

    @Test
    fun brandColoursKeepTextReadable() {
        assertEquals(Color(0xFF1F4E9C), parseColor("#1F4E9C"))
        assertNull(parseColor("red"))
        assertEquals(Color.White, textOn(Color(0xFF0F6E56)))
        assertEquals(Color(0xFF1C2321), textOn(Color(0xFFF2A541)))
    }

    @Test
    fun anInstitutionsStarDoesNotCoverThePlatform() {
        assertFalse(permits(listOf("*"), "platform:tenant:view"))
        assertTrue(permits(listOf("platform:*"), "platform:tenant:view"))
        assertTrue(permits(listOf("*"), "people:student:view"))
    }
}
