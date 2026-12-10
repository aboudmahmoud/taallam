package app.taallam.mobile

import app.taallam.mobile.api.Money
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.fees.FeesIntent
import app.taallam.mobile.feature.fees.FeesStore
import app.taallam.mobile.feature.fees.PayOption
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.client.request.HttpRequestData
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpMethod
import io.ktor.http.HttpStatusCode
import io.ktor.http.content.TextContent
import io.ktor.http.headersOf
import kotlinx.coroutines.test.StandardTestDispatcher
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertNull
import kotlin.test.assertTrue

class FeesStoreTest {
    private val children = """{"items":[{"id":"s1","fullName":{"ar":"يوسف"}},{"id":"s2","fullName":{"ar":"مريم"}}]}"""
    private val invoices = """{"items":[
        {"id":"i3","number":"INV-2026-000003","studentId":"s1","dueOn":"2027-02-01","total":{"amountMinor":90000,"currency":"EGP"},"paid":{"amountMinor":0,"currency":"EGP"},"balance":{"amountMinor":90000,"currency":"EGP"},"status":"OPEN"},
        {"id":"i1","number":"INV-2026-000001","studentId":"s1","dueOn":"2026-11-01","total":{"amountMinor":120050,"currency":"EGP"},"paid":{"amountMinor":20000,"currency":"EGP"},"balance":{"amountMinor":100050,"currency":"EGP"},"status":"OVERDUE"},
        {"id":"i0","number":"INV-2026-000000","studentId":"s1","dueOn":"2026-10-01","total":{"amountMinor":5000,"currency":"EGP"},"paid":{"amountMinor":5000,"currency":"EGP"},"balance":{"amountMinor":0,"currency":"EGP"},"status":"PAID"}]}"""
    private val ledger = """{"studentId":"s1","balance":{"amountMinor":190050,"currency":"EGP"},"overdue":{"amountMinor":100050,"currency":"EGP"},"nextDue":{"dueOn":"2027-02-01","amount":{"amountMinor":90000,"currency":"EGP"}}}"""

    private fun api(requests: MutableList<HttpRequestData>, route: (String) -> Pair<HttpStatusCode, String>): TaallamApi {
        val engine = MockEngine { request ->
            requests += request
            val (status, body) = route("${request.method.value} ${request.url.encodedPath}")
            respond(body, status, headersOf(HttpHeaders.ContentType, "application/json"))
        }
        val tokens = TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }
        return TaallamApi("http://api.test/", tokens, { "ar" }, HttpClient(engine))
    }

    private fun parentServer(checkoutStatus: HttpStatusCode = HttpStatusCode.Created): (String) -> Pair<HttpStatusCode, String> = { route ->
        when (route) {
            "GET /api/v1/students" -> HttpStatusCode.OK to children
            "GET /api/v1/payment-gateways" -> HttpStatusCode.OK to """[{"key":"fawry","methods":["CARD","KIOSK"]},{"key":"paymob","methods":["CARD","WALLET"]}]"""
            "GET /api/v1/students/s1/ledger" -> HttpStatusCode.OK to ledger
            "GET /api/v1/invoices" -> HttpStatusCode.OK to invoices
            "POST /api/v1/payments/online" -> checkoutStatus to
                if (checkoutStatus.value == 201) """{"paymentId":"p1","redirectUrl":"https://accept.paymob.com/unifiedcheckout/?publicKey=x&clientSecret=y"}"""
                else """{"code":"gateway-error"}"""
            else -> HttpStatusCode.NotFound to """{"code":"not-found"}"""
        }
    }

    @Test
    fun parentSeesWhatIsDueOldestFirstAndStartsOneCheckout() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        val store = FeesStore(api(requests, parentServer()), this, newKey = { "key-1" })
        store.dispatch(FeesIntent.Load)
        val loaded = store.state.first { it.ledger != null && !it.loading }
        assertEquals("s1", loaded.childId)
        assertEquals(listOf("i1", "i3"), loaded.invoices.map { it.id }, "paid invoices are hidden; oldest due first")
        assertEquals(listOf(PayOption("fawry", "CARD"), PayOption("fawry", "KIOSK"), PayOption("paymob", "CARD"), PayOption("paymob", "WALLET")), loaded.options)
        assertEquals(Money(100050).plain(), "1,000.50")

        store.dispatch(FeesIntent.Choose(PayOption("paymob", "CARD")))
        store.dispatch(FeesIntent.Toggle("i3"))
        store.dispatch(FeesIntent.Toggle("i1"))
        assertEquals(190050, store.state.value.selectedTotal.amountMinor)
        store.dispatch(FeesIntent.Pay)
        store.dispatch(FeesIntent.Pay) // a double tap while the first is in flight starts nothing
        store.state.first { it.checkout != null }

        val posts = requests.filter { it.method == HttpMethod.Post }
        assertEquals(1, posts.size)
        assertEquals("key-1", posts.single().headers["Idempotency-Key"])
        val body = (posts.single().body as TextContent).text
        assertTrue(body.contains(""""invoiceIds":["i1","i3"]"""), body)
        assertTrue(body.contains(""""gateway":"paymob"""") && body.contains(""""method":"CARD""""), body)
        assertTrue(body.contains(FeesStore.RETURN_URL.replace("/", "\\/")) || body.contains(FeesStore.RETURN_URL), body)
        assertEquals("p1", store.state.value.checkout?.paymentId)

        store.dispatch(FeesIntent.Returned)
        store.state.first { it.ledger != null && !it.loading }
        assertNull(store.state.value.checkout)
        assertTrue(store.state.value.selected.isEmpty())
    }

    @Test
    fun retryAfterAGatewayErrorReusesTheSameKey() = runTest(StandardTestDispatcher()) {
        val requests = mutableListOf<HttpRequestData>()
        var keys = 0
        var status = HttpStatusCode.BadGateway
        val server = parentServer()
        val store = FeesStore(api(requests) { r -> if (r.startsWith("POST")) parentServer(status)(r) else server(r) }, this, newKey = { "key-${++keys}" })
        store.dispatch(FeesIntent.Load)
        store.state.first { it.ledger != null && !it.loading }
        store.dispatch(FeesIntent.Toggle("i1"))
        store.dispatch(FeesIntent.Pay)
        store.state.first { it.error != null }
        assertEquals("gateway-error", store.state.value.error)

        status = HttpStatusCode.Created
        store.dispatch(FeesIntent.Pay)
        store.state.first { it.checkout != null }
        assertEquals(listOf("key-1", "key-1"), requests.filter { it.method == HttpMethod.Post }.map { it.headers["Idempotency-Key"] })
        assertEquals("p1", store.state.value.checkout?.paymentId)
    }

    @Test
    fun staffWithoutOnlinePaymentStillSeeTheBalance() = runTest(StandardTestDispatcher()) {
        val server = parentServer()
        val store = FeesStore(api(mutableListOf()) { r -> if (r == "GET /api/v1/payment-gateways") HttpStatusCode.Forbidden to """{"code":"forbidden"}""" else server(r) }, this)
        store.dispatch(FeesIntent.Load)
        store.state.first { it.ledger != null && !it.loading }
        assertTrue(store.state.value.options.isEmpty())
        assertEquals(190050, store.state.value.ledger?.balance?.amountMinor)
        assertNull(store.state.value.error)
    }
}
