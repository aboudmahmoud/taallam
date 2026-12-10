package app.taallam.mobile.feature.attendance

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.AttendanceRecordInput
import app.taallam.mobile.api.AttendanceSessionInput
import app.taallam.mobile.api.AttendanceStatus
import app.taallam.mobile.api.Roster
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.offline.LocalStore
import app.taallam.mobile.offline.OpIssue
import app.taallam.mobile.offline.OpQueue
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import kotlin.time.Clock

@Serializable
private data class RosterCopy(val cursor: String? = null, val rosters: List<Roster> = emptyList())

enum class SubmitOutcome { SENT, QUEUED }

data class AttendanceState(
    val loading: Boolean = false,
    val rosters: List<Roster> = emptyList(),
    val open: Roster? = null,
    val marks: Map<String, AttendanceStatus> = emptyMap(),
    /** Saved attendance waiting for a connection. */
    val pending: Int = 0,
    /** Attendance the server kept its own value for (an office correction) or refused. */
    val issues: List<OpIssue> = emptyList(),
    val lastSubmit: SubmitOutcome? = null,
    val offline: Boolean = false,
    val error: String? = null,
) {
    fun statusOf(studentId: String): AttendanceStatus = marks[studentId] ?: AttendanceStatus.PRESENT
    val absentCount: Int get() = open?.students?.count { statusOf(it.id) == AttendanceStatus.ABSENT } ?: 0
}

sealed interface AttendanceIntent {
    data object Load : AttendanceIntent
    data class Open(val classSectionId: String) : AttendanceIntent
    data class Mark(val studentId: String, val status: AttendanceStatus) : AttendanceIntent
    data object AllPresent : AttendanceIntent
    data object Submit : AttendanceIntent
    /** Sends what is queued (on reconnect, or the user's "sync now"). */
    data object Sync : AttendanceIntent
    data object DismissIssues : AttendanceIntent
    data object Back : AttendanceIntent
}

/**
 * Taking attendance with or without a connection (R9.2, AT-3.3). Rosters are kept on the device; submitting saves the
 * session as an `attendance.submit` op first and then tries to send it, so nothing is lost in a dead zone. Each mark
 * carries the time it was taken: on the server the newest mark wins, and an office correction is never overwritten.
 */
class AttendanceStore(
    private val api: TaallamApi,
    private val local: LocalStore,
    private val queue: OpQueue,
    private val scope: CoroutineScope,
    private val clock: Clock = Clock.System,
) {
    private val json = Json { ignoreUnknownKeys = true; encodeDefaults = true }
    private val key = "rosters"
    private val _state = MutableStateFlow(AttendanceState())
    val state: StateFlow<AttendanceState> = _state

    private fun copy(): RosterCopy = local.read(key)?.let { runCatching { json.decodeFromString(RosterCopy.serializer(), it) }.getOrNull() } ?: RosterCopy()

    fun dispatch(intent: AttendanceIntent) {
        when (intent) {
            AttendanceIntent.Load -> {
                _state.update { it.copy(rosters = copy().rosters, pending = queue.pendingCount, issues = queue.issues, loading = true, error = null) }
                scope.launch {
                    refreshRosters()
                    send()
                }
            }
            is AttendanceIntent.Open -> _state.update { s ->
                s.copy(open = s.rosters.firstOrNull { it.classSectionId == intent.classSectionId }, marks = emptyMap(), lastSubmit = null)
            }
            is AttendanceIntent.Mark -> _state.update { it.copy(marks = it.marks + (intent.studentId to intent.status), lastSubmit = null) }
            AttendanceIntent.AllPresent -> _state.update { s -> s.copy(marks = s.open?.students?.associate { it.id to AttendanceStatus.PRESENT } ?: emptyMap()) }
            AttendanceIntent.Submit -> scope.launch { submit() }
            AttendanceIntent.Sync -> scope.launch { send() }
            AttendanceIntent.DismissIssues -> scope.launch {
                queue.dismissIssues()
                _state.update { it.copy(issues = emptyList()) }
            }
            AttendanceIntent.Back -> _state.update { it.copy(open = null, marks = emptyMap(), lastSubmit = null) }
        }
    }

    private suspend fun refreshRosters() {
        val saved = copy()
        try {
            val page = api.syncRosters(saved.cursor)
            // A snapshot: an empty page means nothing changed; otherwise it replaces the saved rosters.
            val next = if (page.items.isEmpty()) saved.copy(cursor = page.nextCursor) else RosterCopy(page.nextCursor, page.items)
            local.write(key, json.encodeToString(RosterCopy.serializer(), next))
            _state.update { s -> s.copy(loading = false, rosters = next.rosters, open = s.open?.let { o -> next.rosters.firstOrNull { it.classSectionId == o.classSectionId } ?: o }, offline = false) }
        } catch (e: IOException) {
            _state.update { it.copy(loading = false, offline = true) }
        } catch (e: ApiException) {
            _state.update { it.copy(loading = false, error = e.code) }
        }
    }

    private suspend fun submit() {
        val s = _state.value
        val roster = s.open ?: return
        val takenAt = clock.now().toString()
        val session = AttendanceSessionInput(
            roster.classSectionId, roster.onDate,
            records = roster.students.map { AttendanceRecordInput(it.id, s.statusOf(it.id), takenAt) },
        )
        queue.enqueue("attendance.submit", json.encodeToJsonElement(AttendanceSessionInput.serializer(), session))
        _state.update { it.copy(pending = queue.pendingCount) }
        val result = send()
        _state.update { it.copy(lastSubmit = if (result) SubmitOutcome.SENT else SubmitOutcome.QUEUED) }
    }

    /** Sends the queue; true when nothing is left waiting. */
    private suspend fun send(): Boolean {
        if (queue.pendingCount == 0) {
            // Nothing to send: says nothing about the connection, so the offline flag stays as the last call left it.
            _state.update { it.copy(pending = 0, issues = queue.issues) }
            return true
        }
        val r = queue.flush()
        _state.update { it.copy(pending = r.remaining, issues = queue.issues, offline = r.offline) }
        return r.remaining == 0
    }
}
