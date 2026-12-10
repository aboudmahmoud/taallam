package app.taallam.mobile.feature.nursery

import app.taallam.mobile.api.DailyReport
import app.taallam.mobile.api.PickupAuthorization
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.util.Phone
import kotlinx.datetime.DatePeriod
import kotlinx.datetime.LocalDate
import kotlinx.datetime.plus
import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

data class NurseryState(
    val busy: Boolean = false,
    val children: List<StudentSummary> = emptyList(),
    val childId: String? = null,
    val day: LocalDate,
    val today: LocalDate = day,
    val report: DailyReport? = null,
    /** The day's photos by file id. */
    val photos: Map<String, ByteArray> = emptyMap(),
    val people: List<PickupAuthorization> = emptyList(),
    /** The code last asked for, by authorization id, shown until another is asked for. */
    val code: Pair<String, String>? = null,
    val newName: String = "",
    val newPhone: String = "",
    val removing: String? = null,
    val error: String? = null,
)

sealed interface NurseryIntent {
    data object Load : NurseryIntent
    data class SelectChild(val id: String) : NurseryIntent
    data class MoveDay(val days: Int) : NurseryIntent
    data class NameChanged(val value: String) : NurseryIntent
    data class PhoneChanged(val value: String) : NurseryIntent
    data object AddPerson : NurseryIntent
    data class AskRemove(val id: String?) : NurseryIntent
    data object ConfirmRemove : NurseryIntent
    data class AskCode(val id: String) : NurseryIntent
}

/** A guardian's nursery screen (M31): the child's day with its photos, and who may collect the child. */
class NurseryStore(private val api: TaallamApi, private val scope: CoroutineScope, today: LocalDate) {
    private val _state = MutableStateFlow(NurseryState(day = today))
    val state: StateFlow<NurseryState> = _state

    fun dispatch(intent: NurseryIntent) {
        when (intent) {
            NurseryIntent.Load -> act {
                val children = api.students().items
                _state.update { it.copy(children = children, childId = it.childId ?: children.firstOrNull()?.id) }
                loadDay()
                loadPeople()
            }
            is NurseryIntent.SelectChild -> {
                if (_state.value.busy) return
                // Nothing of the other child stays on screen while this one loads.
                _state.update { it.copy(childId = intent.id, report = null, photos = emptyMap(), people = emptyList(), code = null, removing = null) }
                act { loadDay(); loadPeople() }
            }
            is NurseryIntent.MoveDay -> {
                val s = _state.value
                val day = s.day.plus(DatePeriod(days = intent.days))
                if (s.busy || day > s.today) return
                _state.update { it.copy(day = day, report = null, photos = emptyMap()) }
                act { loadDay() }
            }
            is NurseryIntent.NameChanged -> _state.update { it.copy(newName = intent.value.take(120)) }
            is NurseryIntent.PhoneChanged -> _state.update { it.copy(newPhone = intent.value) }
            NurseryIntent.AddPerson -> {
                val s = _state.value
                val child = s.childId ?: return
                val phone = Phone.normalize(s.newPhone) ?: return _state.update { it.copy(error = "invalid-phone") }
                act {
                    api.authorizePickup(PickupAuthorization(studentId = child, fullName = s.newName.trim(), phone = phone))
                    _state.update { it.copy(newName = "", newPhone = "") }
                    loadPeople()
                }
            }
            is NurseryIntent.AskRemove -> _state.update { it.copy(removing = intent.id) }
            NurseryIntent.ConfirmRemove -> {
                val id = _state.value.removing ?: return
                act {
                    api.revokePickup(id)
                    _state.update { it.copy(removing = null, code = it.code?.takeIf { c -> c.first != id }) }
                    loadPeople()
                }
            }
            is NurseryIntent.AskCode -> {
                val child = _state.value.childId ?: return
                act {
                    val code = api.pickupCode(intent.id, child).code
                    _state.update { it.copy(code = code?.let { c -> intent.id to c }) }
                }
            }
        }
    }

    private suspend fun loadDay() {
        val s = _state.value
        val child = s.childId ?: return
        val report = api.dailyReport(child, s.day.toString())
        _state.update { it.copy(report = report, photos = emptyMap()) }
        report?.entries.orEmpty().mapNotNull { it.photoFileId }.forEach { id ->
            val url = api.fileInfo(id).downloadUrl ?: return@forEach
            val bytes = api.download(url)
            _state.update { it.copy(photos = it.photos + (id to bytes)) }
        }
    }

    private suspend fun loadPeople() {
        val people = api.pickupAuthorizations(_state.value.childId ?: return)
        _state.update { it.copy(people = people) }
    }

    private fun act(block: suspend () -> Unit) {
        if (_state.value.busy) return
        _state.update { it.copy(busy = true, error = null) }
        scope.launch {
            val error = try {
                block()
                null
            } catch (e: ApiException) {
                e.code
            } catch (e: IOException) {
                "network"
            }
            _state.update { it.copy(busy = false, error = error) }
        }
    }
}
