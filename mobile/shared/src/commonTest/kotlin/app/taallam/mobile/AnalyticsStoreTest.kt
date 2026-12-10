package app.taallam.mobile

import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import app.taallam.mobile.feature.analytics.AnalyticsIntent
import app.taallam.mobile.feature.analytics.AnalyticsStore
import app.taallam.mobile.feature.analytics.RangeChoice
import app.taallam.mobile.feature.analytics.WidgetView
import app.taallam.mobile.util.isoDate
import io.ktor.client.HttpClient
import io.ktor.client.engine.mock.MockEngine
import io.ktor.client.engine.mock.respond
import io.ktor.http.HttpHeaders
import io.ktor.http.HttpStatusCode
import io.ktor.http.headersOf
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.test.runTest
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertTrue
import kotlin.time.Clock
import kotlin.time.Instant

/** Step 9 on the phone: "my dashboard" for a parent with two children. */
class AnalyticsStoreTest {
    private val dashboard = """
        {"kind":"me","widgets":[
          {"key":"overall","type":"KPI","title":{"ar":"المستوى العام"},"data":{"value":82.5,"unit":"percent"}},
          {"key":"subjects","type":"BAR","title":{"ar":"المواد"},"data":{"unit":"percent","points":[{"label":{"ar":"الرياضيات"},"value":90,"compare":70},{"label":"Other","value":null}]}},
          {"key":"attendance-trend","type":"LINE","title":{"ar":"الحضور"},"data":{"points":[{"x":"2026-11-28","y":95.0},{"x":"2026-12-05","y":null}]}},
          {"key":"mystery","type":"HEATMAP","title":{"ar":"؟"},"data":{}}
        ]}
    """.trimIndent()

    @Test
    fun `civil dates`() {
        assertEquals("1970-01-01", isoDate(0))
        assertEquals("2000-02-29", isoDate(11016))
        assertEquals("2026-12-10", isoDate(20797))
        assertEquals("1969-12-31", isoDate(-1))
    }

    @Test
    fun `a parent picks a child and a range, and widgets are read from the dashboard`() = runTest {
        val calls = mutableListOf<String>()
        val engine = MockEngine { request ->
            val q = request.url.encodedQuery
            calls += "${request.url.encodedPath}?$q"
            val body = when {
                request.url.encodedPath.endsWith("/students") ->
                    """{"items":[{"id":"s1","fullName":{"ar":"سارة"}},{"id":"s2","fullName":{"ar":"علي"}}]}"""
                request.url.encodedPath.endsWith("/dashboards/me") -> dashboard
                else -> """{"code":"not-found","status":404}"""
            }
            respond(body, HttpStatusCode.OK, headersOf(HttpHeaders.ContentType, "application/json"))
        }
        val api = TaallamApi("http://api.test/", TokenStore().apply { save("demo", TokenResponse("at", "rt", 600)) }, { "ar" }, HttpClient(engine))
        val clock = object : Clock { override fun now() = Instant.fromEpochSeconds(20797L * 86_400 + 3600) }
        val store = AnalyticsStore(api, { "parent" }, this, clock)
        store.dispatch(AnalyticsIntent.Load)
        val loaded = store.state.first { it.widgets.isNotEmpty() && !it.loading }
        assertEquals("s1", loaded.selected)
        assertTrue(calls.any { it.startsWith("/api/v1/dashboards/me?") && "scopeId=s1" in it && "from=2026-09-12" in it && "to=2026-12-10" in it }, calls.toString())

        val views = loaded.widgets
        assertEquals(3, views.size) // the unknown widget type is skipped
        assertEquals(82.5, (views[0] as WidgetView.Kpi).value)
        val bars = views[1] as WidgetView.Bars
        assertEquals(listOf(90.0 to 70.0, null to null), bars.bars.map { it.value to it.compare })
        assertEquals("Other", bars.bars[1].label.ar)
        assertEquals(listOf(95.0, null), (views[2] as WidgetView.Line).points.map { it.second })

        store.dispatch(AnalyticsIntent.SelectChild("s2"))
        store.dispatch(AnalyticsIntent.SelectRange(RangeChoice.YEAR))
        store.state.first { it.range == RangeChoice.YEAR && !it.loading }
        kotlinx.coroutines.yield()
        store.state.first { calls.any { c -> "scopeId=s2" in c && "from=2025-12-11" in c } }
    }
}
