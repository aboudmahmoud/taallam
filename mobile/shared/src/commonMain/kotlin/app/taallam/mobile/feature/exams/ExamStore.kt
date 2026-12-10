package app.taallam.mobile.feature.exams

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.AttemptPaper
import app.taallam.mobile.api.ExamSitting
import app.taallam.mobile.api.IntegrityEvent
import app.taallam.mobile.api.PaperQuestion
import app.taallam.mobile.api.StartAttempt
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.offline.LocalStore
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.io.IOException
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.jsonPrimitive
import kotlin.time.Clock
import kotlin.time.Instant
import kotlin.uuid.ExperimentalUuidApi
import kotlin.uuid.Uuid

enum class ExamPhase { LIST, LOADING, TAKING, DONE }

data class ExamState(
    val phase: ExamPhase = ExamPhase.LIST,
    val loading: Boolean = false,
    val sittings: List<ExamSitting> = emptyList(),
    val paper: AttemptPaper? = null,
    val index: Int = 0,
    val answers: Map<String, JsonObject> = emptyMap(),
    val unsent: Int = 0,
    val offline: Boolean = false,
    val remainingMs: Long = 0,
    val confirming: Boolean = false,
    val doneStatus: String? = null,
    val error: String? = null,
) {
    val questions: List<PaperQuestion> get() = paper?.sections?.flatMap { it.questions }.orEmpty()
    val answeredCount: Int get() = questions.count { answered(answers[it.examQuestionId]) }
}

sealed interface ExamIntent {
    data object Load : ExamIntent
    data class Start(val sittingId: String) : ExamIntent
    data class Resume(val attemptId: String) : ExamIntent
    data class Answer(val examQuestionId: String, val response: JsonObject) : ExamIntent
    data class Go(val index: Int) : ExamIntent
    data object Flush : ExamIntent
    data object AskSubmit : ExamIntent
    data object CancelSubmit : ExamIntent
    data object Submit : ExamIntent
    /** The app went to the background or came back (reported as integrity events). */
    data class Focus(val lost: Boolean) : ExamIntent
    data object Back : ExamIntent
}

/** Whether a response counts as answered (for the navigator and the submit summary). */
fun answered(r: JsonObject?): Boolean = r != null && r.values.any { v ->
    when (v) {
        is JsonArray -> v.any { e -> e !is JsonPrimitive || e.content.isNotEmpty() }
        is JsonObject -> v.isNotEmpty()
        is JsonPrimitive -> v.content.isNotEmpty()
        else -> false
    }
}

/**
 * The exam player (M14) on the phone. Answers go to the journal first, then to the server every few seconds and on
 * reconnect; the countdown runs on the server's clock (the device's may be wrong) and the attempt is submitted when it
 * reaches zero. Losing focus is reported. A 409 means the attempt closed or moved to another device.
 */
@OptIn(ExperimentalUuidApi::class)
class ExamStore(
    private val api: TaallamApi,
    private val local: LocalStore,
    private val scope: CoroutineScope,
    private val clock: Clock = Clock.System,
    private val saveEveryMs: Long = 3_000,
) {
    private val _state = MutableStateFlow(ExamState())
    val state: StateFlow<ExamState> = _state

    private val journals = JournalRepository(local)
    private val sendLock = Mutex()
    private var journal: Journal? = null
    private var offsetMs = 0L
    private var loop: Job? = null
    private val events = mutableListOf<IntegrityEvent>()
    private var submitting = false

    /** A stable per-install id, sent as X-Device-Id. */
    val deviceId: String = local.read(DEVICE_KEY) ?: "mobile-${Uuid.random()}".also { local.write(DEVICE_KEY, it) }

    fun dispatch(intent: ExamIntent) {
        when (intent) {
            ExamIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                scope.launch {
                    guard { _state.update { it.copy(sittings = api.myExams()) } }
                    _state.update { it.copy(loading = false) }
                }
            }
            is ExamIntent.Start -> open { api.startAttempt(intent.sittingId, StartAttempt(deviceId, clock.now().toString())) }
            is ExamIntent.Resume -> open { api.attempt(intent.attemptId) }
            is ExamIntent.Answer -> {
                val j = journal ?: return
                if (_state.value.phase != ExamPhase.TAKING) return
                remember(j.record(intent.examQuestionId, intent.response, clock.now().toString()))
            }
            is ExamIntent.Go -> _state.update { it.copy(index = intent.index.coerceIn(0, (it.questions.size - 1).coerceAtLeast(0))) }
            ExamIntent.Flush -> scope.launch { flush() }
            ExamIntent.AskSubmit -> _state.update { it.copy(confirming = true) }
            ExamIntent.CancelSubmit -> _state.update { it.copy(confirming = false) }
            ExamIntent.Submit -> scope.launch { submit() }
            is ExamIntent.Focus -> if (_state.value.phase == ExamPhase.TAKING) {
                events += IntegrityEvent(if (intent.lost) "APP_BACKGROUNDED" else "FOCUS_RETURNED", clock.now().toString())
                if (!intent.lost) scope.launch { flush() }
            }
            ExamIntent.Back -> {
                loop?.cancel()
                journal = null
                _state.update { ExamState(sittings = it.sittings) }
                dispatch(ExamIntent.Load)
            }
        }
    }

    private fun open(fetch: suspend () -> AttemptPaper) {
        _state.update { it.copy(phase = ExamPhase.LOADING, error = null) }
        scope.launch {
            try {
                val p = fetch()
                offsetMs = Instant.parse(p.serverTime).toEpochMilliseconds() - clock.now().toEpochMilliseconds()
                if (p.status != "IN_PROGRESS") {
                    journals.clear(p.attemptId)
                    _state.update { it.copy(phase = ExamPhase.DONE, paper = p, doneStatus = p.status) }
                    return@launch
                }
                submitting = false
                remember(journals.load(p.attemptId).seed(p, clock.now().toString()), p)
                _state.update { it.copy(phase = ExamPhase.TAKING, paper = p, index = 0, remainingMs = remaining(p)) }
                startLoop()
            } catch (e: IOException) {
                _state.update { it.copy(phase = ExamPhase.LIST, error = "network") }
            } catch (e: ApiException) {
                _state.update { it.copy(phase = ExamPhase.LIST, error = e.code) }
            }
        }
    }

    private fun remember(j: Journal, paper: AttemptPaper? = null) {
        journal = j
        journals.save(j)
        _state.update { s -> s.copy(paper = paper ?: s.paper, answers = j.entries.mapValues { it.value.response }, unsent = j.pending().size) }
    }

    private fun remaining(p: AttemptPaper): Long =
        (Instant.parse(p.deadlineAt).toEpochMilliseconds() - (clock.now().toEpochMilliseconds() + offsetMs)).coerceAtLeast(0)

    /** Ticks the clock every second, saves every [saveEveryMs], and submits at zero. */
    private fun startLoop() {
        loop?.cancel()
        if (saveEveryMs <= 0) return
        loop = scope.launch {
            var sinceSave = 0L
            while (isActive && _state.value.phase == ExamPhase.TAKING) {
                delay(1_000)
                val p = _state.value.paper ?: break
                val left = remaining(p)
                _state.update { it.copy(remainingMs = left) }
                if (left == 0L) { submit(); break }
                sinceSave += 1_000
                if (sinceSave >= saveEveryMs) { sinceSave = 0; flush() }
            }
        }
    }

    /** Sends pending answers (100 at a time) and queued events. Offline: everything stays in the journal. */
    suspend fun flush() = sendLock.withLock {
        val j = journal ?: return@withLock
        if (submitting) return@withLock
        try {
            var current = j
            for (batch in current.pending().chunked(100)) {
                val res = api.saveAnswers(current.attemptId, batch, deviceId)
                res.serverTime?.let { offsetMs = Instant.parse(it).toEpochMilliseconds() - clock.now().toEpochMilliseconds() }
                current = (journal ?: current).acknowledge(res.acknowledged)
                remember(current)
            }
            if (events.isNotEmpty()) {
                val batch = events.toList()
                api.logEvents(current.attemptId, batch, deviceId)
                events.removeAll(batch)
            }
            _state.update { it.copy(offline = false, error = null) }
        } catch (e: IOException) {
            _state.update { it.copy(offline = true) }
        } catch (e: ApiException) {
            if (e.status == 409) closedOrMoved(j.attemptId, e.code) else _state.update { it.copy(error = e.code) }
        }
    }

    private suspend fun closedOrMoved(attemptId: String, code: String) {
        val p = runCatching { api.attempt(attemptId) }.getOrNull()
        if (p != null && p.status != "IN_PROGRESS") {
            loop?.cancel()
            journals.clear(attemptId)
            _state.update { it.copy(phase = ExamPhase.DONE, paper = p, doneStatus = p.status, confirming = false) }
        } else {
            _state.update { it.copy(error = code) }
        }
    }

    private suspend fun submit() {
        val j = journal ?: return
        if (submitting) return
        submitting = true
        try {
            val row = sendLock.withLock { api.submitAttempt(j.attemptId, (journal ?: j).pending(), deviceId) }
            loop?.cancel()
            journals.clear(j.attemptId)
            _state.update { it.copy(phase = ExamPhase.DONE, doneStatus = row.status, confirming = false, unsent = 0) }
        } catch (e: IOException) {
            submitting = false // still in the journal: the student can retry, and the server closes it at the deadline
            _state.update { it.copy(offline = true, error = "network", confirming = false) }
        } catch (e: ApiException) {
            submitting = false
            if (e.status == 409) closedOrMoved(j.attemptId, e.code) else _state.update { it.copy(error = e.code, confirming = false) }
        }
    }

    private suspend fun guard(block: suspend () -> Unit) {
        try {
            block()
        } catch (e: IOException) {
            _state.update { it.copy(error = "network") }
        } catch (e: ApiException) {
            _state.update { it.copy(error = e.code) }
        }
    }

    companion object {
        const val DEVICE_KEY = "device.id"

        /** h:mm:ss or m:ss. */
        fun clock(ms: Long): String {
            val s = (ms + 999) / 1000
            val h = s / 3600
            val m = (s % 3600) / 60
            val sec = (s % 60).toString().padStart(2, '0')
            return if (h > 0) "$h:${m.toString().padStart(2, '0')}:$sec" else "$m:$sec"
        }

        fun keys(r: JsonObject?): List<String> = (r?.get("keys") as? JsonArray)?.map { it.jsonPrimitive.content }.orEmpty()

        fun choice(keys: List<String>): JsonObject = JsonObject(mapOf("keys" to JsonArray(keys.map { JsonPrimitive(it) })))

        fun text(value: String): JsonObject = JsonObject(mapOf("text" to JsonPrimitive(value)))

        fun bool(value: Boolean): JsonObject = JsonObject(mapOf("value" to JsonPrimitive(value)))

        fun number(value: Double?): JsonObject = if (value == null) JsonObject(emptyMap()) else JsonObject(mapOf("number" to JsonPrimitive(value)))

        fun blanks(values: List<String>): JsonObject = JsonObject(mapOf("blanks" to JsonArray(values.map { JsonPrimitive(it) })))

        fun order(values: List<Int>): JsonObject = JsonObject(mapOf("order" to JsonArray(values.map { JsonPrimitive(it) })))

        fun pairs(values: Map<String, Int>): JsonObject =
            JsonObject(mapOf("pairs" to JsonObject(values.mapValues { (_, v): Map.Entry<String, Int> -> JsonPrimitive(v) as JsonElement })))
    }
}
