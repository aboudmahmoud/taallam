package app.taallam.mobile.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.material3.Card
import androidx.compose.material3.FilterChip
import androidx.compose.material3.IconButton
import androidx.compose.material3.LinearProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.Occurrence
import app.taallam.mobile.feature.family.ExamPlanStore
import app.taallam.mobile.feature.family.PresenceStore
import app.taallam.mobile.feature.family.WeekStore
import app.taallam.mobile.resources.*
import kotlinx.datetime.DatePeriod
import kotlinx.datetime.LocalDate
import kotlinx.datetime.TimeZone
import kotlinx.datetime.isoDayNumber
import kotlinx.datetime.number
import kotlinx.datetime.plus
import kotlinx.datetime.toLocalDateTime
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource
import kotlin.math.roundToInt
import kotlin.time.Clock
import kotlin.time.Instant

private fun two(n: Int) = n.toString().padStart(2, '0')

/** An instant as the institution's own clock shows it: "10/12 · 14:00". */
internal fun schoolTime(iso: String, timeZone: String): String = runCatching {
    val t = Instant.parse(iso).toLocalDateTime(TimeZone.of(timeZone))
    "${t.date.day}/${t.date.month.number} · ${two(t.hour)}:${two(t.minute)}"
}.getOrDefault(iso)

internal fun percentText(rate: Double) = "${(rate * 100).roundToInt()}%"

private fun shortDate(d: LocalDate) = "${d.day}/${d.month.number}"

private fun occurrenceText(kind: String): StringResource? = when (kind) {
    "EXAM" -> Res.string.occ_exam
    "HOLIDAY" -> Res.string.occ_holiday
    "EVENT" -> Res.string.occ_event
    "SUBSTITUTION" -> Res.string.occ_substitution
    else -> null
}

/** One line of a day: when, what, and what kind of thing it is unless it is an ordinary lesson. */
@Composable
internal fun OccurrenceRow(o: Occurrence, timeZone: String, language: String) {
    Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        Text(
            if (o.allDay) stringResource(Res.string.all_day) else clockTime(o.startsAt, timeZone), Modifier.width(64.dp),
            style = MaterialTheme.typography.labelLarge, color = MaterialTheme.colorScheme.primary,
        )
        Text(o.title.resolve(language), Modifier.weight(1f))
        occurrenceText(o.kind)?.let { Text(stringResource(it), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.onSurfaceVariant) }
    }
}

/** A student's week: lessons, exams, events and holidays, for them or for their parent. */
@Composable
fun WeekScreen(store: WeekStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.load() }
    val language = Locale.current.language
    ScreenColumn(stringResource(Res.string.week_title), onBack) {
        Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
            IconButton(onClick = store::previous) { LineIcon(IconPaths.ChevronLeft, stringResource(Res.string.week_previous), mirrored = true) }
            Text("${shortDate(state.start)} – ${shortDate(state.start.plus(DatePeriod(days = 6)))}", style = MaterialTheme.typography.titleMedium)
            IconButton(onClick = store::next) { LineIcon(IconPaths.ChevronRight, stringResource(Res.string.week_next), mirrored = true) }
        }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.loading && state.days.isEmpty()) Text(stringResource(Res.string.loading))
        else if (state.days.isEmpty() && state.error == null) Text(stringResource(Res.string.week_free))
        state.days.forEach { (day, items) ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
                    val name = stringResource(dayText(day.dayOfWeek.isoDayNumber))
                    val isToday = day == state.today
                    Text(
                        "$name · ${if (isToday) stringResource(Res.string.today_title) else shortDate(day)}", style = MaterialTheme.typography.titleSmall,
                        fontWeight = FontWeight.SemiBold, color = if (isToday) MaterialTheme.colorScheme.primary else MaterialTheme.colorScheme.onSurface,
                    )
                    items.forEach { OccurrenceRow(it, timeZone, language) }
                }
            }
        }
    }
}

/** How often the student came, for them and their parent. */
@Composable
fun PresenceScreen(store: PresenceStore, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.load() }
    ScreenColumn(stringResource(Res.string.presence_title), onBack) {
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            listOf(7 to Res.string.range_week, 30 to Res.string.range_month, 120 to Res.string.range_term).forEach { (days, label) ->
                FilterChip(selected = state.days == days, onClick = { store.load(days) }, label = { Text(stringResource(label)) })
            }
        }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        val s = state.summary
        val rate = s?.attendanceRate
        if (state.loading) {
            Text(stringResource(Res.string.loading))
        } else if (state.error == null && (s == null || rate == null && s.excused == 0)) {
            Text(stringResource(Res.string.presence_none))
        } else if (s != null) {
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(12.dp)) {
                    if (rate != null) {
                        Text(percentText(rate), style = MaterialTheme.typography.displaySmall, fontWeight = FontWeight.SemiBold)
                        Text(stringResource(Res.string.figure_presence), color = MaterialTheme.colorScheme.onSurfaceVariant)
                        LinearProgressIndicator(progress = { rate.toFloat() }, modifier = Modifier.fillMaxWidth())
                    }
                    listOf(
                        Res.string.status_present to s.present, Res.string.status_late to s.late,
                        Res.string.status_absent to s.absent, Res.string.status_excused to s.excused,
                    ).forEach { (label, n) ->
                        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                            Text(stringResource(label))
                            Text(n.toString(), fontWeight = FontWeight.SemiBold)
                        }
                    }
                }
            }
        }
    }
}

/** A child's online exams, for their parent. */
@Composable
fun ExamPlanScreen(store: ExamPlanStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.load() }
    val language = Locale.current.language
    val now = Clock.System.now()
    ScreenColumn(stringResource(Res.string.exam_plan_title), onBack) {
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.loading) Text(stringResource(Res.string.loading))
        else if (state.exams.isEmpty() && state.error == null) Text(stringResource(Res.string.exams_none))
        state.exams.forEach { e ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text(e.title?.resolve(language).orEmpty(), style = MaterialTheme.typography.titleSmall)
                    Text("${schoolTime(e.windowStart, timeZone)} – ${schoolTime(e.windowEnd, timeZone)}", style = MaterialTheme.typography.bodySmall)
                    Text(stringResource(Res.string.exam_minutes, e.durationMinutes ?: 0), style = MaterialTheme.typography.bodySmall)
                    val missed = e.myAttemptStatus in setOf(null, "NOT_STARTED") && Instant.parse(e.windowEnd) < now
                    Text(
                        stringResource(if (missed) Res.string.exam_missed else attemptText(e.myAttemptStatus)), style = MaterialTheme.typography.labelLarge,
                        color = if (missed) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.primary,
                    )
                }
            }
        }
    }
}
