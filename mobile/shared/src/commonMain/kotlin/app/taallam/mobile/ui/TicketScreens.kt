package app.taallam.mobile.ui

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.unit.dp
import app.taallam.mobile.feature.tickets.TicketsIntent
import app.taallam.mobile.feature.tickets.TicketsStore
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.loading
import app.taallam.mobile.resources.ticket_add_comment
import app.taallam.mobile.resources.ticket_assignee
import app.taallam.mobile.resources.ticket_body
import app.taallam.mobile.resources.ticket_comments
import app.taallam.mobile.resources.ticket_due
import app.taallam.mobile.resources.ticket_kind_COMPLAINT
import app.taallam.mobile.resources.ticket_kind_REQUEST
import app.taallam.mobile.resources.ticket_kind_SUGGESTION
import app.taallam.mobile.resources.ticket_new
import app.taallam.mobile.resources.ticket_overdue
import app.taallam.mobile.resources.ticket_rate
import app.taallam.mobile.resources.ticket_reopen
import app.taallam.mobile.resources.ticket_status_CLOSED
import app.taallam.mobile.resources.ticket_status_IN_PROGRESS
import app.taallam.mobile.resources.ticket_status_OPEN
import app.taallam.mobile.resources.ticket_status_RESOLVED
import app.taallam.mobile.resources.ticket_status_WAITING
import app.taallam.mobile.resources.ticket_subject
import app.taallam.mobile.resources.ticket_submit
import app.taallam.mobile.resources.tickets_none
import app.taallam.mobile.resources.tickets_title
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource

/** Complaints, suggestions and requests (R10.3): raise one, follow its status and SLA, comment, rate the resolution. */
@Composable
fun TicketsScreen(store: TicketsStore, me: String?, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(TicketsIntent.Load) }
    var creating by remember { mutableStateOf(false) }
    val open = state.open
    LaunchedEffect(open?.id) { if (open != null) creating = false }
    ScreenColumn(open?.number ?: stringResource(Res.string.tickets_title), onBack = {
        when {
            open != null -> store.dispatch(TicketsIntent.Close)
            creating -> creating = false
            else -> onBack()
        }
    }) {
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        when {
            open != null -> {
                Text(open.subject, style = MaterialTheme.typography.titleMedium)
                Text(open.body)
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    AssistChip(onClick = {}, label = { Text(stringResource(statusText(open.status))) })
                    AssistChip(onClick = {}, label = { Text(stringResource(kindText(open.kind))) })
                    if (open.overdue) AssistChip(onClick = {}, label = { Text(stringResource(Res.string.ticket_overdue)) })
                }
                Text(stringResource(Res.string.ticket_due, schoolTime(open.slaDueAt, timeZone)), style = MaterialTheme.typography.bodySmall)
                open.assigneeName?.let { Text(stringResource(Res.string.ticket_assignee, it), style = MaterialTheme.typography.bodySmall) }
                open.satisfaction?.let { Text("★".repeat(it)) }
                if (open.raisedBy == me && open.status == "RESOLVED") {
                    Text(stringResource(Res.string.ticket_rate))
                    FlowRow(horizontalArrangement = Arrangement.spacedBy(4.dp)) {
                        (1..5).forEach { n -> OutlinedButton(onClick = { store.dispatch(TicketsIntent.Rate(n)) }, enabled = !state.busy) { Text("★".repeat(n)) } }
                    }
                    TextButton(onClick = { store.dispatch(TicketsIntent.Reopen) }, enabled = !state.busy) { Text(stringResource(Res.string.ticket_reopen)) }
                }
                Text(stringResource(Res.string.ticket_comments), style = MaterialTheme.typography.titleSmall)
                open.comments.orEmpty().forEach { c ->
                    Card(Modifier.fillMaxWidth()) {
                        Column(Modifier.padding(12.dp)) {
                            Text(c.authorName.orEmpty(), style = MaterialTheme.typography.labelMedium)
                            Text(c.body)
                            Text(schoolTime(c.createdAt, timeZone), style = MaterialTheme.typography.labelSmall)
                        }
                    }
                }
                if (open.status != "CLOSED") {
                    var comment by remember(open.id) { mutableStateOf("") }
                    OutlinedTextField(value = comment, onValueChange = { comment = it.take(5000) }, label = { Text(stringResource(Res.string.ticket_add_comment)) }, minLines = 2, modifier = Modifier.fillMaxWidth())
                    Button(onClick = { store.dispatch(TicketsIntent.Comment(comment)); comment = "" }, enabled = comment.isNotBlank() && !state.busy) { Text(stringResource(Res.string.ticket_add_comment)) }
                }
            }
            creating -> {
                var kind by remember { mutableStateOf("COMPLAINT") }
                var subject by remember { mutableStateOf("") }
                var body by remember { mutableStateOf("") }
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    listOf("COMPLAINT", "SUGGESTION", "REQUEST").forEach { k -> FilterChip(selected = kind == k, onClick = { kind = k }, label = { Text(stringResource(kindText(k))) }) }
                }
                OutlinedTextField(value = subject, onValueChange = { subject = it.take(200) }, singleLine = true, label = { Text(stringResource(Res.string.ticket_subject)) }, modifier = Modifier.fillMaxWidth())
                OutlinedTextField(value = body, onValueChange = { body = it.take(5000) }, minLines = 4, label = { Text(stringResource(Res.string.ticket_body)) }, modifier = Modifier.fillMaxWidth())
                Button(onClick = { store.dispatch(TicketsIntent.Create(kind, subject, body)) }, enabled = !state.busy && subject.isNotBlank() && body.isNotBlank(), modifier = Modifier.fillMaxWidth()) {
                    Text(stringResource(Res.string.ticket_submit))
                }
            }
            else -> {
                Button(onClick = { creating = true }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.ticket_new)) }
                if (state.loading && state.items.isEmpty()) Text(stringResource(Res.string.loading))
                else if (state.items.isEmpty()) Text(stringResource(Res.string.tickets_none))
                state.items.forEach { t ->
                    Card(Modifier.fillMaxWidth().clickable(role = Role.Button) { store.dispatch(TicketsIntent.Open(t.id)) }) {
                        Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                            Text("${t.number} — ${t.subject}", style = MaterialTheme.typography.titleSmall)
                            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                AssistChip(onClick = {}, label = { Text(stringResource(statusText(t.status))) })
                                if (t.overdue) AssistChip(onClick = {}, label = { Text(stringResource(Res.string.ticket_overdue)) })
                            }
                        }
                    }
                }
            }
        }
    }
}

private fun statusText(s: String): StringResource = when (s) {
    "IN_PROGRESS" -> Res.string.ticket_status_IN_PROGRESS
    "WAITING" -> Res.string.ticket_status_WAITING
    "RESOLVED" -> Res.string.ticket_status_RESOLVED
    "CLOSED" -> Res.string.ticket_status_CLOSED
    else -> Res.string.ticket_status_OPEN
}

private fun kindText(k: String): StringResource = when (k) {
    "SUGGESTION" -> Res.string.ticket_kind_SUGGESTION
    "REQUEST" -> Res.string.ticket_kind_REQUEST
    else -> Res.string.ticket_kind_COMPLAINT
}
