package app.taallam.mobile

import app.taallam.mobile.api.BusPosition
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.bus.BusIntent
import app.taallam.mobile.feature.bus.BusStore
import app.taallam.mobile.feature.canteen.CanteenIntent
import app.taallam.mobile.feature.canteen.CanteenStore
import app.taallam.mobile.feature.fees.PayOption
import app.taallam.mobile.util.parseMinor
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
import kotlinx.io.IOException
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertNull
import kotlin.test.assertTrue

/** School bus and canteen wallet (Step 12). */
class AddonStoresTest {
    private fun api(answer: (String, HttpRequestData) -> Pair<HttpStatusCode, String>?): TaallamApi {
        val engine = MockEngine { request ->
            val (status, body) = answer("${request.method.value} ${request.url.encodedPath.removePrefix("/api/v1")}", request) ?: (HttpStatusCode.NotFound to """{"code":"not-found"}""")
            respond(body, status, headersOf(HttpHeaders.ContentType, "application/json"))
        }
        return TaallamApi("http://api.test/", TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }, { "ar" }, HttpClient(engine))
    }

    private fun HttpRequestData.text() = (body as TextContent).text
    private fun ok(body: String) = HttpStatusCode.OK to body

    @Test
    fun amountsAreReadWithoutFloatingPoint() {
        assertEquals(15_050L, parseMinor("١٥٠٫٥"))
        assertEquals(150_000L, parseMinor("1,500"))
        assertEquals(1_010L, parseMinor(" 10.10 "))
        listOf("", "-5", "1.234", "abc", "1.2.3").forEach { assertNull(parseMinor(it), it) }
    }

    @Test
    fun positionsWaitForTheConnectionAndAreSentInOrder() = runTest(StandardTestDispatcher()) {
        var trip = ""
        var connected = true
        val sent = mutableListOf<String>()
        val store = BusStore(api { r, q ->
            when (r) {
                "GET /addons/transport/routes" -> ok("""[{"id":"r1","name":{"ar":"خط"},"canDrive":true,$trip"stops":[{"id":"s1","name":"روكسي","lat":30.1,"lng":31.2}]}]""")
                "POST /addons/transport/routes/r1/trips" -> {
                    assertEquals("""{"direction":"TO_SCHOOL"}""", q.text())
                    trip = """"activeTripId":"t1","""
                    HttpStatusCode.Created to """{"id":"t1"}"""
                }
                "GET /addons/transport/trips/t1/positions" -> ok("""{"position":null,"etas":[]}""")
                "POST /addons/transport/trips/t1/positions" -> {
                    if (!connected) throw IOException("offline")
                    sent += q.text()
                    HttpStatusCode.NoContent to ""
                }
                "POST /addons/transport/trips/t1/end" -> { trip = ""; ok("""{"id":"t1"}""") }
                else -> null
            }
        }, this)
        fun at(second: Int) = BusIntent.Located(BusPosition(30.0, 31.0, at = "2026-12-10T05:00:0${second}Z"))

        store.dispatch(at(0)) // no trip: nothing is kept
        store.dispatch(BusIntent.Load)
        store.state.first { it.routes.isNotEmpty() }
        assertTrue(store.state.value.waiting.isEmpty())
        store.dispatch(BusIntent.Start("r1", toSchool = true))
        store.state.first { it.reportingTripId == "t1" && !it.busy }

        connected = false
        store.dispatch(at(1))
        store.state.first { it.error == "network" }
        store.dispatch(at(2))
        assertEquals(2, store.state.value.waiting.size)
        assertTrue(sent.isEmpty())

        connected = true
        // Ending the trip first sends what is still waiting.
        store.dispatch(BusIntent.End("t1"))
        val done = store.state.first { it.reportingTripId == null && !it.busy }
        assertNull(done.routes.single().activeTripId)
        // A batch may go twice (the server keeps one copy), but never out of order.
        assertTrue(sent.first().let { it.indexOf("05:00:01") in 0 until it.indexOf("05:00:02") })
    }

    @Test
    fun openingTheScreenDuringATripDoesNotReportUntilAsked() = runTest(StandardTestDispatcher()) {
        var active = true
        val store = BusStore(api { r, _ ->
            when (r) {
                "GET /addons/transport/routes" -> ok("""[{"id":"r1","name":{"ar":"خط"},"canDrive":true${if (active) ""","activeTripId":"t1"""" else ""}}]""")
                "GET /addons/transport/trips/t1/positions" -> ok("""{"position":{"lat":30.0,"lng":31.0,"at":"2026-12-10T05:00:00Z"},"etas":[{"stopId":"s1","eta":"2026-12-10T05:10:00Z"}]}""")
                else -> null
            }
        }, this)
        store.dispatch(BusIntent.Load)
        assertEquals("s1", store.state.first { it.live.isNotEmpty() }.live["t1"]?.etas?.single()?.stopId)
        assertNull(store.state.value.reportingTripId)
        store.dispatch(BusIntent.Report("t1"))
        assertEquals("t1", store.state.value.reportingTripId)
        active = false // ended on the other phone
        store.dispatch(BusIntent.Tick)
        store.state.first { it.reportingTripId == null }
    }

    @Test
    fun aGuardianTopsUpSetsTheLimitAndBlocksAProduct() = runTest(StandardTestDispatcher()) {
        var limit = """{"amountMinor":2500,"currency":"EGP"}"""
        var blocked = "[]"
        var pending = "null"
        val patches = mutableListOf<String>()
        val keys = mutableListOf<String?>()
        fun wallet() = ok("""{"studentId":"c1","balance":{"amountMinor":500,"currency":"EGP"},"dailyLimit":$limit,"blockedProductIds":$blocked,"pendingInvoiceId":$pending}""")
        var made = 0
        val store = CanteenStore(api { r, q ->
            when (r) {
                "GET /students" -> ok("""{"items":[{"id":"c1","fullName":{"ar":"ليلى"}}]}""")
                "GET /payment-gateways" -> ok("""[{"key":"paymob","methods":["CARD"]}]""")
                "GET /addons/canteen/products" -> ok("""[{"id":"p1","name":{"ar":"شيبسي"},"price":{"amountMinor":500,"currency":"EGP"}}]""")
                "GET /addons/canteen/wallets/c1" -> wallet()
                "PATCH /addons/canteen/wallets/c1" -> {
                    patches += q.text()
                    if ("dailyLimit" in q.text()) limit = "null" else blocked = """["p1"]"""
                    wallet()
                }
                "POST /addons/canteen/wallets/c1/top-ups" -> {
                    assertEquals("""{"amount":{"amountMinor":10000,"currency":"EGP"}}""", q.text())
                    pending = """"i1""""
                    HttpStatusCode.Created to """{"id":"t","invoiceId":"i1","status":"PENDING"}"""
                }
                "POST /payments/online" -> {
                    keys += q.headers["Idempotency-Key"]
                    assertTrue(""""i1"""" in q.text())
                    HttpStatusCode.Created to """{"paymentId":"pay","redirectUrl":"https://pay.test/x"}"""
                }
                else -> null
            }
        }, null, this, newKey = { "k${made++}" })
        store.dispatch(CanteenIntent.Load)
        assertEquals("25.00", store.state.first { it.wallet != null && !it.busy }.limit)

        store.dispatch(CanteenIntent.LimitChanged(""))
        store.dispatch(CanteenIntent.SaveLimit)
        store.state.first { it.wallet?.dailyLimit == null && !it.busy }
        store.dispatch(CanteenIntent.ToggleProduct("p1"))
        store.state.first { it.wallet?.blockedProductIds == listOf("p1") && !it.busy }
        assertEquals(listOf("""{"dailyLimit":null}""", """{"blockedProductIds":["p1"]}"""), patches)

        store.dispatch(CanteenIntent.AmountChanged("x"))
        store.dispatch(CanteenIntent.TopUp)
        assertEquals("invalid-amount", store.state.value.error)
        store.dispatch(CanteenIntent.AmountChanged("١٠٠"))
        store.dispatch(CanteenIntent.TopUp)
        store.state.first { it.wallet?.pendingInvoiceId == "i1" && !it.busy }
        repeat(2) { n ->
            store.dispatch(CanteenIntent.Pay(PayOption("paymob", "CARD")))
            assertEquals("https://pay.test/x", store.state.first { keys.size == n + 1 && !it.busy }.checkout?.redirectUrl)
        }
        assertEquals(listOf<String?>("k0", "k0"), keys)
    }

    @Test
    fun aStudentSeesTheirOwnWalletOnly() = runTest(StandardTestDispatcher()) {
        val asked = mutableListOf<String>()
        val store = CanteenStore(api { r, _ ->
            asked += r
            if (r == "GET /addons/canteen/wallets/me1") ok("""{"studentId":"me1","balance":{"amountMinor":500,"currency":"EGP"}}""") else null
        }, "me1", this)
        store.dispatch(CanteenIntent.Load)
        store.state.first { it.wallet != null && !it.busy }
        assertEquals(listOf("GET /addons/canteen/wallets/me1"), asked)
    }
}
