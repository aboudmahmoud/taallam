package app.taallam.mobile.feature.classes

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TeachingAssignment
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

data class ClassesState(
    val loading: Boolean = false,
    val assignments: List<TeachingAssignment> = emptyList(),
    val open: TeachingAssignment? = null,
    val roster: List<StudentSummary> = emptyList(),
    val error: String? = null,
)

sealed interface ClassesIntent {
    data object Load : ClassesIntent
    data class OpenRoster(val assignment: TeachingAssignment) : ClassesIntent
    data object Back : ClassesIntent
}

/** A teacher's current classes and subjects, and the roster of each. */
class ClassesStore(private val api: TaallamApi, private val scope: CoroutineScope) {
    private val _state = MutableStateFlow(ClassesState())
    val state: StateFlow<ClassesState> = _state

    fun dispatch(intent: ClassesIntent) {
        when (intent) {
            ClassesIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                guard {
                    val current = api.myAssignments().filter { it.validTo == null }
                    _state.update { it.copy(loading = false, assignments = current) }
                }
            }
            is ClassesIntent.OpenRoster -> {
                _state.update { it.copy(open = intent.assignment, roster = emptyList(), loading = true, error = null) }
                guard {
                    val roster = api.roster(intent.assignment.id)
                    _state.update { it.copy(loading = false, roster = roster) }
                }
            }
            ClassesIntent.Back -> _state.update { it.copy(open = null, roster = emptyList()) }
        }
    }

    private fun guard(block: suspend () -> Unit) {
        scope.launch {
            try {
                block()
            } catch (e: ApiException) {
                _state.update { it.copy(loading = false, error = e.code) }
            } catch (e: IOException) {
                _state.update { it.copy(loading = false, error = "network") }
            }
        }
    }
}
