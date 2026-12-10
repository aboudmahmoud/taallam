package app.taallam.mobile

import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.home.HomeIntent
import app.taallam.mobile.feature.home.HomeStore
import app.taallam.mobile.feature.login.LoginIntent
import app.taallam.mobile.feature.login.LoginStep
import app.taallam.mobile.feature.login.LoginStore
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.MockRequestHandleScope
import io.ktor.client.engine.mock.respond
import io.ktor.client.request.HttpRequestData
import io.ktor.client.request.HttpResponseData
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.OutgoingContent
import io.ktor.http.headersOf
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.TestScope
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertFalse
import kotlin.test.assertTrue

/** Waits until the in-flight intent has finished (the HTTP mock answers on its own dispatcher). */
private suspend fun LoginStore.settle() = state.first { !it.busy }

class LoginStoreTest {
    private val branding = """{"tenantCode":"demo","name":{"ar":"مدرسة النور","en":"Al Nour School"}}"""
    private val tokens = """{"accessToken":"at1","refreshToken":"rt1","expiresIn":600,"tokenType":"Bearer"}"""
    private val me = """{"user":{"id":"u1","displayName":"سارة"},"tenant":{"tenantCode":"demo","name":{"ar":"مدرسة النور"},"institutionType":"SCHOOL"},
        "activeContext":{"assignmentId":"a1","roleKey":"owner","roleName":{"ar":"المالك"},"scopeType":"TENANT"},"contexts":[],"permissions":["*"]}"""

    private class Recorder {
        val requests = mutableListOf<Pair<HttpRequestData, String>>()
    }

    private fun json(scope: MockRequestHandleScope, body: String, status: HttpStatusCode = HttpStatusCode.OK): HttpResponseData =
        scope.respond(body, status, headersOf(HttpHeaders.ContentType, "application/json"))

    private fun TestScope.setup(route: MockRequestHandleScope.(String, String) -> HttpResponseData): Triple<LoginStore, TokenStore, Recorder> {
        val recorder = Recorder()
        val engine = MockEngine { request ->
            val body = (request.body as? OutgoingContent.ByteArrayContent)?.bytes()?.decodeToString() ?: ""
            recorder.requests += request to body
            route("${request.method.value} ${request.url.encodedPath}", body)
        }
        val tokenStore = TokenStore()
        val api = TaallamApi("http://api.test/", tokenStore, { "ar" }, HttpClient(engine))
        return Triple(LoginStore(api, tokenStore, this, { "ar" }, "test-device"), tokenStore, recorder)
    }

    @Test
    fun otpLoginSignsIn() = runTest(StandardTestDispatcher()) {
        val (store, tokenStore, recorder) = setup { route, _ ->
            when (route) {
                "GET /api/v1/public/tenants/demo/branding" -> json(this, branding)
                "POST /api/v1/auth/otp/request" -> json(this, """{"challengeId":"c1","resendAfterSeconds":60}""", HttpStatusCode.Accepted)
                "POST /api/v1/auth/token" -> json(this, tokens)
                else -> json(this, """{"status":404}""", HttpStatusCode.NotFound)
            }
        }
        store.dispatch(LoginIntent.TenantChanged(" DEMO "))
        store.dispatch(LoginIntent.Continue)
        store.settle()
        assertEquals(LoginStep.PHONE, store.state.value.step)
        assertEquals("مدرسة النور", store.state.value.institutionName)

        store.dispatch(LoginIntent.PhoneChanged("٠١٠١٢٣٤٥٦٧٨"))
        store.dispatch(LoginIntent.SendCode)
        store.settle()
        assertEquals(LoginStep.CODE, store.state.value.step)
        assertTrue(recorder.requests.last().second.contains("+201012345678"))

        store.dispatch(LoginIntent.CodeChanged("١٢٣٤٥٦"))
        assertEquals("123456", store.state.value.code)
        store.dispatch(LoginIntent.Verify)
        store.settle()
        assertTrue(tokenStore.signedIn.value)
        assertTrue(recorder.requests.last().second.contains("\"grantType\":\"otp\""))
    }

    @Test
    fun invalidPhoneNeverCallsTheServer() = runTest(StandardTestDispatcher()) {
        val (store, _, recorder) = setup { _, _ -> json(this, branding) }
        store.dispatch(LoginIntent.TenantChanged("demo"))
        store.dispatch(LoginIntent.Continue)
        store.settle()
        store.dispatch(LoginIntent.PhoneChanged("123"))
        store.dispatch(LoginIntent.SendCode)
        store.settle()
        assertEquals("invalid-phone", store.state.value.error)
        assertEquals(1, recorder.requests.size)
    }

    @Test
    fun problemCodesBecomeErrorsAndMfaRevealsTotp() = runTest(StandardTestDispatcher()) {
        val (store, tokenStore, _) = setup { route, _ ->
            when (route) {
                "POST /api/v1/auth/token" -> json(this, """{"status":401,"code":"mfa-required"}""", HttpStatusCode.Unauthorized)
                else -> json(this, """{"status":404}""", HttpStatusCode.NotFound)
            }
        }
        store.dispatch(LoginIntent.TenantChanged("nope"))
        store.dispatch(LoginIntent.Continue)
        store.settle()
        assertEquals("not-found", store.state.value.error)

        store.dispatch(LoginIntent.UsePassword)
        store.dispatch(LoginIntent.SignIn)
        store.settle()
        assertEquals("mfa-required", store.state.value.error)
        assertTrue(store.state.value.totpRequired)
        assertFalse(tokenStore.signedIn.value)
    }

    @Test
    fun homeLoadsProfileWithBearerToken() = runTest(StandardTestDispatcher()) {
        val recorder = Recorder()
        val engine = MockEngine { request ->
            recorder.requests += request to ""
            when (request.url.encodedPath) {
                "/api/v1/auth/me" -> respond(me, HttpStatusCode.OK, headersOf(HttpHeaders.ContentType, "application/json"))
                else -> respond("""[{"id":"s1","lastSeenAt":"2030-01-01T00:00:00Z","current":true}]""", HttpStatusCode.OK, headersOf(HttpHeaders.ContentType, "application/json"))
            }
        }
        val tokenStore = TokenStore().apply { save("demo", app.taallam.mobile.api.TokenResponse("at1", "rt1", 600)) }
        val home = HomeStore(TaallamApi("http://api.test/", tokenStore, { "ar" }, HttpClient(engine)), this)
        home.dispatch(HomeIntent.Load)
        home.state.first { !it.loading }
        assertEquals("سارة", home.state.value.me?.user?.displayName)
        assertEquals(1, home.state.value.sessions.size)
        assertEquals("Bearer at1", recorder.requests.first().first.headers[HttpHeaders.Authorization])
    }
}
