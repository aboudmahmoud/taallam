package app.taallam.mobile

import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.tutoring.TutoringIntent
import app.taallam.mobile.feature.tutoring.TutoringStore
import app.taallam.mobile.feature.tutoring.TutoringTab
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.client.request.HttpRequestData
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpMethod
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.TextContent
import io.ktor.http.headersOf
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.test.runTest
import kotlin.test.Test
import kotlin.test.assertContentEquals
import kotlin.test.assertEquals
import kotlin.test.assertNotNull
import kotlin.test.assertNull
import kotlin.test.assertTrue

class TutoringStoreTest {
    private val offerings = """[{"id":"o1","title":{"ar":"رياضيات"},"pricing":"PER_SESSION","price":{"amountMinor":15000,"currency":"EGP"},
        "upcomingSessions":[{"id":"s1","startsAt":"2027-01-01T15:00:00Z","endsAt":"2027-01-01T16:30:00Z","seatsLeft":2}]}]"""

    private fun booking(status: String, paid: Boolean = false, extra: String = "") =
        """{"id":"b1","sessionId":"s1","status":"$status","paid":$paid,"invoiceId":"i1","price":{"amountMinor":15000,"currency":"EGP"},
        "offeringTitle":{"ar":"رياضيات"},"sessionStartsAt":"2027-01-01T15:00:00Z"$extra}"""

    private fun profile(consent: String) = """{"id":"p1","fullName":"يوسف","minor":true,"guardianConsent":"$consent","guardianPhone":"+2011*****78"}"""

    private fun api(requests: MutableList<HttpRequestData>, route: (String) -> Pair<HttpStatusCode, String>?): TaallamApi {
        val engine = MockEngine { request ->
            requests += request
            val (status, body) = route("${request.method.value} ${request.url.encodedPath}") ?: when ("${request.method.value} ${request.url.encodedPath}") {
                "GET /api/v1/payment-gateways" -> HttpStatusCode.OK to """[{"key":"fawry","methods":["KIOSK"]},{"key":"paymob","methods":["WALLET","CARD"]}]"""
                "GET /api/v1/tutoring/offerings" -> HttpStatusCode.OK to offerings
                "GET /api/v1/tutoring/bookings" -> HttpStatusCode.OK to "[]"
                else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
            }
            respond(body, status, headersOf(HttpHeaders.ContentType, "application/json"))
        }
        val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
        return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
    }

    private fun MutableList<HttpRequestData>.posts(path: String) = filter { it.method == HttpMethod.Post && it.url.encodedPath == path }
    private fun HttpRequestData.text() = (body as TextContent).text

    @Test
    fun aMinorNeedsConsentThenBooksAndGoesStraightToPayment() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        var booked = false
        val store = TutoringStore(api(requests) { r ->
            when (r) {
                "GET /api/v1/tutoring/learners/me" -> HttpStatusCode.OK to profile("PENDING")
                "POST /api/v1/tutoring/learners/me/guardian-consent" -> HttpStatusCode.OK to profile("GIVEN")
                "POST /api/v1/tutoring/bookings" -> { booked = true; HttpStatusCode.Created to booking("HELD") }
                "GET /api/v1/tutoring/bookings" -> HttpStatusCode.OK to if (booked) "[${booking("HELD")}]" else "[]"
                "POST /api/v1/payments/online" -> HttpStatusCode.Created to """{"paymentId":"p1","redirectUrl":"https://pay.test/x"}"""
                else -> null
            }
        }, { "external-learner" }, this, newKey = { "key" })
        store.dispatch(TutoringIntent.Load)
        assertTrue(store.state.first { it.profile != null && !it.loading }.consentPending)

        store.dispatch(TutoringIntent.Book("s1"))
        assertEquals("guardian-consent-required", store.state.value.error)
        assertTrue(requests.posts("/api/v1/tutoring/bookings").isEmpty())

        store.dispatch(TutoringIntent.ConsentChanged("12 34-567"))
        assertEquals("123456", store.state.value.consentCode)
        store.dispatch(TutoringIntent.ConfirmConsent)
        store.state.first { !it.consentPending && !it.busy }

        store.dispatch(TutoringIntent.Book("s1"))
        store.dispatch(TutoringIntent.Book("s1")) // a double tap starts nothing
        val state = store.state.first { it.checkout != null && !it.busy }
        assertEquals(TutoringTab.MINE, state.tab)
        val sent = requests.posts("/api/v1/tutoring/bookings").single()
        assertEquals("key", sent.headers["Idempotency-Key"])
        assertTrue(sent.text().contains(""""payAt":"ONLINE"""") && !sent.text().contains("learnerId"), sent.text())
        val pay = requests.posts("/api/v1/payments/online").single().text()
        assertTrue(pay.contains(""""invoiceIds":["i1"]""") && pay.contains(""""gateway":"paymob"""") && pay.contains(""""method":"CARD""""), pay)
    }

    @Test
    fun aRetriedBookingKeepsItsKeyAndNamesTheChild() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        var status = HttpStatusCode.ServiceUnavailable
        var n = 0
        val store = TutoringStore(api(requests) { r ->
            when (r) {
                "GET /api/v1/students" -> HttpStatusCode.OK to """{"items":[{"id":"c1","fullName":{"ar":"يوسف"}},{"id":"c2","fullName":{"ar":"مريم"}}]}"""
                "POST /api/v1/tutoring/bookings" -> status to if (status.value == 201) booking("CONFIRMED") else """{"code":"unavailable"}"""
                else -> null
            }
        }, { "parent" }, this, newKey = { "key-${++n}" })
        store.dispatch(TutoringIntent.Load)
        store.state.first { it.children.size == 2 && !it.loading }
        store.dispatch(TutoringIntent.SelectChild("c2"))
        store.dispatch(TutoringIntent.PayOnline(false))
        store.dispatch(TutoringIntent.Book("s1"))
        store.state.first { it.error != null }
        status = HttpStatusCode.Created
        store.dispatch(TutoringIntent.Book("s1"))
        store.state.first { it.tab == TutoringTab.MINE && !it.busy }

        val posts = requests.posts("/api/v1/tutoring/bookings")
        assertEquals(listOf("key-1", "key-1"), posts.map { it.headers["Idempotency-Key"] })
        assertTrue(posts.last().text().contains(""""learnerId":"c2"""") && posts.last().text().contains(""""payAt":"CENTER""""), posts.last().text())
        assertNull(store.state.value.checkout, "nothing is paid online for a seat paid at the centre")
    }

    @Test
    fun showsTheCheckInCodeAndCancelsOnlyAfterConfirmation() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        var cancelled = false
        val store = TutoringStore(api(requests) { r ->
            when (r) {
                "GET /api/v1/payment-gateways" -> HttpStatusCode.Forbidden to """{"code":"forbidden"}"""
                "GET /api/v1/tutoring/bookings/b1/qr" -> HttpStatusCode.OK to "PNG"
                "POST /api/v1/tutoring/bookings/b1/cancel" -> { cancelled = true; HttpStatusCode.OK to booking("CANCELLED") }
                "GET /api/v1/tutoring/bookings" -> HttpStatusCode.OK to
                    if (cancelled) "[${booking("CANCELLED", extra = ""","refund":{"amountMinor":7500,"currency":"EGP"}""")}]" else "[${booking("CONFIRMED", paid = true, extra = ""","checkInQr":"TQ1.a.b"""")}]"
                else -> null
            }
        }, { "student" }, this)
        store.dispatch(TutoringIntent.Load)
        val loaded = store.state.first { it.bookings.isNotEmpty() && !it.loading }
        assertNull(loaded.option)
        assertEquals(false, loaded.payOnline)

        store.dispatch(TutoringIntent.ShowCode("b1"))
        store.state.first { "b1" in it.codes && !it.busy }
        assertContentEquals("PNG".encodeToByteArray(), assertNotNull(store.state.value.codes["b1"]))

        store.dispatch(TutoringIntent.ConfirmCancel)
        assertTrue(requests.posts("/api/v1/tutoring/bookings/b1/cancel").isEmpty(), "nothing was chosen to cancel")
        store.dispatch(TutoringIntent.AskCancel("b1"))
        store.dispatch(TutoringIntent.ConfirmCancel)
        val after = store.state.first { it.bookings.single().status == "CANCELLED" && !it.busy }
        assertEquals(7500, after.bookings.single().refund?.amountMinor)
        assertNull(after.cancelling)
    }
}
