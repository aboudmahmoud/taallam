package app.taallam.mobile.ui

import androidx.compose.foundation.Image
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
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
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.feature.classes.ClassesIntent
import app.taallam.mobile.feature.classes.ClassesStore
import app.taallam.mobile.feature.people.StudentsIntent
import app.taallam.mobile.feature.people.StudentsStore
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.back
import app.taallam.mobile.resources.birth_date
import app.taallam.mobile.resources.card_hint
import app.taallam.mobile.resources.class_label
import app.taallam.mobile.resources.guardians
import app.taallam.mobile.resources.id_card
import app.taallam.mobile.resources.medical_alert
import app.taallam.mobile.resources.national_id
import app.taallam.mobile.resources.no_class
import app.taallam.mobile.resources.no_classes
import app.taallam.mobile.resources.no_students
import app.taallam.mobile.resources.roster
import app.taallam.mobile.resources.search
import app.taallam.mobile.resources.show_card
import app.taallam.mobile.resources.siblings
import app.taallam.mobile.resources.student_code
import org.jetbrains.compose.resources.decodeToImageBitmap
import org.jetbrains.compose.resources.stringResource

private val Ltr = TextStyle(textDirection = TextDirection.Ltr)

@Composable
private fun Page(content: @Composable () -> Unit) {
    Column(
        Modifier.widthIn(max = 720.dp).fillMaxWidth().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) { content() }
}

@Composable
private fun ErrorLine(code: String?) {
    code?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
}

/** Students list → profile → digital ID card. [searchable] is off for parents and students, who see only their own. */
@Composable
fun StudentsScreen(store: StudentsStore, title: String, searchable: Boolean, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    val lng = Locale.current.language
    LaunchedEffect(store) { store.dispatch(StudentsIntent.Load) }
    val selected = state.selected

    Page {
        TextButton(onClick = { if (selected != null || state.loadingDetail) store.dispatch(StudentsIntent.Close) else onBack() }) {
            Text(stringResource(Res.string.back))
        }
        if (selected == null && !state.loadingDetail) {
            Text(title, style = MaterialTheme.typography.headlineSmall)
            if (searchable) {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    OutlinedTextField(
                        value = state.query, onValueChange = { store.dispatch(StudentsIntent.QueryChanged(it)) }, singleLine = true,
                        label = { Text(stringResource(Res.string.search)) }, modifier = Modifier.weight(1f),
                    )
                    Button(onClick = { store.dispatch(StudentsIntent.Search) }) { Text(stringResource(Res.string.search)) }
                }
            }
            ErrorLine(state.error)
            if (state.loading) CircularProgressIndicator()
            else if (state.students.isEmpty()) Text(stringResource(Res.string.no_students))
            StudentList(state.students, lng) { store.dispatch(StudentsIntent.Open(it)) }
            return@Page
        }
        ErrorLine(state.error)
        if (selected == null) {
            CircularProgressIndicator()
            return@Page
        }
        Text(selected.fullName.resolve(lng), style = MaterialTheme.typography.headlineSmall)
        Card(Modifier.fillMaxWidth()) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                Fact(stringResource(Res.string.student_code), selected.studentCode ?: "—", ltr = true)
                Fact(stringResource(Res.string.birth_date), selected.birthDate ?: "—", ltr = true)
                Fact(stringResource(Res.string.national_id), selected.nationalIdMasked ?: "—", ltr = true)
                // The class name comes from the list row; a sibling opened from here may not be in that list.
                state.students.firstOrNull { it.id == selected.id }?.let { row ->
                    Fact(stringResource(Res.string.class_label), row.className?.resolve(lng) ?: stringResource(Res.string.no_class))
                }
            }
        }
        if (selected.guardians.isNotEmpty()) {
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                    Text(stringResource(Res.string.guardians), style = MaterialTheme.typography.titleSmall)
                    selected.guardians.forEach { g ->
                        Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
                            Text(g.guardian?.fullName?.resolve(lng) ?: "—")
                            Text(g.guardian?.phone ?: "", style = Ltr)
                        }
                    }
                }
            }
        }
        if (selected.siblings.isNotEmpty()) {
            Text(stringResource(Res.string.siblings), style = MaterialTheme.typography.titleSmall)
            StudentList(selected.siblings, lng) { store.dispatch(StudentsIntent.Open(it)) }
        }
        Card(Modifier.fillMaxWidth()) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Text(stringResource(Res.string.id_card), style = MaterialTheme.typography.titleSmall)
                val card = state.card
                if (card == null) {
                    Button(onClick = { store.dispatch(StudentsIntent.ShowCard) }, enabled = !state.loadingDetail) { Text(stringResource(Res.string.show_card)) }
                } else {
                    val bitmap = remember(card) { card.decodeToImageBitmap() }
                    Image(bitmap, contentDescription = stringResource(Res.string.id_card), contentScale = ContentScale.FillWidth, modifier = Modifier.fillMaxWidth())
                    Text(stringResource(Res.string.card_hint), style = MaterialTheme.typography.bodySmall)
                }
                if (state.loadingDetail) CircularProgressIndicator()
            }
        }
    }
}

@Composable
private fun Fact(label: String, value: String, ltr: Boolean = false) {
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween) {
        Text(label, style = MaterialTheme.typography.bodySmall)
        Text(value, style = if (ltr) Ltr else TextStyle.Default)
    }
}

@Composable
private fun StudentList(students: List<StudentSummary>, lng: String, onOpen: (String) -> Unit) {
    Card(Modifier.fillMaxWidth()) {
        Column {
            students.forEachIndexed { i, s ->
                if (i > 0) HorizontalDivider()
                Row(
                    Modifier.fillMaxWidth().clickable { onOpen(s.id) }.padding(horizontal = 16.dp, vertical = 12.dp),
                    horizontalArrangement = Arrangement.SpaceBetween, verticalAlignment = Alignment.CenterVertically,
                ) {
                    Column(Modifier.weight(1f)) {
                        Text(s.fullName.resolve(lng))
                        Text(s.className?.resolve(lng) ?: stringResource(Res.string.no_class), style = MaterialTheme.typography.bodySmall)
                    }
                    if (s.hasMedicalAlert) Text("⚕", color = MaterialTheme.colorScheme.error, modifier = Modifier.padding(start = 8.dp))
                    s.studentCode?.let { Text(it, style = Ltr.merge(MaterialTheme.typography.bodySmall), modifier = Modifier.padding(start = 8.dp)) }
                }
            }
        }
    }
}

/** A teacher's current classes; tapping one shows its roster (medical alerts flagged for the teacher). */
@Composable
fun ClassesScreen(store: ClassesStore, title: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    val lng = Locale.current.language
    LaunchedEffect(store) { store.dispatch(ClassesIntent.Load) }
    val open = state.open
    Page {
        TextButton(onClick = { if (open != null) store.dispatch(ClassesIntent.Back) else onBack() }) { Text(stringResource(Res.string.back)) }
        ErrorLine(state.error)
        if (open == null) {
            Text(title, style = MaterialTheme.typography.headlineSmall)
            if (state.loading) CircularProgressIndicator()
            else if (state.assignments.isEmpty()) Text(stringResource(Res.string.no_classes))
            Card(Modifier.fillMaxWidth()) {
                Column {
                    state.assignments.forEachIndexed { i, a ->
                        if (i > 0) HorizontalDivider()
                        Column(Modifier.fillMaxWidth().clickable { store.dispatch(ClassesIntent.OpenRoster(a)) }.padding(16.dp)) {
                            Text(a.className?.resolve(lng) ?: "—", style = MaterialTheme.typography.titleSmall)
                            Text(a.subjectName?.resolve(lng) ?: "", style = MaterialTheme.typography.bodySmall)
                        }
                    }
                }
            }
        } else {
            Text("${open.className?.resolve(lng) ?: ""} · ${open.subjectName?.resolve(lng) ?: ""}", style = MaterialTheme.typography.headlineSmall)
            Text(stringResource(Res.string.roster), style = MaterialTheme.typography.titleSmall)
            if (state.loading) CircularProgressIndicator()
            else if (state.roster.isEmpty()) Text(stringResource(Res.string.no_students))
            else {
                if (state.roster.any { it.hasMedicalAlert }) Text("⚕ ${stringResource(Res.string.medical_alert)}", color = MaterialTheme.colorScheme.error)
                StudentList(state.roster, lng) { }
            }
        }
    }
}
