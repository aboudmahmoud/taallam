package app.taallam.mobile.ui

import androidx.compose.foundation.Image
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CardDefaults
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
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.ChatMessage
import app.taallam.mobile.feature.chat.ChatIntent
import app.taallam.mobile.feature.chat.ChatLine
import app.taallam.mobile.feature.chat.ChatLines
import app.taallam.mobile.feature.chat.ChatStore
import app.taallam.mobile.feature.chat.LineState
import app.taallam.mobile.feature.chat.LiveStatus
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.cancel
import app.taallam.mobile.resources.chat_camera
import app.taallam.mobile.resources.chat_connecting
import app.taallam.mobile.resources.chat_delete
import app.taallam.mobile.resources.chat_deleted
import app.taallam.mobile.resources.chat_failed
import app.taallam.mobile.resources.chat_fetch
import app.taallam.mobile.resources.chat_file
import app.taallam.mobile.resources.chat_find
import app.taallam.mobile.resources.chat_kind_ANNOUNCEMENT
import app.taallam.mobile.resources.chat_kind_CLASS
import app.taallam.mobile.resources.chat_kind_DIRECT
import app.taallam.mobile.resources.chat_kind_GROUP
import app.taallam.mobile.resources.chat_kind_PARENTS
import app.taallam.mobile.resources.chat_kind_STAFF
import app.taallam.mobile.resources.chat_kind_SUBJECT
import app.taallam.mobile.resources.chat_live
import app.taallam.mobile.resources.chat_new
import app.taallam.mobile.resources.chat_no_contacts
import app.taallam.mobile.resources.chat_none
import app.taallam.mobile.resources.chat_observer_only
import app.taallam.mobile.resources.chat_observing
import app.taallam.mobile.resources.chat_offline
import app.taallam.mobile.resources.chat_photo
import app.taallam.mobile.resources.chat_play
import app.taallam.mobile.resources.chat_read_only
import app.taallam.mobile.resources.chat_record
import app.taallam.mobile.resources.chat_record_stop
import app.taallam.mobile.resources.chat_report
import app.taallam.mobile.resources.chat_reported
import app.taallam.mobile.resources.chat_retry
import app.taallam.mobile.resources.chat_seen
import app.taallam.mobile.resources.chat_send
import app.taallam.mobile.resources.chat_sending
import app.taallam.mobile.resources.chat_sent
import app.taallam.mobile.resources.chat_stop
import app.taallam.mobile.resources.chat_supervised
import app.taallam.mobile.resources.chat_title
import app.taallam.mobile.resources.chat_typing
import app.taallam.mobile.resources.chat_voice
import app.taallam.mobile.resources.chat_write
import app.taallam.mobile.resources.loading
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.decodeToImageBitmap
import org.jetbrains.compose.resources.stringResource

/** Chat on the phone (R10.1): my conversations, live messages, photos and voice notes, receipts, and new direct chats. */
@Composable
fun ChatScreen(store: ChatStore, me: String?, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(ChatIntent.Load) }
    val language = Locale.current.language
    val open = state.open
    val title = when {
        state.contacts != null -> stringResource(Res.string.chat_new)
        open != null -> open.title?.resolve(language) ?: stringResource(kindText(open.kind))
        else -> stringResource(Res.string.chat_title)
    }
    ScreenColumn(title, onBack = { if (open != null || state.contacts != null) store.dispatch(ChatIntent.Close) else onBack() }) {
        Text(stringResource(liveText(state.live)), style = MaterialTheme.typography.bodySmall)
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        when {
            state.contacts != null -> Contacts(state.contacts!!, store)
            open == null -> {
                OutlinedButton(onClick = { store.dispatch(ChatIntent.FindContacts("")) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.chat_new)) }
                if (state.loading && state.conversations.isEmpty()) Text(stringResource(Res.string.loading))
                else if (state.conversations.isEmpty()) Text(stringResource(Res.string.chat_none))
                state.conversations.forEach { c ->
                    Card(Modifier.fillMaxWidth().clickable(role = Role.Button) { store.dispatch(ChatIntent.Open(c.id)) }) {
                        Column(Modifier.padding(12.dp), verticalArrangement = Arrangement.spacedBy(2.dp)) {
                            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                                Text(c.title?.resolve(language) ?: stringResource(kindText(c.kind)), style = MaterialTheme.typography.titleSmall, modifier = Modifier.weight(1f))
                                if (c.unreadCount > 0) AssistChip(onClick = {}, label = { Text(c.unreadCount.toString()) })
                            }
                            val typing = state.typing[c.id]
                            Text(
                                if (typing != null) stringResource(Res.string.chat_typing, typing) else preview(c.lastMessage),
                                style = MaterialTheme.typography.bodySmall, maxLines = 1,
                            )
                        }
                    }
                }
            }
            else -> Conversation(state.lines, open, me, state.typing[open.id], state.files, state.reported, store)
        }
    }
}

@Composable
private fun preview(m: ChatMessage?): String = when {
    m == null -> ""
    m.deleted -> stringResource(Res.string.chat_deleted)
    m.kind == "IMAGE" -> stringResource(Res.string.chat_photo)
    m.kind == "VOICE" -> stringResource(Res.string.chat_voice)
    m.kind == "FILE" -> stringResource(Res.string.chat_file)
    else -> m.body.orEmpty()
}

@Composable
private fun Contacts(contacts: List<app.taallam.mobile.api.ChatContact>, store: ChatStore) {
    var q by remember { mutableStateOf("") }
    OutlinedTextField(
        value = q, onValueChange = { q = it; if (it.length != 1) store.dispatch(ChatIntent.FindContacts(it)) }, singleLine = true,
        label = { Text(stringResource(Res.string.chat_find)) }, modifier = Modifier.fillMaxWidth(),
    )
    if (contacts.isEmpty()) Text(stringResource(Res.string.chat_no_contacts))
    contacts.forEach { p ->
        Card(Modifier.fillMaxWidth().clickable(role = Role.Button, enabled = p.allowedNow) { store.dispatch(ChatIntent.StartDirect(p.userId)) }) {
            Column(Modifier.padding(12.dp)) {
                Text(p.displayName, style = MaterialTheme.typography.titleSmall)
                Text(p.roleKeys.mapNotNull { roleText(it) }.map { stringResource(it) }.joinToString("، "), style = MaterialTheme.typography.bodySmall)
                if (!p.allowedNow) Text(stringResource(errorText(p.reason ?: "chat-policy-denied")), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall)
            }
        }
    }
}

@Composable
private fun Conversation(
    lines: List<ChatLine>, c: app.taallam.mobile.api.Conversation, me: String?, typing: String?, files: Map<String, ByteArray>, reported: Boolean, store: ChatStore,
) {
    var text by remember(c.id) { mutableStateOf("") }
    val picker = rememberAttachmentPicker { f -> if (f.mime.startsWith("image/")) store.dispatch(ChatIntent.SendFile(f, "IMAGE")) }
    val recorder = rememberVoiceRecorder { f, ms -> store.dispatch(ChatIntent.SendFile(f, "VOICE", ms)) }
    val player = rememberVoicePlayer()
    val observer = c.myRole == "OBSERVER"
    val canWrite = !observer && (!c.readOnly || c.myRole == "OWNER" || c.myRole == "ADMIN")
    if (c.supervised) Text(stringResource(if (observer) Res.string.chat_observing else Res.string.chat_supervised), style = MaterialTheme.typography.bodySmall)
    lines.forEach { line ->
        val mine = line.senderId == me
        Row(Modifier.fillMaxWidth(), horizontalArrangement = if (mine) Arrangement.End else Arrangement.Start) {
            Card(
                Modifier.widthIn(max = 320.dp),
                colors = if (mine) CardDefaults.cardColors(containerColor = MaterialTheme.colorScheme.primaryContainer) else CardDefaults.cardColors(),
            ) {
                Column(Modifier.padding(10.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    if (!mine) line.senderName?.let { Text(it, style = MaterialTheme.typography.labelMedium) }
                    when {
                        line.deleted -> Text(stringResource(Res.string.chat_deleted), style = MaterialTheme.typography.bodySmall)
                        line.kind == "IMAGE" -> line.fileIds.firstOrNull()?.let { id ->
                            val bytes = files[id]
                            LaunchedEffect(id) { if (bytes == null) store.dispatch(ChatIntent.LoadFile(id)) }
                            val bitmap = remember(bytes) { bytes?.let { runCatching { it.decodeToImageBitmap() }.getOrNull() } }
                            if (bitmap != null) Image(bitmap, stringResource(Res.string.chat_photo), Modifier.heightIn(max = 240.dp), contentScale = ContentScale.Fit)
                            else Text(stringResource(Res.string.chat_photo))
                        } ?: Text(stringResource(Res.string.chat_photo))
                        line.kind == "VOICE" -> Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            val id = line.fileIds.firstOrNull()
                            Text("🎤 " + (line.durationMs?.let { seconds(it) } ?: ""))
                            if (player.canPlay && id != null) {
                                if (player.playingId == id) TextButton(onClick = { player.stop() }) { Text(stringResource(Res.string.chat_stop)) }
                                else TextButton(onClick = {
                                    val bytes = files[id]
                                    if (bytes != null) player.play(id, bytes) else store.dispatch(ChatIntent.LoadFile(id))
                                }) { Text(stringResource(if (files[id] != null) Res.string.chat_play else Res.string.chat_fetch)) }
                            }
                        }
                        line.kind == "FILE" -> Text(stringResource(Res.string.chat_file))
                        else -> Text(line.body.orEmpty())
                    }
                    Row(horizontalArrangement = Arrangement.spacedBy(6.dp), verticalAlignment = Alignment.CenterVertically) {
                        Text(line.sentAt.replace('T', ' ').substring(11, 16.coerceAtMost(line.sentAt.length)), style = MaterialTheme.typography.labelSmall)
                        if (mine) Text(stringResource(receiptText(line, c, me)), style = MaterialTheme.typography.labelSmall)
                    }
                    if (line.state == LineState.FAILED) {
                        Text(stringResource(errorText(line.error ?: "unknown")), color = MaterialTheme.colorScheme.error, style = MaterialTheme.typography.bodySmall)
                        TextButton(onClick = { store.dispatch(ChatIntent.Retry(line.clientMsgId)) }) { Text(stringResource(Res.string.chat_retry)) }
                    }
                    if (line.seq != null && !line.deleted && line.id != null) {
                        if (mine) TextButton(onClick = { store.dispatch(ChatIntent.Delete(line.id)) }) { Text(stringResource(Res.string.chat_delete)) }
                        else if (!observer) TextButton(onClick = { store.dispatch(ChatIntent.Report(line.id)) }) { Text(stringResource(Res.string.chat_report)) }
                    }
                }
            }
        }
    }
    if (reported) Text(stringResource(Res.string.chat_reported), color = MaterialTheme.colorScheme.primary)
    typing?.let { Text(stringResource(Res.string.chat_typing, it), style = MaterialTheme.typography.bodySmall) }
    if (!canWrite) {
        Text(stringResource(if (observer) Res.string.chat_observer_only else Res.string.chat_read_only), style = MaterialTheme.typography.bodySmall)
        return
    }
    OutlinedTextField(
        value = text, onValueChange = { if (it.length <= 4000) { text = it; store.dispatch(ChatIntent.Typing) } },
        label = { Text(stringResource(Res.string.chat_write)) }, minLines = 1, maxLines = 5, modifier = Modifier.fillMaxWidth(),
    )
    FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        Button(onClick = { store.dispatch(ChatIntent.Send(text)); text = "" }, enabled = text.isNotBlank()) { Text(stringResource(Res.string.chat_send)) }
        if (picker.canPick) OutlinedButton(onClick = { picker.pick() }) { Text(stringResource(Res.string.chat_photo)) }
        if (picker.canCapture) OutlinedButton(onClick = { picker.capture() }) { Text(stringResource(Res.string.chat_camera)) }
        if (recorder.canRecord) {
            if (recorder.recording) {
                Button(onClick = { recorder.stop() }) { Text(stringResource(Res.string.chat_record_stop)) }
                TextButton(onClick = { recorder.cancel() }) { Text(stringResource(Res.string.cancel)) }
            } else OutlinedButton(onClick = { recorder.start() }) { Text(stringResource(Res.string.chat_record)) }
        }
    }
}

private fun seconds(ms: Int): String {
    val s = ms / 1000
    return "${s / 60}:${(s % 60).toString().padStart(2, '0')}"
}

private fun receiptText(line: ChatLine, c: app.taallam.mobile.api.Conversation, me: String?): StringResource = when {
    line.state == LineState.SENDING -> Res.string.chat_sending
    line.state == LineState.FAILED -> Res.string.chat_failed
    c.kind == "DIRECT" && me != null && ChatLines.seen(c, line, me) -> Res.string.chat_seen
    else -> Res.string.chat_sent
}

private fun liveText(s: LiveStatus): StringResource = when (s) {
    LiveStatus.CONNECTED -> Res.string.chat_live
    LiveStatus.CONNECTING -> Res.string.chat_connecting
    LiveStatus.OFFLINE -> Res.string.chat_offline
}

private fun kindText(kind: String): StringResource = when (kind) {
    "DIRECT" -> Res.string.chat_kind_DIRECT
    "CLASS" -> Res.string.chat_kind_CLASS
    "PARENTS" -> Res.string.chat_kind_PARENTS
    "SUBJECT" -> Res.string.chat_kind_SUBJECT
    "STAFF" -> Res.string.chat_kind_STAFF
    "ANNOUNCEMENT" -> Res.string.chat_kind_ANNOUNCEMENT
    else -> Res.string.chat_kind_GROUP
}
