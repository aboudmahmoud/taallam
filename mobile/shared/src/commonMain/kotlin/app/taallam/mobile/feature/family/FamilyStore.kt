package app.taallam.mobile.feature.family

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.AttendanceSummary
import app.taallam.mobile.api.ExamSitting
import app.taallam.mobile.api.Me
import app.taallam.mobile.api.Occurrence
import app.taallam.mobile.api.StudentLedger
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.async
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.datetime.DatePeriod
import kotlinx.datetime.DayOfWeek
import kotlinx.datetime.LocalDate
import kotlinx.datetime.TimeZone
import kotlinx.datetime.minus
import kotlinx.datetime.plus
import kotlinx.datetime.toLocalDateTime
import kotlinx.io.IOException
import kotlin.time.Clock
import kotlin.time.Instant

/** The student the app is about: themself, or the child a parent has chosen, and what matters about them today. */
data class FamilyState(
    val loading: Boolean = false,
    val children: List<StudentSummary> = emptyList(),
    val studentId: String? = null,
    val today: List<Occurrence> = emptyList(),
    val nextExam: ExamSitting? = null,
    /** Homework still to hand in, and how much of it is late. Null when the role may not see it. */
    val homeworkDue: Int? = null,
    val homeworkLate: Int = 0,
    val attendance: AttendanceSummary? = null,
    val ledger: StudentLedger? = null,
)

sealed interface FamilyIntent {
    data object Load : FamilyIntent
    data class SelectChild(val id: String) : FamilyIntent
}

class FamilyStore(private val api: TaallamApi, private val me: Me, private val permits: (String) -> Boolean, private val scope: CoroutineScope, private val clock: Clock = Clock.System) {
    private val role = me.activeContext?.roleKey
    private val zone = runCatching { TimeZone.of(me.tenant.timeZone) }.getOrDefault(TimeZone.UTC)
    private val _state = MutableStateFlow(FamilyState(studentId = me.activeContext?.scopeId.takeIf { role == "student" }))
    val state: StateFlow<FamilyState> = _state

    fun dispatch(intent: FamilyIntent) {
        when (intent) {
            FamilyIntent.Load -> scope.launch {
                if (role == "parent") {
                    val children = attempt { api.students(limit = 50).items } ?: _state.value.children
                    _state.update { s -> s.copy(children = children, studentId = s.studentId?.takeIf { id -> children.any { it.id == id } } ?: children.firstOrNull()?.id) }
                }
                refresh()
            }
            is FamilyIntent.SelectChild -> if (intent.id != _state.value.studentId) {
                _state.update { FamilyState(children = it.children, studentId = intent.id) }
                scope.launch { refresh() }
            }
        }
    }

    /** Each part stands alone: one that is refused or fails is left out, and the rest still shows. */
    private suspend fun refresh() {
        val id = _state.value.studentId ?: return
        _state.update { it.copy(loading = true) }
        val now = clock.now()
        val today = now.toLocalDateTime(zone).date
        val loaded = coroutineScope {
            val lessons = async { if (permits("scheduling:timetable:view")) attempt { api.studentCalendar(id, today.toString(), today.toString()) } else null }
            val homework = async { if (permits("homework:item:view")) attempt { api.homework(studentId = id).items } else null }
            val exams = async { if (permits("grading:result:view")) attempt { api.studentExams(id) } else null }
            val attendance = async { if (permits("attendance:record:view")) attempt { api.attendanceSummary(id, today.minus(DatePeriod(days = 29)).toString(), today.toString()) } else null }
            val ledger = async { if (role == "parent" && permits("finance:ledger:view")) attempt { api.ledger(id) } else null }
            val open = homework.await()?.filter { it.mySubmissionStatus in setOf(null, "NOT_SUBMITTED", "RETURNED") && it.status != "CLOSED" }
            FamilyState(
                today = lessons.await().orEmpty(), homeworkDue = open?.size, homeworkLate = open?.count { it.status == "OVERDUE" } ?: 0,
                nextExam = exams.await()?.filter { Instant.parse(it.windowEnd) > now && it.myAttemptStatus in setOf(null, "NOT_STARTED", "IN_PROGRESS") }?.minByOrNull { it.windowStart },
                attendance = attendance.await(), ledger = ledger.await(),
            )
        }
        // The parent may have moved to another child meanwhile.
        _state.update { if (it.studentId == id) loaded.copy(children = it.children, studentId = id) else it }
    }

    private suspend fun <T> attempt(block: suspend () -> T): T? = try {
        block()
    } catch (_: ApiException) {
        null
    } catch (_: IOException) {
        null
    }
}

data class WeekState(
    val loading: Boolean = true,
    val start: LocalDate,
    val today: LocalDate,
    val days: List<Pair<LocalDate, List<Occurrence>>> = emptyList(),
    val error: String? = null,
)

/** A student's lessons, exams, events and holidays, a week at a time; the week starts on Saturday. */
class WeekStore(private val api: TaallamApi, private val studentId: String, timeZone: String, private val scope: CoroutineScope, clock: Clock = Clock.System) {
    private val zone = runCatching { TimeZone.of(timeZone) }.getOrDefault(TimeZone.UTC)
    private val today = clock.now().toLocalDateTime(zone).date
    private val _state = MutableStateFlow(WeekState(start = saturdayOf(today), today = today))
    val state: StateFlow<WeekState> = _state

    fun load() = show(_state.value.start)
    fun next() = show(_state.value.start.plus(DatePeriod(days = 7)))
    fun previous() = show(_state.value.start.minus(DatePeriod(days = 7)))

    private fun show(start: LocalDate) {
        _state.update { it.copy(loading = true, start = start, error = null) }
        scope.launch {
            val result = try {
                val end = start.plus(DatePeriod(days = 6))
                val days = byDay(api.studentCalendar(studentId, start.toString(), end.toString()), start, end, zone)
                WeekState(false, start, today, days)
            } catch (e: ApiException) {
                WeekState(false, start, today, error = e.code)
            } catch (_: IOException) {
                WeekState(false, start, today, error = "network")
            }
            _state.update { if (it.start == start) result else it }
        }
    }

    companion object {
        fun saturdayOf(day: LocalDate): LocalDate {
            var d = day
            while (d.dayOfWeek != DayOfWeek.SATURDAY) d = d.minus(DatePeriod(days = 1))
            return d
        }

        /** An event of several days appears on each of them; an all-day one ends at the midnight after its last day. */
        fun byDay(items: List<Occurrence>, from: LocalDate, to: LocalDate, zone: TimeZone): List<Pair<LocalDate, List<Occurrence>>> =
            generateSequence(from) { it.plus(DatePeriod(days = 1)) }.takeWhile { it <= to }.map { day ->
                day to items.filter { o ->
                    val first = Instant.parse(o.startsAt).toLocalDateTime(zone).date
                    val ends = Instant.parse(o.endsAt).toLocalDateTime(zone).date
                    val last = if (o.allDay && ends > first) ends.minus(DatePeriod(days = 1)) else ends
                    day in first..last
                }.sortedWith(compareBy({ !it.allDay }, { it.startsAt }))
            }.filter { it.second.isNotEmpty() }.toList()
    }
}

data class PresenceState(val loading: Boolean = true, val days: Int = 30, val summary: AttendanceSummary? = null, val error: String? = null)

/** How often a student was present, late or away over the last [PresenceState.days] days. */
class PresenceStore(private val api: TaallamApi, private val studentId: String, timeZone: String, private val scope: CoroutineScope, clock: Clock = Clock.System) {
    private val today = clock.now().toLocalDateTime(runCatching { TimeZone.of(timeZone) }.getOrDefault(TimeZone.UTC)).date
    private val _state = MutableStateFlow(PresenceState())
    val state: StateFlow<PresenceState> = _state

    fun load(days: Int = _state.value.days) {
        _state.update { it.copy(loading = true, days = days, error = null) }
        scope.launch {
            val result = try {
                PresenceState(false, days, api.attendanceSummary(studentId, today.minus(DatePeriod(days = days - 1)).toString(), today.toString()))
            } catch (e: ApiException) {
                PresenceState(false, days, error = e.code)
            } catch (_: IOException) {
                PresenceState(false, days, error = "network")
            }
            _state.update { if (it.days == days) result else it }
        }
    }
}

data class ExamPlanState(val loading: Boolean = true, val exams: List<ExamSitting> = emptyList(), val error: String? = null)

/** A parent's view of their child's online exams: when they are and whether they were handed in. */
class ExamPlanStore(private val api: TaallamApi, private val studentId: String, private val scope: CoroutineScope) {
    private val _state = MutableStateFlow(ExamPlanState())
    val state: StateFlow<ExamPlanState> = _state

    fun load() {
        scope.launch {
            _state.value = try {
                ExamPlanState(false, api.studentExams(studentId).sortedBy { it.windowStart })
            } catch (e: ApiException) {
                ExamPlanState(false, error = e.code)
            } catch (_: IOException) {
                ExamPlanState(false, error = "network")
            }
        }
    }
}
