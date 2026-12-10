package app.taallam.mobile.ui

import androidx.compose.foundation.Image
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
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
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import app.taallam.mobile.feature.nursery.NurseryIntent
import app.taallam.mobile.feature.nursery.NurseryState
import app.taallam.mobile.feature.nursery.NurseryStore
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.entry_activity
import app.taallam.mobile.resources.entry_health
import app.taallam.mobile.resources.entry_incident
import app.taallam.mobile.resources.entry_meal
import app.taallam.mobile.resources.entry_nap
import app.taallam.mobile.resources.entry_toilet
import app.taallam.mobile.resources.mood_calm
import app.taallam.mobile.resources.mood_happy
import app.taallam.mobile.resources.mood_sick
import app.taallam.mobile.resources.mood_tired
import app.taallam.mobile.resources.mood_upset
import app.taallam.mobile.resources.nursery_mood
import app.taallam.mobile.resources.nursery_next
import app.taallam.mobile.resources.nursery_no_report
import app.taallam.mobile.resources.nursery_photo
import app.taallam.mobile.resources.nursery_previous
import app.taallam.mobile.resources.nursery_title
import app.taallam.mobile.resources.pickup_add
import app.taallam.mobile.resources.pickup_cancel
import app.taallam.mobile.resources.pickup_code
import app.taallam.mobile.resources.pickup_code_value
import app.taallam.mobile.resources.pickup_hint
import app.taallam.mobile.resources.pickup_name
import app.taallam.mobile.resources.pickup_phone
import app.taallam.mobile.resources.pickup_remove
import app.taallam.mobile.resources.pickup_remove_yes
import app.taallam.mobile.resources.pickup_title
import app.taallam.mobile.resources.pickup_until
import kotlinx.datetime.isoDayNumber
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.decodeToImageBitmap
import org.jetbrains.compose.resources.stringResource

private fun moodText(mood: String): StringResource? = when (mood) {
    "HAPPY" -> Res.string.mood_happy
    "CALM" -> Res.string.mood_calm
    "TIRED" -> Res.string.mood_tired
    "UPSET" -> Res.string.mood_upset
    "SICK" -> Res.string.mood_sick
    else -> null
}

private fun entryKind(kind: String): StringResource? = when (kind) {
    "MEAL" -> Res.string.entry_meal
    "NAP" -> Res.string.entry_nap
    "TOILET" -> Res.string.entry_toilet
    "ACTIVITY" -> Res.string.entry_activity
    "HEALTH" -> Res.string.entry_health
    "INCIDENT" -> Res.string.entry_incident
    "PHOTO" -> Res.string.nursery_photo
    else -> null
}

/** The child's day and the pickup list, for guardians (M31). */
@Composable
fun NurseryScreen(store: NurseryStore, canManage: Boolean, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    val lng = Locale.current.language
    LaunchedEffect(store) { store.dispatch(NurseryIntent.Load) }

    ScreenColumn(stringResource(Res.string.nursery_title), onBack) {
        if (state.children.size > 1) {
            Row(Modifier.horizontalScroll(rememberScrollState()), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                state.children.forEach { c -> FilterChip(selected = c.id == state.childId, onClick = { store.dispatch(NurseryIntent.SelectChild(c.id)) }, label = { Text(c.fullName.resolve(lng)) }) }
            }
        }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.SpaceBetween) {
            TextButton(onClick = { store.dispatch(NurseryIntent.MoveDay(-1)) }) { Text(stringResource(Res.string.nursery_previous)) }
            Text("${stringResource(dayText(state.day.dayOfWeek.isoDayNumber))} ${state.day}")
            TextButton(onClick = { store.dispatch(NurseryIntent.MoveDay(1)) }, enabled = state.day < state.today) { Text(stringResource(Res.string.nursery_next)) }
        }
        if (state.busy) CircularProgressIndicator()
        Day(state)
        if (state.childId != null) People(state, store, canManage)
    }
}

@Composable
private fun Day(state: NurseryState) {
    val report = state.report
    if (report == null) {
        if (!state.busy) Text(stringResource(Res.string.nursery_no_report))
        return
    }
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            report.mood?.let(::moodText)?.let { Text(stringResource(Res.string.nursery_mood, stringResource(it)), style = MaterialTheme.typography.titleMedium) }
            report.entries.forEach { e ->
                Text(listOfNotNull(e.at, entryKind(e.kind)?.let { stringResource(it) }, e.text.ifBlank { null }).joinToString(" · "))
                e.photoFileId?.let { state.photos[it] }?.let { bytes ->
                    val bitmap = remember(bytes) { runCatching { bytes.decodeToImageBitmap() }.getOrNull() }
                    if (bitmap != null) Image(bitmap, contentDescription = stringResource(Res.string.nursery_photo), modifier = Modifier.fillMaxWidth())
                }
            }
            report.notes?.let { Text(it) }
        }
    }
}

@Composable
private fun People(state: NurseryState, store: NurseryStore, canManage: Boolean) {
    val ltr = TextStyle(textDirection = TextDirection.Ltr)
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(stringResource(Res.string.pickup_title), style = MaterialTheme.typography.titleMedium)
            Text(stringResource(Res.string.pickup_hint), style = MaterialTheme.typography.bodySmall)
            state.people.forEach { p ->
                val id = p.id ?: return@forEach
                Column(Modifier.fillMaxWidth()) {
                    Text(listOfNotNull(p.fullName, p.validTo?.let { stringResource(Res.string.pickup_until, it) }).joinToString(" · "))
                    Text(p.phone, style = ltr)
                    state.code?.takeIf { it.first == id }?.let { Text(stringResource(Res.string.pickup_code_value, it.second), style = MaterialTheme.typography.titleMedium) }
                    if (state.removing == id) {
                        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                            Button(onClick = { store.dispatch(NurseryIntent.ConfirmRemove) }, enabled = !state.busy) { Text(stringResource(Res.string.pickup_remove_yes)) }
                            OutlinedButton(onClick = { store.dispatch(NurseryIntent.AskRemove(null)) }) { Text(stringResource(Res.string.pickup_cancel)) }
                        }
                    } else {
                        Row {
                            TextButton(onClick = { store.dispatch(NurseryIntent.AskCode(id)) }, enabled = !state.busy) { Text(stringResource(Res.string.pickup_code)) }
                            if (canManage && p.source == "ADDED") TextButton(onClick = { store.dispatch(NurseryIntent.AskRemove(id)) }) { Text(stringResource(Res.string.pickup_remove)) }
                        }
                    }
                }
            }
            if (canManage) {
                OutlinedTextField(value = state.newName, onValueChange = { store.dispatch(NurseryIntent.NameChanged(it)) }, singleLine = true, label = { Text(stringResource(Res.string.pickup_name)) }, modifier = Modifier.fillMaxWidth())
                OutlinedTextField(
                    value = state.newPhone, onValueChange = { store.dispatch(NurseryIntent.PhoneChanged(it)) }, singleLine = true, label = { Text(stringResource(Res.string.pickup_phone)) }, textStyle = ltr,
                    keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Phone), modifier = Modifier.fillMaxWidth(),
                )
                Button(onClick = { store.dispatch(NurseryIntent.AddPerson) }, enabled = !state.busy && state.newName.isNotBlank() && state.newPhone.isNotBlank(), modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.pickup_add)) }
            }
        }
    }
}
