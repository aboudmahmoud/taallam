package app.taallam.mobile.feature.analytics

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.Dashboard
import app.taallam.mobile.api.DashboardWidget
import app.taallam.mobile.api.LocalizedText
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.util.isoDate
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull
import kotlin.time.Clock

/** What a dashboard widget shows, read from its free-form data. */
sealed interface WidgetView {
    val key: String
    val title: LocalizedText

    data class Kpi(override val key: String, override val title: LocalizedText, val value: Double?, val unit: String?) : WidgetView
    data class Bars(override val key: String, override val title: LocalizedText, val unit: String?, val bars: List<BarItem>) : WidgetView
    data class Line(override val key: String, override val title: LocalizedText, val unit: String?, val points: List<Pair<String, Double?>>) : WidgetView
    data class Items(override val key: String, override val title: LocalizedText, val items: List<ListItem>) : WidgetView
}

data class BarItem(val label: LocalizedText, val value: Double?, val compare: Double?)

data class ListItem(val title: LocalizedText, val detail: LocalizedText, val severity: String?)

/** The range a dashboard covers: the last [days] days up to today. */
enum class RangeChoice(val days: Int) { QUARTER(90), YEAR(365) }

data class AnalyticsState(
    val loading: Boolean = false,
    val children: List<StudentSummary> = emptyList(),
    val selected: String? = null,
    val range: RangeChoice = RangeChoice.QUARTER,
    val widgets: List<WidgetView> = emptyList(),
    val error: String? = null,
)

sealed interface AnalyticsIntent {
    data object Load : AnalyticsIntent
    data class SelectChild(val id: String) : AnalyticsIntent
    data class SelectRange(val range: RangeChoice) : AnalyticsIntent
}

/**
 * "My dashboard" on the phone (R30): a student or parent sees levels by subject against the class average and
 * attendance; a teacher sees their classes. A parent with several children picks one.
 */
class AnalyticsStore(
    private val api: TaallamApi,
    private val role: () -> String?,
    private val scope: CoroutineScope,
    private val clock: Clock = Clock.System,
    /** The student the app is about: themself, or the child a parent has chosen. */
    private val subject: () -> String? = { null },
) {
    private val _state = MutableStateFlow(AnalyticsState())
    val state: StateFlow<AnalyticsState> = _state

    fun dispatch(intent: AnalyticsIntent) {
        when (intent) {
            AnalyticsIntent.Load -> guard {
                _state.update { it.copy(loading = true, error = null) }
                // A student may not list students, not even themself.
                val children = if (role() == "parent") api.students(limit = 50).items else emptyList()
                _state.update { it.copy(children = children, selected = it.selected ?: subject() ?: children.firstOrNull()?.id) }
                refresh()
            }
            is AnalyticsIntent.SelectChild -> {
                _state.update { it.copy(selected = intent.id) }
                guard { refresh() }
            }
            is AnalyticsIntent.SelectRange -> {
                _state.update { it.copy(range = intent.range) }
                guard { refresh() }
            }
        }
    }

    private suspend fun refresh() {
        val s = _state.value
        if (role() in setOf("parent", "student") && s.selected == null) {
            _state.update { it.copy(loading = false, widgets = emptyList()) }
            return
        }
        _state.update { it.copy(loading = true, error = null) }
        val today = clock.now().epochSeconds.floorDiv(86_400L)
        val dashboard = api.dashboard("me", s.selected, isoDate(today - s.range.days + 1), isoDate(today))
        _state.update { it.copy(loading = false, widgets = views(dashboard)) }
    }

    private fun guard(block: suspend () -> Unit) {
        scope.launch {
            try {
                block()
            } catch (e: ApiException) {
                _state.update { it.copy(loading = false, error = e.code) }
            } catch (_: IOException) {
                _state.update { it.copy(loading = false, error = "network") }
            }
        }
    }

    companion object {
        /** Reads the widgets the phone can draw; unknown types are skipped. */
        fun views(d: Dashboard): List<WidgetView> = d.widgets.mapNotNull(::view)

        private fun view(w: DashboardWidget): WidgetView? {
            val unit = w.data["unit"].text()
            return when (w.type) {
                "KPI" -> WidgetView.Kpi(w.key, w.title, w.data["value"].number(), unit)
                "BAR", "PIE" -> WidgetView.Bars(w.key, w.title, unit, w.data["points"].objects().map {
                    BarItem(it["label"].localized(), it["value"].number(), it["compare"].number())
                })
                "LINE" -> WidgetView.Line(w.key, w.title, unit, w.data["points"].objects().map { (it["x"].text() ?: "") to it["y"].number() })
                "LIST" -> WidgetView.Items(w.key, w.title, w.data["items"].objects().map {
                    ListItem(it["studentName"].localized(), it["message"].localized(), it["severity"].text())
                })
                else -> null
            }
        }

        private fun JsonElement?.text(): String? = (this as? JsonPrimitive)?.contentOrNull

        private fun JsonElement?.number(): Double? = (this as? JsonPrimitive)?.doubleOrNull

        private fun JsonElement?.objects(): List<JsonObject> = (this as? JsonArray)?.mapNotNull { it as? JsonObject }.orEmpty()

        private fun JsonElement?.localized(): LocalizedText = when (this) {
            is JsonObject -> LocalizedText(this["ar"].text() ?: "", this["en"].text())
            is JsonPrimitive -> LocalizedText(contentOrNull ?: "")
            else -> LocalizedText("")
        }
    }
}
