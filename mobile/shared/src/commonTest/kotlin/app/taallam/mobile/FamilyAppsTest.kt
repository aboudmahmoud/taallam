package app.taallam.mobile

import app.taallam.mobile.api.LocalizedText
import app.taallam.mobile.api.Me
import app.taallam.mobile.api.Occurrence
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.SessionVault
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.family.FamilyIntent
import app.taallam.mobile.feature.family.FamilyStore
import app.taallam.mobile.feature.family.WeekStore
import app.taallam.mobile.feature.login.AppKind
import app.taallam.mobile.feature.login.LoginIntent
import app.taallam.mobile.feature.login.LoginStep
import app.taallam.mobile.feature.login.LoginStore
import app.taallam.mobile.ui.Screen
import app.taallam.mobile.ui.homeTiles
import app.taallam.mobile.ui.permits
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.OutgoingContent
import io.ktor.http.headersOf
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.test.runTest
import kotlinx.datetime.LocalDate
import kotlinx.datetime.TimeZone
import kotlinx.io.IOException
import kotlinx.serialization.json.Json
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertFalse
import kotlin.test.assertNull
import kotlin.test.assertTrue
import kotlin.time.Clock
import kotlin.time.Duration.Companion.hours
import kotlin.time.Instant

/** The apps for students and parents (ADR-0025): signing in by phone alone, staying signed in, and the home page. */
class FamilyAppsTest {
    private val json = Json { ignoreUnknownKeys = true }
    private val requests = mutableListOf<Pair<String, String>>()

    private fun account(tenant: String, user: String, role: String = "parent") =
        """{"tenantCode":"$tenant","tenantName":{"ar":"$tenant"},"userId":"$user","displayName":"طارق","roleKey":"$role","roleName":{"ar":"$role"}}"""

    private fun api(tokens: TokenStore, route: (String) -> Pair<Int, String>) = TaallamApi(
        "http://api.test/", tokens, { "ar" },
        HttpClient(
            MockEngine { r ->
                val path = "${r.method.value} ${r.url.encodedPath}"
                requests += path to ((r.body as? OutgoingContent.ByteArrayContent)?.bytes()?.decodeToString() ?: r.url.encodedQuery)
                val (status, body) = route(path)
                respond(body, HttpStatusCode.fromValue(status), headersOf(HttpHeaders.ContentType, "application/json"))
            },
        ),
    )

    private fun TestScope.login(kind: AppKind, accounts: String, tokens: TokenStore, fixed: String? = null, mode: String = """{"mode":"PRODUCTION","accounts":[]}"""): LoginStore {
        val client = api(tokens) { path ->
            when (path) {
                "GET /api/v1/public/sign-in-mode" -> 200 to mode
                "GET /api/v1/public/tenants/demo/branding" -> 200 to """{"tenantCode":"demo","name":{"ar":"مدرسة النور"}}"""
                "POST /api/v1/auth/phone/request" -> 202 to """{"challengeId":"c1","expiresAt":"2030-01-01T00:00:00Z","resendAfterSeconds":60,"code":"111222"}"""
                "POST /api/v1/auth/phone/accounts" -> 200 to """{"accounts":[$accounts]}"""
                "POST /api/v1/auth/token" -> 200 to """{"accessToken":"at","refreshToken":"rt","expiresIn":600}"""
                else -> 404 to """{"status":404,"code":"not-found"}"""
            }
        }
        return LoginStore(client, tokens, this, { "ar" }, "phone", fixed, kind)
    }

    private suspend fun LoginStore.settle() = state.first { !it.busy }

    private suspend fun LoginStore.proveTo(step: LoginStep?) {
        dispatch(LoginIntent.PhoneChanged("01000000007"))
        dispatch(LoginIntent.SendCode)
        assertEquals("111222", state.first { it.step == LoginStep.CODE && !it.busy }.code)
        dispatch(LoginIntent.Verify)
        settle()
        step?.let { assertEquals(it, state.value.step) }
    }

    @Test
    fun aParentSignsInWithTheirPhoneAlone() = runTest {
        val tokens = TokenStore()
        val store = login(AppKind.PARENT, account("demo", "u1"), tokens)
        assertEquals(LoginStep.PHONE, store.state.value.step)
        store.proveTo(null)
        assertTrue(tokens.signedIn.value)
        assertEquals("demo", tokens.tenantCode)
        assertTrue(requests.none { "branding" in it.first }, "no institution was asked for")
        val sent = requests.last().second
        listOf("\"grantType\":\"phone\"", "\"userId\":\"u1\"", "\"audience\":\"PARENT\"", "\"code\":\"111222\"").forEach { assertTrue(it in sent, "$it in $sent") }
    }

    @Test
    fun severalInstitutionsAreOfferedAndOneIsOpened() = runTest {
        val tokens = TokenStore()
        val store = login(AppKind.PARENT, account("demo", "u1") + "," + account("demo-nursery", "u2"), tokens)
        store.proveTo(LoginStep.ACCOUNT)
        assertFalse(tokens.signedIn.value)
        store.dispatch(LoginIntent.Choose(store.state.value.accounts.last()))
        store.settle()
        assertEquals("demo-nursery", tokens.tenantCode)
    }

    @Test
    fun anInstitutionsOwnAppOpensOnlyItsOwnAccount() = runTest {
        val tokens = TokenStore()
        val store = login(AppKind.PARENT, account("demo", "u1") + "," + account("demo-nursery", "u2"), tokens, fixed = "demo")
        store.state.first { it.institutionName == "مدرسة النور" && !it.busy }
        store.proveTo(null)
        assertEquals("demo", tokens.tenantCode)
    }

    @Test
    fun aPhoneNoSchoolKnowsIsToldSo() = runTest {
        val tokens = TokenStore()
        val store = login(AppKind.STUDENT, "", tokens)
        store.proveTo(LoginStep.CODE)
        assertEquals("no-student-account", store.state.value.error)
        assertFalse(tokens.signedIn.value)
    }

    @Test
    fun theStageServerOffersOnlyThisAppsAccountsAndOnePressEnters() = runTest {
        val tokens = TokenStore()
        val mode = """{"mode":"STAGE","accounts":[${account("demo", "t1", "teacher")},${account("demo", "s1", "student")},${account("demo-university", "s2", "student")}]}"""
        val store = login(AppKind.STUDENT, "", tokens, mode = mode)
        store.dispatch(LoginIntent.Start)
        val state = store.state.first { it.step == LoginStep.STAGE }
        assertEquals(listOf("s1", "s2"), state.stage.map { it.userId })
        store.dispatch(LoginIntent.Enter(state.stage.first()))
        store.settle()
        assertTrue(tokens.signedIn.value)
        assertTrue("\"grantType\":\"quick\"" in requests.last().second)
    }

    private class Vault(var kept: String? = null) : SessionVault {
        override fun load() = kept
        override fun save(value: String?) { kept = value }
    }

    @Test
    fun theSessionSurvivesClosingTheAppAndSigningOutForgetsIt() {
        val vault = Vault()
        TokenStore(vault = vault).save("demo", TokenResponse("a1", "r1", 600))
        assertFalse("a1" in vault.kept!!, "the access token is never kept")
        val reopened = TokenStore(vault = vault)
        assertTrue(reopened.signedIn.value)
        assertEquals("demo", reopened.tenantCode)
        reopened.clear()
        assertNull(vault.kept)
        assertFalse(TokenStore(vault = vault).signedIn.value)
    }

    @Test
    fun onlyTheServersRefusalEndsASession() = runTest {
        val now = object : Clock { var at = Instant.parse("2026-12-10T08:00:00Z"); override fun now() = at }
        val tokens = TokenStore(now).apply { save("demo", TokenResponse("a1", "r1", 600)) }
        now.at += 2.hours
        var online = false
        val client = api(tokens) { if (online) 401 to """{"status":401,"code":"invalid-credentials"}""" else throw IOException("no connection") }
        assertNull(client.liveToken())
        assertTrue(tokens.signedIn.value, "without a connection the person stays signed in")
        online = true
        assertNull(client.liveToken())
        assertFalse(tokens.signedIn.value)
    }

    private fun me(role: String, vararg permissions: String, scopeId: String? = null): Me = json.decodeFromString(
        """{"user":{"id":"u1","displayName":"طارق"},"tenant":{"tenantCode":"demo","name":{"ar":"م"},"institutionType":"SCHOOL"},
        "activeContext":{"assignmentId":"a1","roleKey":"$role","roleName":{"ar":"$role"},"scopeType":"SELF"${scopeId?.let { ",\"scopeId\":\"$it\"" } ?: ""}},
        "permissions":[${permissions.joinToString { "\"$it\"" }}],"features":{"transport":true}}""",
    )

    @Test
    fun theHomePageShowsWhatTheRoleMayOpen() {
        val parent = homeTiles(me("parent", "homework:item:view", "scheduling:timetable:view", "grading:result:view", "attendance:record:view", "addons:transport:view")).map { it.screen }
        assertEquals(listOf(Screen.WEEK, Screen.HOMEWORK, Screen.EXAM_PLAN, Screen.RESULTS, Screen.PRESENCE, Screen.NOTIFICATIONS, Screen.BUS), parent)
        val student = homeTiles(me("student", "homework:item:view", "exams:attempt:take", "addons:canteen:view")).map { it.screen }
        assertEquals(listOf(Screen.HOMEWORK, Screen.EXAMS, Screen.NOTIFICATIONS), student)
    }

    @Test
    fun aParentMovesBetweenChildrenAndEachDayIsTheirOwn() = runTest {
        val tokens = TokenStore().apply { save("demo", TokenResponse("a1", "r1", 600)) }
        val client = api(tokens) { path ->
            when (path) {
                "GET /api/v1/students" -> 200 to """{"items":[{"id":"c1","fullName":{"ar":"ليلى"}},{"id":"c2","fullName":{"ar":"عمر"}}]}"""
                "GET /api/v1/homework" -> if ("c1" in requests.last().second)
                    200 to """{"items":[{"id":"h1","title":{"ar":"و"},"dueAt":"2026-12-01T10:00:00Z","maxMarks":10,"status":"OVERDUE","mySubmissionStatus":"NOT_SUBMITTED"},
                        {"id":"h2","title":{"ar":"و"},"dueAt":"2026-12-20T10:00:00Z","maxMarks":10,"status":"OPEN","mySubmissionStatus":"GRADED"}]}"""
                else 200 to """{"items":[]}"""
                // One part failing leaves the others on the page.
                else -> 500 to """{"status":500,"code":"unexpected"}"""
            }
        }
        val who = me("parent", "homework:item:view", "attendance:record:view")
        val store = FamilyStore(client, who, { permits(who.permissions, it) }, this)
        store.dispatch(FamilyIntent.Load)
        val first = store.state.first { it.homeworkDue != null }
        assertEquals(listOf("c1", "c2"), first.children.map { it.id })
        assertEquals(1 to 1, first.homeworkDue to first.homeworkLate)
        assertNull(first.attendance)
        store.dispatch(FamilyIntent.SelectChild("c2"))
        assertEquals(0, store.state.first { it.studentId == "c2" && it.homeworkDue != null }.homeworkDue)
    }

    @Test
    fun theWeekStartsOnSaturdayAndLongEventsFillTheirDays() {
        assertEquals(LocalDate(2026, 12, 5), WeekStore.saturdayOf(LocalDate(2026, 12, 10)))
        assertEquals(LocalDate(2026, 12, 12), WeekStore.saturdayOf(LocalDate(2026, 12, 12)))
        val zone = TimeZone.of("Africa/Cairo")
        val items = listOf(
            Occurrence("LESSON", LocalizedText("رياضيات"), "2026-12-06T06:00:00Z", "2026-12-06T06:45:00Z"),
            Occurrence("EXAM", LocalizedText("امتحانات"), "2026-12-05T22:00:00Z", "2026-12-07T22:00:00Z", allDay = true),
        )
        val days = WeekStore.byDay(items, LocalDate(2026, 12, 5), LocalDate(2026, 12, 11), zone)
        assertEquals(listOf(LocalDate(2026, 12, 6), LocalDate(2026, 12, 7)), days.map { it.first })
        assertEquals(listOf("EXAM", "LESSON"), days.first().second.map { it.kind })
    }
}
