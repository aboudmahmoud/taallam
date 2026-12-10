package app.taallam.mobile.feature.exams

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.Appeal
import app.taallam.mobile.api.ComputedResult
import app.taallam.mobile.api.FileAppeal
import app.taallam.mobile.api.LocalizedText
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

data class ResultsState(
    val loading: Boolean = false,
    val results: List<ComputedResult> = emptyList(),
    val subjects: Map<String, LocalizedText> = emptyMap(),
    val appeals: List<Appeal> = emptyList(),
    /** The exam result being appealed, while the form is open. */
    val appealing: ComputedResult? = null,
    val reason: String = "",
    val sending: Boolean = false,
    val filed: Appeal? = null,
    /** A downloaded paper, waiting to be opened. */
    val paper: ByteArray? = null,
    val fetching: ComputedResult? = null,
    val error: String? = null,
)

sealed interface ResultsIntent {
    data object Load : ResultsIntent
    data class OpenAppeal(val result: ComputedResult) : ResultsIntent
    data class Reason(val value: String) : ResultsIntent
    data object SendAppeal : ResultsIntent
    data object CloseAppeal : ResultsIntent
    data class Paper(val result: ComputedResult) : ResultsIntent
    data object PaperOpened : ResultsIntent
    data class Withdraw(val appealId: String) : ResultsIntent
}

/** Published results for a student or a parent's children (M16), and their appeals (M18). */
class ResultsStore(private val api: TaallamApi, private val scope: CoroutineScope, private val studentId: String? = null) {
    private val _state = MutableStateFlow(ResultsState())
    val state: StateFlow<ResultsState> = _state

    fun dispatch(intent: ResultsIntent) {
        when (intent) {
            ResultsIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                scope.launch {
                    guard {
                        val results = api.results(studentId)
                        val subjects = runCatching { api.subjects() }.getOrDefault(emptyList()).associate { it.id to it.name }
                        val appeals = api.appeals().items.filter { studentId == null || it.studentId == null || it.studentId == studentId }
                        _state.update { it.copy(results = sorted(results), subjects = subjects, appeals = appeals) }
                    }
                    _state.update { it.copy(loading = false) }
                }
            }
            is ResultsIntent.OpenAppeal -> _state.update { it.copy(appealing = intent.result, reason = "", filed = null, error = null) }
            is ResultsIntent.Reason -> _state.update { it.copy(reason = intent.value) }
            ResultsIntent.CloseAppeal -> _state.update { it.copy(appealing = null, reason = "", filed = null) }
            is ResultsIntent.Paper -> if (_state.value.fetching == null) {
                _state.update { it.copy(fetching = intent.result, error = null) }
                scope.launch {
                    guard { val pdf = api.examPaper(intent.result.periodRef!!, intent.result.studentId); _state.update { it.copy(paper = pdf) } }
                    _state.update { it.copy(fetching = null) }
                }
            }
            ResultsIntent.PaperOpened -> _state.update { it.copy(paper = null) }
            ResultsIntent.SendAppeal -> scope.launch { send() }
            is ResultsIntent.Withdraw -> scope.launch {
                guard {
                    val updated = api.transitionAppeal(intent.appealId, "WITHDRAW")
                    _state.update { s -> s.copy(appeals = s.appeals.map { if (it.id == updated.id) updated else it }) }
                }
            }
        }
    }

    private suspend fun send() {
        val s = _state.value
        val r = s.appealing ?: return
        if (s.sending) return
        val reason = s.reason.trim()
        if (reason.length < 10) {
            _state.update { it.copy(error = "invalid-reason") }
            return
        }
        _state.update { it.copy(sending = true, error = null) }
        guard {
            val appeal = api.fileAppeal(FileAppeal(r.periodRef!!, r.studentId, reason))
            _state.update { it.copy(filed = appeal, appeals = listOf(appeal) + it.appeals) }
        }
        _state.update { it.copy(sending = false) }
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
        /** Exams first, then grading periods; within each, by subject. */
        fun sorted(results: List<ComputedResult>) = results.sortedWith(compareBy({ if (it.periodKind == "EXAM") 0 else 1 }, { it.subjectId }))
    }
}
