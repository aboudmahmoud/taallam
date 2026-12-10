package app.taallam.mobile.feature.university

import app.taallam.mobile.api.AcademicStanding
import app.taallam.mobile.api.Course
import app.taallam.mobile.api.CourseRegistration
import app.taallam.mobile.api.CourseSection
import app.taallam.mobile.api.RegistrationWindow
import app.taallam.mobile.api.TermRef
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlin.time.Clock
import kotlin.time.Instant
import kotlin.uuid.ExperimentalUuidApi
import kotlin.uuid.Uuid
import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

enum class WindowPhase { NONE, EARLY, OPEN, CLOSED }

data class UniversityState(
    val busy: Boolean = false,
    val terms: List<TermRef> = emptyList(),
    val termId: String? = null,
    val courses: List<Course> = emptyList(),
    val sections: List<CourseSection> = emptyList(),
    val mine: List<CourseRegistration> = emptyList(),
    val window: RegistrationWindow? = null,
    val phase: WindowPhase = WindowPhase.NONE,
    val standing: AcademicStanding? = null,
    val dropping: String? = null,
    val error: String? = null,
) {
    val load: Double get() = mine.filter { it.active }.sumOf { it.creditHours }

    /** Sections of courses the student is not already in this term. */
    val available: List<CourseSection>
        get() = mine.filter { it.active || it.status == "COMPLETED" }.map { it.courseCode }.toSet().let { taken -> sections.filter { it.courseCode !in taken } }
}

sealed interface UniversityIntent {
    data object Load : UniversityIntent
    data class SelectTerm(val id: String) : UniversityIntent
    data class Register(val sectionId: String) : UniversityIntent
    data class AskDrop(val registrationId: String?) : UniversityIntent
    data object ConfirmDrop : UniversityIntent
}

/** Course registration and standing for a university student (M32). The server checks every rule and says which one failed. */
class UniversityStore(
    private val api: TaallamApi,
    private val studentId: () -> String?,
    private val scope: CoroutineScope,
    private val now: () -> Instant = Clock.System::now,
    private val newKey: () -> String = ::randomKey,
) {
    private val _state = MutableStateFlow(UniversityState())
    val state: StateFlow<UniversityState> = _state
    // A retry after a lost answer returns the first registration instead of a second attempt.
    private val keys = mutableMapOf<String, String>()

    fun dispatch(intent: UniversityIntent) {
        when (intent) {
            UniversityIntent.Load -> act {
                val terms = api.currentTerms()
                val today = now().toString().take(10)
                _state.update { s -> s.copy(terms = terms, termId = s.termId ?: (terms.firstOrNull { today in it.startsOn..it.endsOn } ?: terms.firstOrNull())?.id, courses = api.courses()) }
                refresh()
            }
            is UniversityIntent.SelectTerm -> {
                if (_state.value.busy) return
                _state.update { it.copy(termId = intent.id, sections = emptyList(), mine = emptyList(), window = null, phase = WindowPhase.NONE, dropping = null) }
                act { refresh() }
            }
            is UniversityIntent.Register -> act {
                try {
                    api.register(intent.sectionId, keys.getOrPut(intent.sectionId, newKey))
                } catch (e: ApiException) {
                    // A refusal is final for this key: after the reason is fixed, the next try is a new one.
                    if (e.status < 500) keys.remove(intent.sectionId)
                    throw e
                }
                keys.remove(intent.sectionId)
                refresh()
            }
            is UniversityIntent.AskDrop -> _state.update { it.copy(dropping = intent.registrationId) }
            UniversityIntent.ConfirmDrop -> {
                val id = _state.value.dropping ?: return
                act {
                    api.dropCourse(id)
                    _state.update { it.copy(dropping = null) }
                    refresh()
                }
            }
        }
    }

    private suspend fun refresh() {
        val term = _state.value.termId ?: return
        val sections = api.sections(term)
        val mine = api.registrations(term)
        val window = api.registrationWindow(term)
        val standing = studentId()?.let { api.standing(it) }
        _state.update { it.copy(sections = sections, mine = mine, window = window, phase = phase(window), standing = standing) }
    }

    private fun phase(w: RegistrationWindow?): WindowPhase = when {
        w == null -> WindowPhase.NONE
        now() < Instant.parse(w.opensAt) -> WindowPhase.EARLY
        now() > Instant.parse(w.closesAt) -> WindowPhase.CLOSED
        else -> WindowPhase.OPEN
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

    private companion object {
        @OptIn(ExperimentalUuidApi::class)
        fun randomKey(): String = Uuid.random().toString()
    }
}

/** "MATH101 (C) + (CS101 / CS102)": + means all of them, / any of them (the same notation as the web). */
fun ruleText(rule: JsonObject?, nested: Boolean = false): String {
    if (rule == null) return ""
    fun text(e: JsonElement?) = (e as? JsonPrimitive)?.contentOrNull
    text(rule["course"])?.let { course -> return text(rule["minGrade"])?.let { "$course ($it)" } ?: course }
    val all = rule["all"] as? JsonArray
    val items = (all ?: rule["any"] as? JsonArray).orEmpty().filterIsInstance<JsonObject>()
    val text = items.joinToString(if (all != null) " + " else " / ") { ruleText(it, true) }
    return if (nested && items.size > 1) "($text)" else text
}
