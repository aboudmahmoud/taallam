package app.taallam.mobile.feature.homework

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.Homework
import app.taallam.mobile.api.Submission
import app.taallam.mobile.api.SubmissionWrite
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlin.uuid.ExperimentalUuidApi
import kotlin.uuid.Uuid

/** A photo or file chosen for a submission. */
class PickedFile(val name: String, val mime: String, val bytes: ByteArray)

data class HomeworkState(
    val loading: Boolean = false,
    val items: List<Homework> = emptyList(),
    val open: Homework? = null,
    val mine: Submission? = null,
    val text: String = "",
    val files: List<PickedFile> = emptyList(),
    val submitting: Boolean = false,
    val submitted: Boolean = false,
    val error: String? = null,
    /** A parent reads their child's homework; the student hands it in. */
    val readOnly: Boolean = false,
) {
    /** Whether a (re)submission is possible now; the server enforces the same rules. */
    val canSubmit: Boolean
        get() {
            val h = open ?: return false
            if (readOnly) return false
            if (h.status == "CLOSED") return false
            return when (h.mySubmissionStatus) {
                null, "NOT_SUBMITTED", "RETURNED" -> true
                "SUBMITTED" -> h.allowResubmit && h.status != "OVERDUE"
                else -> false
            }
        }
}

sealed interface HomeworkIntent {
    data object Load : HomeworkIntent
    data class Open(val id: String) : HomeworkIntent
    data class Text(val value: String) : HomeworkIntent
    data class Attach(val file: PickedFile) : HomeworkIntent
    data class Detach(val index: Int) : HomeworkIntent
    data object Submit : HomeworkIntent
    data object Back : HomeworkIntent
}

/**
 * A student's homework (R7.2): the list with their status, the task, and handing in text and photos. A submission
 * attempt keeps its idempotency key and the ids of files already uploaded, so retrying after a dropped connection
 * neither uploads twice nor submits twice.
 */
@OptIn(ExperimentalUuidApi::class)
class HomeworkStore(private val api: TaallamApi, private val scope: CoroutineScope, private val studentId: String? = null, readOnly: Boolean = false) {
    private val _state = MutableStateFlow(HomeworkState(readOnly = readOnly))
    val state: StateFlow<HomeworkState> = _state

    private var attemptKey: String? = null
    private val uploaded = mutableMapOf<PickedFile, String>()

    fun dispatch(intent: HomeworkIntent) {
        when (intent) {
            HomeworkIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                scope.launch {
                    guard { _state.update { it.copy(items = api.homework(studentId = studentId).items) } }
                    _state.update { it.copy(loading = false) }
                }
            }
            is HomeworkIntent.Open -> scope.launch {
                resetAttempt()
                _state.update { it.copy(open = it.items.firstOrNull { h -> h.id == intent.id }, mine = null, text = "", files = emptyList(), submitted = false, error = null) }
                guard {
                    val h = api.homeworkItem(intent.id)
                    val mine = api.submissions(intent.id).firstOrNull { studentId == null || it.studentId == null || it.studentId == studentId }
                    _state.update { it.copy(open = h, mine = mine) }
                }
            }
            is HomeworkIntent.Text -> _state.update { it.copy(text = intent.value) }
            is HomeworkIntent.Attach -> _state.update { if (it.files.size >= MAX_FILES) it.copy(error = "too-many-files") else it.copy(files = it.files + intent.file, error = null) }
            is HomeworkIntent.Detach -> _state.update { it.copy(files = it.files.filterIndexed { i, _ -> i != intent.index }) }
            HomeworkIntent.Submit -> scope.launch { submit() }
            HomeworkIntent.Back -> {
                resetAttempt()
                _state.update { it.copy(open = null, mine = null, text = "", files = emptyList(), submitted = false, error = null) }
                dispatch(HomeworkIntent.Load)
            }
        }
    }

    private fun resetAttempt() {
        attemptKey = null
        uploaded.clear()
    }

    private suspend fun submit() {
        val s = _state.value
        val h = s.open ?: return
        if (s.submitting || !s.canSubmit) return
        if (s.text.isBlank() && s.files.isEmpty()) {
            _state.update { it.copy(error = "submission-empty") }
            return
        }
        _state.update { it.copy(submitting = true, error = null) }
        val key = attemptKey ?: Uuid.random().toString().also { attemptKey = it }
        guard {
            val ids = s.files.map { f -> uploaded[f] ?: api.upload(f.name, f.mime, f.bytes, "SUBMISSION").also { uploaded[f] = it } }
            val mine = api.submitHomework(h.id, SubmissionWrite(s.text.trim().ifEmpty { null }, ids), key)
            resetAttempt()
            val fresh = runCatching { api.homeworkItem(h.id) }.getOrDefault(h)
            _state.update { it.copy(mine = mine, open = fresh, text = "", files = emptyList(), submitted = true) }
        }
        _state.update { it.copy(submitting = false) }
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
        const val MAX_FILES = 10
    }
}
