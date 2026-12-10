package app.taallam.mobile.feature.plans

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.CoverageRow
import app.taallam.mobile.api.LocalizedText
import app.taallam.mobile.api.MarkTaughtOp
import app.taallam.mobile.api.Syllabus
import app.taallam.mobile.api.SyllabusLesson
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TeachingPlan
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

/** What the device keeps so plans open and lessons can be marked in a dead zone. */
@Serializable
private data class PlansCopy(
    val plans: List<TeachingPlan> = emptyList(),
    val syllabi: Map<String, Syllabus> = emptyMap(),
    /** planId → lessons the server has as taught. */
    val taught: Map<String, List<String>> = emptyMap(),
    /** planId → lessons marked on this device and not yet confirmed. */
    val marked: Map<String, List<String>> = emptyMap(),
    /** "classId|subjectId" → label ("الأول أ · الرياضيات"). */
    val labels: Map<String, LocalizedText> = emptyMap(),
)

data class PlanSummary(val id: String, val label: LocalizedText?, val total: Int, val taught: Int)

data class PlanLesson(val lesson: SyllabusLesson, val unitCode: String, val weekStart: String?, val taught: Boolean, val pending: Boolean)

data class PlansState(
    val loading: Boolean = false,
    val plans: List<PlanSummary> = emptyList(),
    val openId: String? = null,
    val lessons: List<PlanLesson> = emptyList(),
    val coverage: CoverageRow? = null,
    val pending: Int = 0,
    val issues: List<OpIssue> = emptyList(),
    val offline: Boolean = false,
    val error: String? = null,
)

sealed interface PlansIntent {
    data object Load : PlansIntent
    data class Open(val planId: String) : PlansIntent
    /** [taughtOn] is the school's local date (yyyy-MM-dd). */
    data class MarkTaught(val lessonId: String, val taughtOn: String) : PlansIntent
    data object Sync : PlansIntent
    data object Back : PlansIntent
}

/**
 * A teacher's plans (R5.2) and marking lessons taught with or without a connection (R5.3). Marking saves a
 * `curriculum.mark-taught` op before sending it; the op id is kept with the delivery on the server, so a replay after a
 * lost response never counts a lesson twice.
 */
class PlansStore(
    private val api: TaallamApi,
    private val local: LocalStore,
    private val queue: OpQueue,
    private val scope: CoroutineScope,
) {
    private val json = Json { ignoreUnknownKeys = true; encodeDefaults = true }
    private val key = "plans"
    private val _state = MutableStateFlow(PlansState())
    val state: StateFlow<PlansState> = _state

    private fun copy(): PlansCopy = local.read(key)?.let { runCatching { json.decodeFromString(PlansCopy.serializer(), it) }.getOrNull() } ?: PlansCopy()
    private fun save(c: PlansCopy) = local.write(key, json.encodeToString(PlansCopy.serializer(), c))

    fun dispatch(intent: PlansIntent) {
        when (intent) {
            PlansIntent.Load -> {
                show(copy())
                _state.update { it.copy(loading = true, error = null) }
                scope.launch { refresh(); flush() }
            }
            is PlansIntent.Open -> {
                _state.update { it.copy(openId = intent.planId, coverage = null) }
                show(copy())
                scope.launch { refreshPlan(intent.planId) }
            }
            is PlansIntent.MarkTaught -> scope.launch { mark(intent.lessonId, intent.taughtOn) }
            PlansIntent.Sync -> scope.launch { flush(); _state.value.openId?.let { refreshPlan(it) } }
            PlansIntent.Back -> _state.update { it.copy(openId = null, lessons = emptyList(), coverage = null) }
        }
    }

    private fun show(c: PlansCopy) {
        val openId = _state.value.openId
        val summaries = c.plans.map { p ->
            val done = (c.taught[p.id].orEmpty() + c.marked[p.id].orEmpty()).toSet()
            PlanSummary(p.id, c.labels["${p.classSectionId}|${p.subjectId}"], p.items.size, p.items.count { it.lessonId in done })
        }
        val lessons = openId?.let { id ->
            val plan = c.plans.firstOrNull { it.id == id } ?: return@let emptyList()
            val weeks = plan.items.associate { it.lessonId to it.weekStart }
            val taught = c.taught[id].orEmpty().toSet()
            val marked = c.marked[id].orEmpty().toSet()
            c.syllabi[plan.syllabusId]?.units.orEmpty().sortedBy { it.ordinal }.flatMap { u ->
                u.lessons.sortedBy { it.ordinal }.map { l ->
                    PlanLesson(l, u.code, weeks[l.id], l.id in taught || l.id in marked, l.id in marked && l.id !in taught)
                }
            }
        }.orEmpty()
        _state.update { it.copy(plans = summaries, lessons = lessons, pending = queue.pendingCount, issues = queue.issues) }
    }

    private suspend fun refresh() {
        try {
            val plans = api.teachingPlans()
            val labels = runCatching {
                api.myAssignments().filter { it.classSectionId != null }.associate { a ->
                    "${a.classSectionId}|${a.subjectId}" to LocalizedText(
                        listOfNotNull(a.className?.ar, a.subjectName?.ar).joinToString(" · "),
                        listOfNotNull(a.className?.en ?: a.className?.ar, a.subjectName?.en ?: a.subjectName?.ar).joinToString(" · "),
                    )
                }
            }.getOrDefault(copy().labels)
            val old = copy()
            val syllabi = plans.map { it.syllabusId }.distinct().associateWith { id -> old.syllabi[id] ?: api.syllabus(id) }
            val taught = plans.associate { p -> p.id to api.deliveries(p.id).map { it.lessonId }.distinct() }
            // A lesson marked here stays shown as pending until the server lists it.
            val marked = old.marked.mapValues { (planId, ids) -> ids.filter { it !in taught[planId].orEmpty() } }.filterValues { it.isNotEmpty() }
            save(PlansCopy(plans, syllabi, taught, marked, labels))
            _state.update { it.copy(loading = false, offline = false) }
        } catch (e: IOException) {
            _state.update { it.copy(loading = false, offline = true) }
        } catch (e: ApiException) {
            _state.update { it.copy(loading = false, error = e.code) }
        }
        show(copy())
    }

    private suspend fun refreshPlan(planId: String) {
        val c = copy()
        val plan = c.plans.firstOrNull { it.id == planId } ?: return
        try {
            val taught = api.deliveries(planId).map { it.lessonId }.distinct()
            val syllabus = api.syllabus(plan.syllabusId)
            save(c.copy(taught = c.taught + (planId to taught), syllabi = c.syllabi + (plan.syllabusId to syllabus)))
            val coverage = plan.subjectId?.let { s -> api.coverage(plan.classSectionId, s).firstOrNull { it.planId == planId } }
            _state.update { it.copy(coverage = coverage, offline = false) }
        } catch (e: IOException) {
            _state.update { it.copy(offline = true) }
        } catch (e: ApiException) {
            _state.update { it.copy(error = e.code) }
        }
        show(copy())
    }

    private suspend fun mark(lessonId: String, taughtOn: String) {
        val planId = _state.value.openId ?: return
        val c = copy()
        if (lessonId in c.taught[planId].orEmpty() || lessonId in c.marked[planId].orEmpty()) return
        queue.enqueue("curriculum.mark-taught", json.encodeToJsonElement(MarkTaughtOp.serializer(), MarkTaughtOp(planId, lessonId, taughtOn)))
        save(c.copy(marked = c.marked + (planId to (c.marked[planId].orEmpty() + lessonId))))
        show(copy())
        flush()
    }

    private suspend fun flush() {
        // Nothing to send says nothing about the connection; keep what the last fetch learned.
        if (queue.pendingCount == 0) return
        val result = queue.flush()
        _state.update { it.copy(offline = result.offline, pending = result.remaining, issues = queue.issues) }
        if (!result.offline && result.remaining == 0 && (result.applied > 0 || result.issues.isNotEmpty())) {
            // Every mark was answered: the server's list is the truth now, so a refused mark stops showing as taught.
            save(copy().copy(marked = emptyMap()))
            _state.value.openId?.let { refreshPlan(it) } ?: refresh()
        }
        show(copy())
    }
}
