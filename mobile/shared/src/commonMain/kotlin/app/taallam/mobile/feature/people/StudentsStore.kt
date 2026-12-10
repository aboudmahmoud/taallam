package app.taallam.mobile.feature.people

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.StudentDetail
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

data class StudentsState(
    val loading: Boolean = false,
    val students: List<StudentSummary> = emptyList(),
    val query: String = "",
    val selected: StudentDetail? = null,
    val loadingDetail: Boolean = false,
    /** PNG bytes of the signed digital ID card, once loaded. */
    val card: ByteArray? = null,
    val error: String? = null,
)

sealed interface StudentsIntent {
    data object Load : StudentsIntent
    data class QueryChanged(val query: String) : StudentsIntent
    data object Search : StudentsIntent
    data class Open(val id: String) : StudentsIntent
    data object ShowCard : StudentsIntent
    data object Close : StudentsIntent
}

/**
 * Students the signed-in person may see. The server applies the data scope, so the same screen serves a parent
 * (their children), a student (themself) and staff (their branch or classes).
 */
class StudentsStore(private val api: TaallamApi, private val scope: CoroutineScope) {
    private val _state = MutableStateFlow(StudentsState())
    val state: StateFlow<StudentsState> = _state
    private var detailJob: Job? = null

    fun dispatch(intent: StudentsIntent) {
        when (intent) {
            StudentsIntent.Load, StudentsIntent.Search -> {
                _state.update { it.copy(loading = true, error = null) }
                val query = _state.value.query
                guard {
                    val students = api.students(query).items
                    _state.update { it.copy(loading = false, students = students) }
                }
            }
            is StudentsIntent.QueryChanged -> _state.update { it.copy(query = intent.query) }
            is StudentsIntent.Open -> {
                detailJob?.cancel()
                _state.update { it.copy(selected = null, card = null, loadingDetail = true, error = null) }
                detailJob = guard {
                    val detail = api.student(intent.id)
                    _state.update { it.copy(selected = detail, loadingDetail = false) }
                }
            }
            StudentsIntent.ShowCard -> {
                val id = _state.value.selected?.id ?: return
                _state.update { it.copy(loadingDetail = true, error = null) }
                guard {
                    val card = api.idCardImage(id)
                    _state.update { it.copy(card = card, loadingDetail = false) }
                }
            }
            StudentsIntent.Close -> {
                detailJob?.cancel()
                _state.update { it.copy(selected = null, card = null, loadingDetail = false) }
            }
        }
    }

    private fun guard(block: suspend () -> Unit): Job = scope.launch {
        try {
            block()
        } catch (e: ApiException) {
            _state.update { it.copy(loading = false, loadingDetail = false, error = e.code) }
        } catch (e: IOException) {
            _state.update { it.copy(loading = false, loadingDetail = false, error = "network") }
        }
    }
}
