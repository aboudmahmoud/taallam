package app.taallam.mobile.feature.timetable

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.SyncLesson
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.offline.LocalStore
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json

@Serializable
private data class TimetableCopy(val cursor: String? = null, val lessons: List<SyncLesson> = emptyList(), val syncedAt: String? = null)

data class TimetableState(
    val loading: Boolean = false,
    /** Lessons grouped by ISO day, Sunday first, each day by period. */
    val days: List<Pair<Int, List<SyncLesson>>> = emptyList(),
    val syncedAt: String? = null,
    /** True when the last refresh could not reach the server: the copy shown is the saved one. */
    val offline: Boolean = false,
    val error: String? = null,
)

sealed interface TimetableIntent {
    /** Shows the saved copy at once, then pulls the changes since its cursor. */
    data object Load : TimetableIntent
    data object Refresh : TimetableIntent
}

/**
 * The caller's weekly timetable, kept on the device (R8.5): it opens without a connection, and a refresh pulls only what
 * changed (removed lessons arrive as tombstones). When the server says the cursor is no longer valid (the person's
 * classes changed), the copy is rebuilt from scratch.
 */
class TimetableStore(
    private val api: TaallamApi,
    private val local: LocalStore,
    private val scope: CoroutineScope,
    private val now: () -> String = { kotlin.time.Clock.System.now().toString() },
) {
    private val json = Json { ignoreUnknownKeys = true }
    private val key = "timetable"
    private val _state = MutableStateFlow(TimetableState())
    val state: StateFlow<TimetableState> = _state

    private fun copy(): TimetableCopy = local.read(key)?.let { runCatching { json.decodeFromString(TimetableCopy.serializer(), it) }.getOrNull() } ?: TimetableCopy()

    private fun show(c: TimetableCopy, offline: Boolean = false, error: String? = null) {
        val days = c.lessons.groupBy { it.dayOfWeek }.toList()
            .sortedBy { it.first % 7 }
            .map { (d, l) -> d to l.sortedBy { it.periodNo } }
        _state.value = TimetableState(loading = false, days = days, syncedAt = c.syncedAt, offline = offline, error = error)
    }

    fun dispatch(intent: TimetableIntent) {
        when (intent) {
            TimetableIntent.Load -> {
                show(copy())
                refresh()
            }
            TimetableIntent.Refresh -> refresh()
        }
    }

    private fun refresh() {
        _state.update { it.copy(loading = true, error = null) }
        scope.launch {
            var c = copy()
            try {
                c = pull(c)
            } catch (e: ApiException) {
                if (e.code == "invalid-cursor") {
                    c = runCatching { pull(TimetableCopy()) }.getOrElse { return@launch show(copy(), error = (it as? ApiException)?.code ?: "network") }
                } else {
                    return@launch show(c, error = e.code)
                }
            } catch (e: IOException) {
                return@launch show(c, offline = true)
            }
            local.write(key, json.encodeToString(TimetableCopy.serializer(), c))
            show(c)
        }
    }

    private suspend fun pull(start: TimetableCopy): TimetableCopy {
        var lessons = start.lessons.associateBy { it.id }
        var cursor = start.cursor
        do {
            val page = api.syncTimetable(cursor)
            lessons = lessons - page.tombstones.toSet() + page.items.associateBy { it.id }
            cursor = page.nextCursor
        } while (page.hasMore)
        return TimetableCopy(cursor, lessons.values.toList(), now())
    }
}
