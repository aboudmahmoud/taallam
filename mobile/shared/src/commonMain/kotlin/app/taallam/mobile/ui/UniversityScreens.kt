package app.taallam.mobile.ui

import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.CourseRegistration
import app.taallam.mobile.api.CourseSection
import app.taallam.mobile.feature.university.UniversityIntent
import app.taallam.mobile.feature.university.UniversityState
import app.taallam.mobile.feature.university.UniversityStore
import app.taallam.mobile.feature.university.WindowPhase
import app.taallam.mobile.feature.university.ruleText
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.pickup_cancel
import app.taallam.mobile.resources.reg_completed
import app.taallam.mobile.resources.reg_dropped
import app.taallam.mobile.resources.reg_registered
import app.taallam.mobile.resources.reg_waitlisted
import app.taallam.mobile.resources.reg_withdrawn
import app.taallam.mobile.resources.standing_deans_list
import app.taallam.mobile.resources.standing_good
import app.taallam.mobile.resources.standing_probation
import app.taallam.mobile.resources.standing_suspended
import app.taallam.mobile.resources.standing_warning
import app.taallam.mobile.resources.university_available
import app.taallam.mobile.resources.university_closed
import app.taallam.mobile.resources.university_credits
import app.taallam.mobile.resources.university_cumulative
import app.taallam.mobile.resources.university_drop
import app.taallam.mobile.resources.university_drop_yes
import app.taallam.mobile.resources.university_hours
import app.taallam.mobile.resources.university_load
import app.taallam.mobile.resources.university_none
import app.taallam.mobile.resources.university_opens
import app.taallam.mobile.resources.university_position
import app.taallam.mobile.resources.university_register
import app.taallam.mobile.resources.university_requires
import app.taallam.mobile.resources.university_seats
import app.taallam.mobile.resources.university_term
import app.taallam.mobile.resources.university_title
import app.taallam.mobile.resources.university_wait
import kotlin.time.Instant
import kotlinx.datetime.TimeZone
import kotlinx.datetime.toLocalDateTime
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource

private fun statusText(status: String): StringResource = when (status) {
    "REGISTERED" -> Res.string.reg_registered
    "WAITLISTED" -> Res.string.reg_waitlisted
    "COMPLETED" -> Res.string.reg_completed
    "WITHDRAWN" -> Res.string.reg_withdrawn
    else -> Res.string.reg_dropped
}

private fun standingText(standing: String): StringResource = when (standing) {
    "WARNING" -> Res.string.standing_warning
    "PROBATION" -> Res.string.standing_probation
    "SUSPENDED" -> Res.string.standing_suspended
    "DEANS_LIST" -> Res.string.standing_deans_list
    else -> Res.string.standing_good
}

/** 3.0 reads "3", 1.5 stays "1.5". */
private fun hours(n: Double?): String = when {
    n == null -> "—"
    n % 1.0 == 0.0 -> n.toInt().toString()
    else -> n.toString()
}

/** Register, join a waitlist, drop, and follow the GPA (M32). */
@Composable
fun UniversityScreen(store: UniversityStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    val lng = Locale.current.language
    LaunchedEffect(store) { store.dispatch(UniversityIntent.Load) }

    ScreenColumn(stringResource(Res.string.university_title), onBack) {
        if (state.terms.size > 1) {
            Row(Modifier.horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                state.terms.forEach { x -> FilterChip(selected = x.id == state.termId, onClick = { store.dispatch(UniversityIntent.SelectTerm(x.id)) }, label = { Text(x.name.resolve(lng)) }) }
            }
        }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.busy) CircularProgressIndicator()
        state.standing?.let { s ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text(stringResource(standingText(s.standing)), style = MaterialTheme.typography.titleMedium)
                    Text(stringResource(Res.string.university_cumulative, s.cumulativeGpa?.toString() ?: "—"))
                    Text(stringResource(Res.string.university_term, s.termGpa?.toString() ?: "—"))
                    Text(stringResource(Res.string.university_credits, hours(s.creditsEarned)))
                    Text(stringResource(Res.string.university_load, hours(state.load), hours(s.maxCredits)))
                }
            }
        }
        if (!state.busy && state.mine.isEmpty()) Text(stringResource(Res.string.university_none))
        state.mine.forEach { MyCourse(it, state, lng, store) }

        Text(stringResource(Res.string.university_available), style = MaterialTheme.typography.titleMedium)
        when (state.phase) {
            WindowPhase.EARLY -> Text(stringResource(Res.string.university_opens, state.window?.opensAt?.let { localTime(it, timeZone) }.orEmpty()))
            WindowPhase.OPEN -> Unit
            else -> if (!state.busy) Text(stringResource(Res.string.university_closed))
        }
        state.available.forEach { Section(it, state, lng, store) }
    }
}

private fun localTime(iso: String, timeZone: String): String =
    Instant.parse(iso).toLocalDateTime(runCatching { TimeZone.of(timeZone) }.getOrDefault(TimeZone.of("Africa/Cairo"))).let { "${it.date} ${it.time.toString().take(5)}" }

@Composable
private fun MyCourse(r: CourseRegistration, state: UniversityState, lng: String, store: UniversityStore) {
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Text("${r.courseCode} · ${r.courseTitle.resolve(lng)}", style = MaterialTheme.typography.titleMedium)
            Text(listOfNotNull(stringResource(statusText(r.status)), r.waitlistPosition?.let { stringResource(Res.string.university_position, it) }, r.finalLetter).joinToString(" · "), color = MaterialTheme.colorScheme.primary)
            if (r.active && state.dropping != r.id) TextButton(onClick = { store.dispatch(UniversityIntent.AskDrop(r.id)) }) { Text(stringResource(Res.string.university_drop)) }
            if (state.dropping == r.id) {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(onClick = { store.dispatch(UniversityIntent.ConfirmDrop) }, enabled = !state.busy) { Text(stringResource(Res.string.university_drop_yes)) }
                    OutlinedButton(onClick = { store.dispatch(UniversityIntent.AskDrop(null)) }) { Text(stringResource(Res.string.pickup_cancel)) }
                }
            }
        }
    }
}

@Composable
private fun Section(s: CourseSection, state: UniversityState, lng: String, store: UniversityStore) {
    val free = (s.capacity - s.enrolled).coerceAtLeast(0)
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            Text("${s.courseCode} · ${s.courseTitle.resolve(lng)}", style = MaterialTheme.typography.titleMedium)
            Text(listOfNotNull(stringResource(Res.string.university_hours, hours(s.creditHours)), s.instructorName?.resolve(lng)).joinToString(" · "))
            s.meetings.forEach { Text("${stringResource(dayText(it.dayOfWeek))} ${it.startsAt}–${it.endsAt}") }
            ruleText(state.courses.firstOrNull { it.id == s.courseId }?.prerequisite).takeIf { it.isNotEmpty() }?.let { Text(stringResource(Res.string.university_requires, it), style = MaterialTheme.typography.bodySmall) }
            Text(stringResource(Res.string.university_seats, free), style = MaterialTheme.typography.bodySmall)
            if (state.phase == WindowPhase.OPEN) {
                Button(onClick = { store.dispatch(UniversityIntent.Register(s.id)) }, enabled = !state.busy) { Text(stringResource(if (free > 0) Res.string.university_register else Res.string.university_wait)) }
            }
        }
    }
}
