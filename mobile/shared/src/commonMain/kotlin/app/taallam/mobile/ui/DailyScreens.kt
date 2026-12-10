package app.taallam.mobile.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.AttendanceStatus
import app.taallam.mobile.feature.attendance.AttendanceIntent
import app.taallam.mobile.feature.attendance.AttendanceStore
import app.taallam.mobile.feature.attendance.SubmitOutcome
import app.taallam.mobile.feature.notifications.NotificationsIntent
import app.taallam.mobile.feature.notifications.NotificationsStore
import app.taallam.mobile.feature.timetable.TimetableIntent
import app.taallam.mobile.feature.timetable.TimetableStore
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.absent_count
import app.taallam.mobile.resources.all_present
import app.taallam.mobile.resources.attendance_queued
import app.taallam.mobile.resources.attendance_sent
import app.taallam.mobile.resources.attendance_title
import app.taallam.mobile.resources.back
import app.taallam.mobile.resources.day_1
import app.taallam.mobile.resources.day_2
import app.taallam.mobile.resources.day_3
import app.taallam.mobile.resources.day_4
import app.taallam.mobile.resources.day_5
import app.taallam.mobile.resources.day_6
import app.taallam.mobile.resources.day_7
import app.taallam.mobile.resources.dismiss
import app.taallam.mobile.resources.issue_conflict
import app.taallam.mobile.resources.issue_rejected
import app.taallam.mobile.resources.mark_all_read
import app.taallam.mobile.resources.medical_alert
import app.taallam.mobile.resources.no_lessons
import app.taallam.mobile.resources.no_notifications
import app.taallam.mobile.resources.no_rosters
import app.taallam.mobile.resources.notifications_title
import app.taallam.mobile.resources.offline_copy
import app.taallam.mobile.resources.pending_ops
import app.taallam.mobile.resources.period_n
import app.taallam.mobile.resources.refresh
import app.taallam.mobile.resources.save_attendance
import app.taallam.mobile.resources.status_absent
import app.taallam.mobile.resources.status_excused
import app.taallam.mobile.resources.status_late
import app.taallam.mobile.resources.status_present
import app.taallam.mobile.resources.sync_now
import app.taallam.mobile.resources.synced_at
import app.taallam.mobile.resources.timetable_title
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource

internal fun dayText(isoDay: Int): StringResource = when (isoDay) {
    1 -> Res.string.day_1
    2 -> Res.string.day_2
    3 -> Res.string.day_3
    4 -> Res.string.day_4
    5 -> Res.string.day_5
    6 -> Res.string.day_6
    else -> Res.string.day_7
}

private val markable = listOf(AttendanceStatus.PRESENT, AttendanceStatus.ABSENT, AttendanceStatus.LATE, AttendanceStatus.EXCUSED)

private fun statusText(s: AttendanceStatus): StringResource = when (s) {
    AttendanceStatus.ABSENT -> Res.string.status_absent
    AttendanceStatus.LATE -> Res.string.status_late
    AttendanceStatus.EXCUSED -> Res.string.status_excused
    else -> Res.string.status_present
}

@Composable
internal fun ScreenColumn(title: String, onBack: () -> Unit, content: @Composable () -> Unit) {
    OnBack(action = onBack)
    Column(
        Modifier.widthIn(max = 720.dp).fillMaxWidth().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
            Text(title, Modifier.weight(1f), style = MaterialTheme.typography.headlineSmall)
            TextButton(onClick = onBack) { Text(stringResource(Res.string.back)) }
        }
        content()
    }
}

/** The weekly timetable from the device's copy; works without a connection (R8.5). */
@Composable
fun TimetableScreen(store: TimetableStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(TimetableIntent.Load) }
    val language = Locale.current.language
    ScreenColumn(stringResource(Res.string.timetable_title), onBack) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedButton(onClick = { store.dispatch(TimetableIntent.Refresh) }, enabled = !state.loading) { Text(stringResource(Res.string.refresh)) }
            if (state.loading) CircularProgressIndicator()
        }
        if (state.offline) Text(stringResource(Res.string.offline_copy), color = MaterialTheme.colorScheme.tertiary)
        state.syncedAt?.let { Text(stringResource(Res.string.synced_at, schoolTime(it, timeZone)), style = MaterialTheme.typography.bodySmall) }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.days.isEmpty() && !state.loading) Text(stringResource(Res.string.no_lessons))
        state.days.forEach { (day, lessons) ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                    Text(stringResource(dayText(day)), style = MaterialTheme.typography.titleMedium)
                    lessons.forEach { l ->
                        HorizontalDivider()
                        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                            Column(Modifier.weight(1f)) {
                                Text(l.subjectName?.resolve(language) ?: "—", fontWeight = FontWeight.SemiBold)
                                Text(
                                    listOfNotNull(l.groupName?.resolve(language), l.teacherName?.resolve(language), l.roomName?.resolve(language)).joinToString(" · "),
                                    style = MaterialTheme.typography.bodySmall,
                                )
                            }
                            Column(horizontalAlignment = Alignment.End) {
                                Text(stringResource(Res.string.period_n, l.periodNo), style = MaterialTheme.typography.bodySmall)
                                Text("${l.startsAt}–${l.endsAt}", style = MaterialTheme.typography.bodySmall)
                            }
                        }
                    }
                }
            }
        }
    }
}

/** Taking attendance, online or not (R9.2): saved on the device first, sent when there is a connection. */
@Composable
fun AttendanceScreen(store: AttendanceStore, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(AttendanceIntent.Load) }
    val language = Locale.current.language
    val open = state.open
    ScreenColumn(open?.className?.resolve(language) ?: stringResource(Res.string.attendance_title), if (open != null) ({ store.dispatch(AttendanceIntent.Back) }) else onBack) {
        if (state.offline) Text(stringResource(Res.string.offline_copy), color = MaterialTheme.colorScheme.tertiary)
        if (state.pending > 0) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Text(stringResource(Res.string.pending_ops, state.pending))
                OutlinedButton(onClick = { store.dispatch(AttendanceIntent.Sync) }) { Text(stringResource(Res.string.sync_now)) }
            }
        }
        if (state.issues.isNotEmpty()) {
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    state.issues.forEach { i ->
                        Text(
                            if (i.status == "CONFLICT") stringResource(Res.string.issue_conflict) else stringResource(Res.string.issue_rejected, stringResource(errorText(i.code ?: "unknown"))),
                            color = MaterialTheme.colorScheme.error,
                        )
                    }
                    TextButton(onClick = { store.dispatch(AttendanceIntent.DismissIssues) }) { Text(stringResource(Res.string.dismiss)) }
                }
            }
        }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }

        if (open == null) {
            if (state.loading && state.rosters.isEmpty()) CircularProgressIndicator()
            if (!state.loading && state.rosters.isEmpty()) Text(stringResource(Res.string.no_rosters))
            state.rosters.forEach { r ->
                Card(Modifier.fillMaxWidth().clickable(role = Role.Button) { store.dispatch(AttendanceIntent.Open(r.classSectionId)) }) {
                    Column(Modifier.padding(12.dp)) {
                        Text(r.className.resolve(language), style = MaterialTheme.typography.titleMedium)
                        Text("${r.students.size} · ${r.onDate}", style = MaterialTheme.typography.bodySmall)
                    }
                }
            }
            return@ScreenColumn
        }

        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            OutlinedButton(onClick = { store.dispatch(AttendanceIntent.AllPresent) }) { Text(stringResource(Res.string.all_present)) }
            Text(stringResource(Res.string.absent_count, state.absentCount))
        }
        open.students.forEach { s ->
            Column(Modifier.fillMaxWidth(), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                HorizontalDivider()
                Text(s.fullName.resolve(language), fontWeight = FontWeight.SemiBold)
                if (s.hasMedicalAlert) Text(stringResource(Res.string.medical_alert), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall)
                FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    markable.forEach { st ->
                        FilterChip(
                            selected = state.statusOf(s.id) == st,
                            onClick = { store.dispatch(AttendanceIntent.Mark(s.id, st)) },
                            label = { Text(stringResource(statusText(st))) },
                        )
                    }
                }
            }
        }
        Button(onClick = { store.dispatch(AttendanceIntent.Submit) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.save_attendance)) }
        when (state.lastSubmit) {
            SubmitOutcome.SENT -> Text(stringResource(Res.string.attendance_sent), color = MaterialTheme.colorScheme.primary)
            SubmitOutcome.QUEUED -> Text(stringResource(Res.string.attendance_queued), color = MaterialTheme.colorScheme.tertiary)
            null -> Unit
        }
    }
}

/** The in-app inbox: absence alerts for parents, cover lessons for teachers (R10.3). */
@Composable
fun NotificationsScreen(store: NotificationsStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(NotificationsIntent.Load) }
    ScreenColumn(stringResource(Res.string.notifications_title), onBack) {
        if (state.unread > 0) TextButton(onClick = { store.dispatch(NotificationsIntent.ReadAll) }) { Text(stringResource(Res.string.mark_all_read)) }
        if (state.loading) CircularProgressIndicator()
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (!state.loading && state.items.isEmpty()) Text(stringResource(Res.string.no_notifications))
        state.items.forEach { n ->
            Card(Modifier.fillMaxWidth().clickable(role = Role.Button) { store.dispatch(NotificationsIntent.Read(n.id)) }) {
                Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text(n.title, fontWeight = if (n.readAt == null) FontWeight.Bold else FontWeight.Normal)
                    Text(n.body, style = MaterialTheme.typography.bodyMedium)
                    Text(schoolTime(n.createdAt, timeZone), style = MaterialTheme.typography.bodySmall)
                }
            }
        }
    }
}
