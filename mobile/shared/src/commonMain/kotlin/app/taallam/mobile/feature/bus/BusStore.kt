package app.taallam.mobile.feature.bus

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.BusPosition
import app.taallam.mobile.api.BusRoute
import app.taallam.mobile.api.LiveBus
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

data class BusState(
    val loading: Boolean = false,
    val routes: List<BusRoute> = emptyList(),
    /** Where each bus on a trip is, by trip id. */
    val live: Map<String, LiveBus> = emptyMap(),
    /** The trip this phone reports positions for. */
    val reportingTripId: String? = null,
    /** Positions not yet accepted by the server (no connection): sent with the next ones. */
    val waiting: List<BusPosition> = emptyList(),
    val busy: Boolean = false,
    val error: String? = null,
)

sealed interface BusIntent {
    data object Load : BusIntent
    /** Every [BusStore.REFRESH_MS] while the screen is open. */
    data object Tick : BusIntent
    data class Start(val routeId: String, val toSchool: Boolean) : BusIntent
    /** This phone reports a trip already under way (the app was restarted, or the other phone stopped). */
    data class Report(val tripId: String) : BusIntent
    data class End(val tripId: String) : BusIntent
    data class Located(val position: BusPosition) : BusIntent
}

/**
 * The school bus (M34). A family sees its own stop and when the bus should get there. Whoever runs the route starts the trip
 * and that phone then reports where the bus is; positions taken without a connection are sent later, in order. Opening the
 * screen never starts reporting by itself: the route's supervisor may be looking from elsewhere.
 */
class BusStore(private val api: TaallamApi, private val scope: CoroutineScope) {
    private val _state = MutableStateFlow(BusState())
    val state: StateFlow<BusState> = _state
    private var sending = false

    fun dispatch(intent: BusIntent) {
        when (intent) {
            BusIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                refresh()
            }
            BusIntent.Tick -> {
                flush()
                refresh()
            }
            is BusIntent.Start -> act {
                val trip = api.startTrip(intent.routeId, if (intent.toSchool) "TO_SCHOOL" else "FROM_SCHOOL")
                _state.update { it.copy(reportingTripId = trip.id, waiting = emptyList()) }
                load()
            }
            is BusIntent.Report -> _state.update { it.copy(reportingTripId = intent.tripId, waiting = emptyList()) }
            is BusIntent.End -> act {
                val s = _state.value
                if (s.reportingTripId == intent.tripId) s.waiting.chunked(BATCH).forEach { api.postPositions(intent.tripId, it) }
                api.endTrip(intent.tripId)
                _state.update { if (it.reportingTripId == intent.tripId) it.copy(reportingTripId = null, waiting = emptyList()) else it }
                load()
            }
            is BusIntent.Located -> {
                if (_state.value.reportingTripId == null) return
                _state.update { it.copy(waiting = (it.waiting + intent.position).takeLast(MAX_WAITING)) }
                flush()
            }
        }
    }

    private suspend fun load() {
        val reporting = _state.value.reportingTripId
        val routes = api.busRoutes()
        val trips = routes.mapNotNull { it.activeTripId }
        val live = trips.associateWith { api.liveBus(it) }
        _state.update {
            // Ended on another phone. A trip started while this answer was on its way is not in it and must stay.
            val over = reporting != null && reporting !in trips && it.reportingTripId == reporting
            it.copy(routes = routes, live = live, loading = false, reportingTripId = if (over) null else it.reportingTripId, waiting = if (over) emptyList() else it.waiting)
        }
    }

    private fun flush() {
        val trip = _state.value.reportingTripId ?: return
        val batch = _state.value.waiting.take(BATCH)
        if (sending || batch.isEmpty()) return
        sending = true
        scope.launch {
            try {
                api.postPositions(trip, batch)
                _state.update { it.copy(waiting = it.waiting - batch.toSet(), error = null) }
            } catch (e: ApiException) {
                // Refused for good: keeping these would block every later position. A server error (5xx) is worth another try.
                _state.update {
                    if (e.status >= 500) it.copy(error = e.code)
                    else it.copy(waiting = it.waiting - batch.toSet(), reportingTripId = if (e.code == "trip-ended") null else it.reportingTripId, error = e.code)
                }
            } catch (e: IOException) {
                _state.update { it.copy(error = "network") }
            } finally {
                sending = false
            }
        }
    }

    private fun refresh() {
        scope.launch {
            val error = attempt(::load) ?: return@launch
            _state.update { it.copy(loading = false, error = error) }
        }
    }

    private fun act(block: suspend () -> Unit) {
        if (_state.value.busy) return
        _state.update { it.copy(busy = true, error = null) }
        scope.launch {
            val error = attempt(block)
            _state.update { it.copy(busy = false, error = error) }
        }
    }

    private suspend fun attempt(block: suspend () -> Unit): String? = try {
        block()
        null
    } catch (e: ApiException) {
        e.code
    } catch (e: IOException) {
        "network"
    }

    companion object {
        const val REFRESH_MS = 15_000L
        private const val BATCH = 100
        private const val MAX_WAITING = 1_000
    }
}
