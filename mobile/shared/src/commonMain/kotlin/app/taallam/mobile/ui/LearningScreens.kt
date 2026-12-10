package app.taallam.mobile.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.feature.homework.HomeworkIntent
import app.taallam.mobile.feature.homework.HomeworkStore
import app.taallam.mobile.feature.library.LibraryIntent
import app.taallam.mobile.feature.library.LibraryStore
import app.taallam.mobile.feature.plans.PlansIntent
import app.taallam.mobile.feature.plans.PlansStore
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.attachments
import app.taallam.mobile.resources.attempt_no
import app.taallam.mobile.resources.choose_file
import app.taallam.mobile.resources.coverage_AHEAD
import app.taallam.mobile.resources.coverage_BEHIND
import app.taallam.mobile.resources.coverage_ON_TRACK
import app.taallam.mobile.resources.coverage_delta
import app.taallam.mobile.resources.download_offline
import app.taallam.mobile.resources.downloaded
import app.taallam.mobile.resources.downloading
import app.taallam.mobile.resources.due_at
import app.taallam.mobile.resources.feedback
import app.taallam.mobile.resources.homework_title
import app.taallam.mobile.resources.hw_CLOSED
import app.taallam.mobile.resources.hw_DUE_SOON
import app.taallam.mobile.resources.hw_OPEN
import app.taallam.mobile.resources.hw_OVERDUE
import app.taallam.mobile.resources.late_rule_reject
import app.taallam.mobile.resources.late_tag
import app.taallam.mobile.resources.library_title
import app.taallam.mobile.resources.loading
import app.taallam.mobile.resources.mark_taught
import app.taallam.mobile.resources.marks_of
import app.taallam.mobile.resources.mine_GRADED
import app.taallam.mobile.resources.mine_NOT_SUBMITTED
import app.taallam.mobile.resources.mine_RETURNED
import app.taallam.mobile.resources.mine_SUBMITTED
import app.taallam.mobile.resources.no_content
import app.taallam.mobile.resources.no_homework
import app.taallam.mobile.resources.no_plans
import app.taallam.mobile.resources.offline_copy
import app.taallam.mobile.resources.open_video
import app.taallam.mobile.resources.penalty_of
import app.taallam.mobile.resources.pending_ops
import app.taallam.mobile.resources.pending_sync
import app.taallam.mobile.resources.plan_progress
import app.taallam.mobile.resources.plans_title
import app.taallam.mobile.resources.remove
import app.taallam.mobile.resources.remove_download
import app.taallam.mobile.resources.saved_version
import app.taallam.mobile.resources.submit_homework
import app.taallam.mobile.resources.submitted_ok
import app.taallam.mobile.resources.sync_now
import app.taallam.mobile.resources.take_photo
import app.taallam.mobile.resources.taught
import app.taallam.mobile.resources.week_of
import app.taallam.mobile.resources.your_answer
import kotlinx.datetime.TimeZone
import kotlinx.datetime.toLocalDateTime
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource
import kotlin.time.Clock

/** The school's calendar date now (yyyy-MM-dd), in the tenant's time zone rather than the phone's. */
fun schoolToday(timeZone: String, clock: Clock = Clock.System): String =
    clock.now().toLocalDateTime(runCatching { TimeZone.of(timeZone) }.getOrDefault(TimeZone.of("Africa/Cairo"))).date.toString()

private val Behind = Color(0xFFB3261E)
private val Ahead = Color(0xFF1B6EC2)

private fun coverageText(status: String): StringResource = when (status) {
    "BEHIND" -> Res.string.coverage_BEHIND
    "AHEAD" -> Res.string.coverage_AHEAD
    else -> Res.string.coverage_ON_TRACK
}

/** A teacher's plans and marking lessons taught, online or not (R5.2/R5.3). */
@Composable
fun PlansScreen(store: PlansStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(PlansIntent.Load) }
    val language = Locale.current.language
    val open = state.openId
    ScreenColumn(stringResource(Res.string.plans_title), onBack = { if (open != null) store.dispatch(PlansIntent.Back) else onBack() }) {
        if (state.offline) Text(stringResource(Res.string.offline_copy), style = MaterialTheme.typography.bodySmall)
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.pending > 0) {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Text(stringResource(Res.string.pending_ops, state.pending))
                TextButton(onClick = { store.dispatch(PlansIntent.Sync) }) { Text(stringResource(Res.string.sync_now)) }
            }
        }
        if (open == null) {
            if (state.loading && state.plans.isEmpty()) CircularProgressIndicator()
            else if (state.plans.isEmpty()) Text(stringResource(Res.string.no_plans))
            state.plans.forEach { p ->
                Card(Modifier.fillMaxWidth().clickable(role = Role.Button) { store.dispatch(PlansIntent.Open(p.id)) }) {
                    Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text(p.label?.resolve(language) ?: p.id.take(8), style = MaterialTheme.typography.titleSmall)
                        Text(stringResource(Res.string.plan_progress, p.taught, p.total), style = MaterialTheme.typography.bodySmall)
                    }
                }
            }
        } else {
            state.coverage?.let { c ->
                val color = when (c.status) { "BEHIND" -> Behind; "AHEAD" -> Ahead; else -> MaterialTheme.colorScheme.primary }
                Card(Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text(stringResource(coverageText(c.status)), color = color, style = MaterialTheme.typography.titleSmall)
                        Text(stringResource(Res.string.plan_progress, c.taughtToDate, c.plannedToDate))
                        Text(stringResource(Res.string.coverage_delta, c.weeksDelta.toString()), style = MaterialTheme.typography.bodySmall)
                    }
                }
            }
            state.lessons.forEach { l ->
                Card(Modifier.fillMaxWidth()) {
                    Row(Modifier.padding(12.dp).fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
                        Column(Modifier.weight(1f)) {
                            Text("${l.lesson.code} · ${l.lesson.title.resolve(language)}")
                            l.weekStart?.let { Text(stringResource(Res.string.week_of, it), style = MaterialTheme.typography.bodySmall) }
                        }
                        when {
                            l.pending -> Text(stringResource(Res.string.pending_sync), style = MaterialTheme.typography.bodySmall)
                            l.taught -> Text(stringResource(Res.string.taught), color = MaterialTheme.colorScheme.primary)
                            else -> OutlinedButton(onClick = { store.dispatch(PlansIntent.MarkTaught(l.lesson.id, schoolToday(timeZone))) }) {
                                Text(stringResource(Res.string.mark_taught))
                            }
                        }
                    }
                }
            }
        }
    }
}

/** Published lessons, saved copies that open offline, and the reader (R6.2/R6.3). */
@Composable
fun LibraryScreen(store: LibraryStore, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(LibraryIntent.Load) }
    val language = Locale.current.language
    val reader = state.reader
    val uri = LocalUriHandler.current
    ScreenColumn(reader?.title?.resolve(language) ?: stringResource(Res.string.library_title), onBack = { if (reader != null) store.dispatch(LibraryIntent.Back) else onBack() }) {
        if (state.offline) Text(stringResource(Res.string.offline_copy), style = MaterialTheme.typography.bodySmall)
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (reader == null) {
            if (state.loading && state.items.isEmpty()) CircularProgressIndicator()
            else if (state.items.isEmpty()) Text(stringResource(Res.string.no_content))
            state.items.forEach { item ->
                Card(Modifier.fillMaxWidth().clickable(role = Role.Button) { store.dispatch(LibraryIntent.Open(item.id)) }) {
                    Row(Modifier.padding(16.dp).fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
                        Text(item.title.resolve(language), Modifier.weight(1f), style = MaterialTheme.typography.titleSmall)
                        if (item.id in state.saved) Text(stringResource(Res.string.downloaded), style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.primary)
                    }
                }
            }
        } else {
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                reader.version?.let { Text(stringResource(Res.string.saved_version, it), style = MaterialTheme.typography.bodySmall) }
                when {
                    state.downloading == reader.id -> Text(stringResource(Res.string.downloading))
                    reader.id in state.saved -> TextButton(onClick = { store.dispatch(LibraryIntent.Remove(reader.id)) }) { Text(stringResource(Res.string.remove_download)) }
                    else -> OutlinedButton(onClick = { store.dispatch(LibraryIntent.Download(reader.id)) }) { Text(stringResource(Res.string.download_offline)) }
                }
            }
            RichDocView(reader.body, reader.images, Modifier.fillMaxWidth())
            reader.videoUrl?.let { url -> Button(onClick = { runCatching { uri.openUri(url) } }) { Text(stringResource(Res.string.open_video)) } }
            if (reader.files.isNotEmpty()) {
                Text(stringResource(Res.string.attachments), style = MaterialTheme.typography.titleSmall)
                reader.files.forEach { (_, name) -> Text("• $name") }
            }
        }
    }
}

private fun homeworkStatusText(s: String): StringResource = when (s) {
    "DUE_SOON" -> Res.string.hw_DUE_SOON
    "OVERDUE" -> Res.string.hw_OVERDUE
    "CLOSED" -> Res.string.hw_CLOSED
    else -> Res.string.hw_OPEN
}

private fun mineText(s: String?): StringResource = when (s) {
    "SUBMITTED" -> Res.string.mine_SUBMITTED
    "GRADED" -> Res.string.mine_GRADED
    "RETURNED" -> Res.string.mine_RETURNED
    else -> Res.string.mine_NOT_SUBMITTED
}

private fun marks(v: Double): String = if (v == v.toLong().toDouble()) v.toLong().toString() else v.toString()

/** A learner's homework: the list, the task and handing in text and photos (R7.2). */
@Composable
fun HomeworkScreen(store: HomeworkStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(HomeworkIntent.Load) }
    val language = Locale.current.language
    val open = state.open
    val picker = rememberAttachmentPicker { store.dispatch(HomeworkIntent.Attach(it)) }
    ScreenColumn(open?.title?.resolve(language) ?: stringResource(Res.string.homework_title), onBack = { if (open != null) store.dispatch(HomeworkIntent.Back) else onBack() }) {
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (open == null) {
            if (state.loading && state.items.isEmpty()) Text(stringResource(Res.string.loading))
            else if (state.items.isEmpty()) Text(stringResource(Res.string.no_homework))
            state.items.forEach { h ->
                Card(Modifier.fillMaxWidth().clickable(role = Role.Button) { store.dispatch(HomeworkIntent.Open(h.id)) }) {
                    Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text(h.title.resolve(language), style = MaterialTheme.typography.titleSmall)
                        Text(stringResource(Res.string.due_at, schoolTime(h.dueAt, timeZone)), style = MaterialTheme.typography.bodySmall)
                        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            // How near the deadline is matters only until the work is handed in.
                            if (h.mySubmissionStatus !in setOf("SUBMITTED", "GRADED")) AssistChip(onClick = {}, label = { Text(stringResource(homeworkStatusText(h.status))) })
                            AssistChip(onClick = {}, label = { Text(stringResource(mineText(h.mySubmissionStatus))) })
                        }
                    }
                }
            }
        } else {
            Text(stringResource(Res.string.due_at, schoolTime(open.dueAt, timeZone)))
            if (open.latePolicy == "REJECT") Text(stringResource(Res.string.late_rule_reject), style = MaterialTheme.typography.bodySmall)
            RichDocView(open.body, emptyMap(), Modifier.fillMaxWidth())
            open.attachments.orEmpty().takeIf { it.isNotEmpty() }?.let { files ->
                Text(stringResource(Res.string.attachments), style = MaterialTheme.typography.titleSmall)
                files.forEach { Text("• ${it.fileName}") }
            }
            state.mine?.let { s ->
                Card(Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            Text(stringResource(mineText(s.status)), style = MaterialTheme.typography.titleSmall)
                            Text(stringResource(Res.string.attempt_no, s.attempt), style = MaterialTheme.typography.bodySmall)
                            if (s.late) Text(stringResource(Res.string.late_tag), color = Behind, style = MaterialTheme.typography.bodySmall)
                        }
                        s.marks?.let { Text(stringResource(Res.string.marks_of, marks(it), marks(open.maxMarks))) }
                        s.penaltyApplied?.takeIf { it > 0 }?.let { Text(stringResource(Res.string.penalty_of, marks(it)), style = MaterialTheme.typography.bodySmall) }
                        s.text?.let { Text(it) }
                        s.attachments.forEach { Text("• ${it.fileName}", style = MaterialTheme.typography.bodySmall) }
                        s.feedback?.let {
                            Text(stringResource(Res.string.feedback), style = MaterialTheme.typography.titleSmall)
                            RichDocView(it, emptyMap())
                        }
                    }
                }
            }
            if (state.submitted) Text(stringResource(Res.string.submitted_ok), color = MaterialTheme.colorScheme.primary)
            if (state.canSubmit) {
                OutlinedTextField(
                    value = state.text, onValueChange = { store.dispatch(HomeworkIntent.Text(it)) },
                    label = { Text(stringResource(Res.string.your_answer)) }, minLines = 3, modifier = Modifier.fillMaxWidth(),
                )
                state.files.forEachIndexed { i, f ->
                    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                        Text(f.name, Modifier.weight(1f))
                        TextButton(onClick = { store.dispatch(HomeworkIntent.Detach(i)) }) { Text(stringResource(Res.string.remove)) }
                    }
                }
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    if (picker.canCapture) OutlinedButton(onClick = picker::capture) { Text(stringResource(Res.string.take_photo)) }
                    if (picker.canPick) OutlinedButton(onClick = picker::pick) { Text(stringResource(Res.string.choose_file)) }
                }
                Button(onClick = { store.dispatch(HomeworkIntent.Submit) }, enabled = !state.submitting, modifier = Modifier.fillMaxWidth()) {
                    if (state.submitting) CircularProgressIndicator(Modifier.padding(2.dp)) else Text(stringResource(Res.string.submit_homework))
                }
            }
        }
    }
}
