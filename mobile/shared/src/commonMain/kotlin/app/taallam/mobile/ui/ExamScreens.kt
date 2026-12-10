package app.taallam.mobile.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.toggleable
import androidx.compose.material3.AssistChip
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.Checkbox
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.RadioButton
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
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.PaperQuestion
import app.taallam.mobile.feature.exams.ExamIntent
import app.taallam.mobile.feature.exams.ExamPhase
import app.taallam.mobile.feature.exams.ExamStore
import app.taallam.mobile.feature.exams.ResultsIntent
import app.taallam.mobile.feature.exams.ResultsStore
import app.taallam.mobile.feature.exams.answered
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.appeal_awaiting_payment
import app.taallam.mobile.resources.appeal_file
import app.taallam.mobile.resources.appeal_filed
import app.taallam.mobile.resources.appeal_reason
import app.taallam.mobile.resources.appeal_send
import app.taallam.mobile.resources.appeal_withdraw
import app.taallam.mobile.resources.appeals_title
import app.taallam.mobile.resources.attempt_AUTO_SUBMITTED
import app.taallam.mobile.resources.attempt_GRADED
import app.taallam.mobile.resources.attempt_IN_PROGRESS
import app.taallam.mobile.resources.attempt_NOT_STARTED
import app.taallam.mobile.resources.attempt_SUBMITTED
import app.taallam.mobile.resources.cancel
import app.taallam.mobile.resources.class_average
import app.taallam.mobile.resources.exam_answer
import app.taallam.mobile.resources.exam_blank
import app.taallam.mobile.resources.exam_confirm_submit
import app.taallam.mobile.resources.exam_false
import app.taallam.mobile.resources.exam_finish
import app.taallam.mobile.resources.exam_marks
import app.taallam.mobile.resources.exam_minutes
import app.taallam.mobile.resources.exam_next
import app.taallam.mobile.resources.exam_number
import app.taallam.mobile.resources.exam_offline
import app.taallam.mobile.resources.exam_previous
import app.taallam.mobile.resources.exam_question_of
import app.taallam.mobile.resources.exam_resume
import app.taallam.mobile.resources.exam_saved
import app.taallam.mobile.resources.exam_saving
import app.taallam.mobile.resources.exam_score
import app.taallam.mobile.resources.exam_start
import app.taallam.mobile.resources.exam_submit
import app.taallam.mobile.resources.exam_time_left
import app.taallam.mobile.resources.exam_true
import app.taallam.mobile.resources.exams_none
import app.taallam.mobile.resources.exams_title
import app.taallam.mobile.resources.loading
import app.taallam.mobile.resources.move_down
import app.taallam.mobile.resources.move_up
import app.taallam.mobile.resources.period_EXAM
import app.taallam.mobile.resources.period_MONTH
import app.taallam.mobile.resources.period_TERM
import app.taallam.mobile.resources.period_YEAR
import app.taallam.mobile.resources.rank_of
import app.taallam.mobile.resources.result_failed
import app.taallam.mobile.resources.result_passed
import app.taallam.mobile.resources.results_none
import app.taallam.mobile.resources.results_title
import app.taallam.mobile.resources.appeal_status_ACCEPTED
import app.taallam.mobile.resources.appeal_status_AWAITING_PAYMENT
import app.taallam.mobile.resources.appeal_status_REJECTED
import app.taallam.mobile.resources.appeal_status_REMARKED
import app.taallam.mobile.resources.appeal_status_SUBMITTED
import app.taallam.mobile.resources.appeal_status_UNDER_REVIEW
import app.taallam.mobile.resources.appeal_status_WITHDRAWN
import app.taallam.mobile.resources.exam_paper_download
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource
import kotlin.time.Clock
import kotlin.time.Instant

internal fun attemptText(status: String?): StringResource = when (status) {
    "IN_PROGRESS" -> Res.string.attempt_IN_PROGRESS
    "SUBMITTED" -> Res.string.attempt_SUBMITTED
    "AUTO_SUBMITTED" -> Res.string.attempt_AUTO_SUBMITTED
    "GRADED" -> Res.string.attempt_GRADED
    else -> Res.string.attempt_NOT_STARTED
}

private fun appealText(status: String): StringResource = when (status) {
    "AWAITING_PAYMENT" -> Res.string.appeal_status_AWAITING_PAYMENT
    "UNDER_REVIEW" -> Res.string.appeal_status_UNDER_REVIEW
    "REMARKED" -> Res.string.appeal_status_REMARKED
    "ACCEPTED" -> Res.string.appeal_status_ACCEPTED
    "REJECTED" -> Res.string.appeal_status_REJECTED
    "WITHDRAWN" -> Res.string.appeal_status_WITHDRAWN
    else -> Res.string.appeal_status_SUBMITTED
}

private fun periodText(kind: String): StringResource = when (kind) {
    "EXAM" -> Res.string.period_EXAM
    "TERM" -> Res.string.period_TERM
    "YEAR" -> Res.string.period_YEAR
    else -> Res.string.period_MONTH
}

private fun num(v: Double): String = if (v == v.toLong().toDouble()) v.toLong().toString() else ((v * 100).toLong() / 100.0).toString()

/** Online exams for a student: the list, then the player (M14). */
@Composable
fun ExamsScreen(store: ExamStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(ExamIntent.Load) }
    val language = Locale.current.language
    val paper = state.paper
    ScreenColumn(paper?.title?.resolve(language) ?: stringResource(Res.string.exams_title), onBack = { if (state.phase == ExamPhase.LIST) onBack() else store.dispatch(ExamIntent.Back) }) {
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        when (state.phase) {
            ExamPhase.LIST -> {
                if (state.loading && state.sittings.isEmpty()) Text(stringResource(Res.string.loading))
                else if (state.sittings.isEmpty()) Text(stringResource(Res.string.exams_none))
                val now = Clock.System.now()
                state.sittings.forEach { s ->
                    val open = Instant.parse(s.windowStart) <= now && now < Instant.parse(s.windowEnd)
                    Card(Modifier.fillMaxWidth()) {
                        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
                            Text(s.title?.resolve(language).orEmpty(), style = MaterialTheme.typography.titleSmall)
                            Text("${schoolTime(s.windowStart, timeZone)} – ${schoolTime(s.windowEnd, timeZone)}", style = MaterialTheme.typography.bodySmall)
                            Text(stringResource(Res.string.exam_minutes, s.durationMinutes ?: 0), style = MaterialTheme.typography.bodySmall)
                            AssistChip(onClick = {}, label = { Text(stringResource(attemptText(s.myAttemptStatus))) })
                            when {
                                s.myAttemptStatus == "IN_PROGRESS" && s.myAttemptId != null ->
                                    Button(onClick = { store.dispatch(ExamIntent.Resume(s.myAttemptId)) }) { Text(stringResource(Res.string.exam_resume)) }
                                (s.myAttemptStatus == null || s.myAttemptStatus == "NOT_STARTED") && open ->
                                    Button(onClick = { store.dispatch(ExamIntent.Start(s.id)) }) { Text(stringResource(Res.string.exam_start)) }
                                s.myAttemptId != null ->
                                    OutlinedButton(onClick = { store.dispatch(ExamIntent.Resume(s.myAttemptId)) }) { Text(stringResource(attemptText(s.myAttemptStatus))) }
                            }
                        }
                    }
                }
            }
            ExamPhase.LOADING -> Text(stringResource(Res.string.loading))
            ExamPhase.DONE -> {
                Text(stringResource(attemptText(state.doneStatus)), style = MaterialTheme.typography.titleMedium)
                paper?.score?.let { Text(stringResource(Res.string.exam_score, num(it), num(paper.maxScore))) }
            }
            ExamPhase.TAKING -> Player(store)
        }
    }
}

@Composable
private fun Player(store: ExamStore) {
    val state by store.state.collectAsState()
    val language = Locale.current.language
    val questions = state.questions
    val q = questions.getOrNull(state.index) ?: return
    val low = state.remainingMs < 5 * 60_000
    Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.SpaceBetween, verticalAlignment = Alignment.CenterVertically) {
        val timeLeft = stringResource(Res.string.exam_time_left)
        Text(ExamStore.clock(state.remainingMs), style = MaterialTheme.typography.titleLarge,
            color = if (low) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.onSurface, modifier = Modifier.semantics { contentDescription = timeLeft })
        Text(
            when {
                state.offline -> stringResource(Res.string.exam_offline, state.unsent)
                state.unsent > 0 -> stringResource(Res.string.exam_saving)
                else -> stringResource(Res.string.exam_saved)
            },
            style = MaterialTheme.typography.bodySmall,
            color = if (state.offline) MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.onSurfaceVariant,
        )
    }
    FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
        questions.forEachIndexed { i, x ->
            FilterChip(selected = i == state.index || answered(state.answers[x.examQuestionId]), onClick = { store.dispatch(ExamIntent.Go(i)) }, label = { Text(x.number.toString()) })
        }
    }
    Text(stringResource(Res.string.exam_question_of, q.number, questions.size) + " · " + stringResource(Res.string.exam_marks, num(q.marks)), style = MaterialTheme.typography.bodySmall)
    RichDocView(q.stem, emptyMap(), Modifier.fillMaxWidth())
    AnswerInput(q, state.answers[q.examQuestionId], language) { store.dispatch(ExamIntent.Answer(q.examQuestionId, it)) }
    Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        OutlinedButton(onClick = { store.dispatch(ExamIntent.Go(state.index - 1)) }, enabled = state.index > 0) { Text(stringResource(Res.string.exam_previous)) }
        if (state.index < questions.size - 1) Button(onClick = { store.dispatch(ExamIntent.Go(state.index + 1)) }) { Text(stringResource(Res.string.exam_next)) }
        else Button(onClick = { store.dispatch(ExamIntent.AskSubmit) }) { Text(stringResource(Res.string.exam_finish)) }
    }
    if (state.confirming) {
        Card(Modifier.fillMaxWidth()) {
            Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                Text(stringResource(Res.string.exam_confirm_submit, state.answeredCount, questions.size))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(onClick = { store.dispatch(ExamIntent.Submit) }) { Text(stringResource(Res.string.exam_submit)) }
                    TextButton(onClick = { store.dispatch(ExamIntent.CancelSubmit) }) { Text(stringResource(Res.string.cancel)) }
                }
            }
        }
    }
}

private val letters = listOf("أ", "ب", "ج", "د", "هـ", "و", "ز", "ح")
private fun letter(i: Int, language: String) = if (language == "ar") letters.getOrElse(i) { (i + 1).toString() } else ('A' + i).toString()

@Composable
private fun AnswerInput(q: PaperQuestion, value: kotlinx.serialization.json.JsonObject?, language: String, onChange: (kotlinx.serialization.json.JsonObject) -> Unit) {
    when (q.type) {
        "SINGLE_CHOICE", "MULTIPLE_CHOICE" -> {
            val chosen = ExamStore.keys(value)
            val multi = q.type == "MULTIPLE_CHOICE"
            q.options.forEachIndexed { i, o ->
                val on = o.key in chosen
                val pick = { onChange(ExamStore.choice(if (multi) (if (on) chosen - o.key else chosen + o.key) else listOf(o.key))) }
                Row(
                    Modifier.fillMaxWidth().then(if (multi) Modifier.toggleable(on, role = Role.Checkbox) { pick() } else Modifier.selectable(on, role = Role.RadioButton) { pick() }),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    if (multi) Checkbox(on, onCheckedChange = null) else RadioButton(on, onClick = null)
                    Text(letter(i, language) + "  ")
                    RichDocView(o.body, emptyMap(), Modifier.weight(1f))
                }
            }
        }
        "TRUE_FALSE" -> listOf(true, false).forEach { v ->
            val on = (value?.get("value") as? kotlinx.serialization.json.JsonPrimitive)?.content == v.toString()
            Row(Modifier.fillMaxWidth().selectable(on, role = Role.RadioButton) { onChange(ExamStore.bool(v)) }, verticalAlignment = Alignment.CenterVertically) {
                RadioButton(on, onClick = null)
                Text(stringResource(if (v) Res.string.exam_true else Res.string.exam_false))
            }
        }
        "FILL_BLANK" -> {
            val current = (value?.get("blanks") as? kotlinx.serialization.json.JsonArray)?.map { (it as kotlinx.serialization.json.JsonPrimitive).content }.orEmpty()
            repeat(q.blanks ?: 1) { i ->
                OutlinedTextField(current.getOrElse(i) { "" }, { t -> onChange(ExamStore.blanks(List(q.blanks ?: 1) { j -> if (j == i) t else current.getOrElse(j) { "" } })) },
                    label = { Text(stringResource(Res.string.exam_blank, i + 1)) }, modifier = Modifier.fillMaxWidth(), singleLine = true)
            }
        }
        "MATCHING" -> {
            val pairs = (value?.get("pairs") as? kotlinx.serialization.json.JsonObject)?.mapValues { (it.value as kotlinx.serialization.json.JsonPrimitive).content.toInt() }.orEmpty()
            q.options.forEach { o ->
                RichDocView(o.body, emptyMap(), Modifier.fillMaxWidth())
                FlowRow(horizontalArrangement = Arrangement.spacedBy(6.dp)) {
                    q.matchingRight.forEachIndexed { r, text ->
                        FilterChip(selected = pairs[o.key] == r, onClick = { onChange(ExamStore.pairs(pairs + (o.key to r))) }, label = { Text("${letter(r, language)}. $text") })
                    }
                }
            }
        }
        "ORDERING" -> {
            val order = (value?.get("order") as? kotlinx.serialization.json.JsonArray)?.map { (it as kotlinx.serialization.json.JsonPrimitive).content.toInt() } ?: q.options.indices.toList()
            order.forEachIndexed { pos, printed ->
                Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
                    RichDocView(q.options.getOrNull(printed)?.body, emptyMap(), Modifier.weight(1f))
                    TextButton(onClick = { onChange(ExamStore.order(order.toMutableList().apply { add(pos - 1, removeAt(pos)) })) }, enabled = pos > 0) { Text(stringResource(Res.string.move_up)) }
                    TextButton(onClick = { onChange(ExamStore.order(order.toMutableList().apply { add(pos + 1, removeAt(pos)) })) }, enabled = pos < order.size - 1) { Text(stringResource(Res.string.move_down)) }
                }
            }
        }
        "NUMERIC" -> {
            var text by remember(q.examQuestionId) { mutableStateOf((value?.get("number") as? kotlinx.serialization.json.JsonPrimitive)?.content.orEmpty()) }
            OutlinedTextField(text, { t ->
                text = t
                onChange(ExamStore.number(latinNumber(t)))
            }, label = { Text(stringResource(Res.string.exam_number)) }, singleLine = true, keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal), modifier = Modifier.fillMaxWidth())
        }
        else -> OutlinedTextField(
            (value?.get("text") as? kotlinx.serialization.json.JsonPrimitive)?.content.orEmpty(), { onChange(ExamStore.text(it)) },
            label = { Text(stringResource(Res.string.exam_answer)) }, singleLine = q.type == "SHORT_ANSWER", minLines = if (q.type == "ESSAY") 6 else 1, modifier = Modifier.fillMaxWidth(),
        )
    }
}

/** Reads a number typed with Arabic-Indic or Latin digits and an Arabic or Latin decimal point. */
fun latinNumber(text: String): Double? {
    val s = text.trim().map { c -> if (c in '٠'..'٩') '0' + (c - '٠') else if (c == '٫' || c == ',') '.' else c }.joinToString("")
    return s.toDoubleOrNull()
}

/** Published results and appeals for a student or a parent (M16, M18). */
@Composable
fun ResultsScreen(store: ResultsStore, canAppeal: Boolean, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) { store.dispatch(ResultsIntent.Load) }
    val language = Locale.current.language
    val savePdf = rememberPdfSaver()
    LaunchedEffect(state.paper) {
        val pdf = state.paper ?: return@LaunchedEffect
        savePdf?.invoke("exam-result.pdf", pdf)
        store.dispatch(ResultsIntent.PaperOpened)
    }
    ScreenColumn(stringResource(Res.string.results_title), onBack = onBack) {
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.loading && state.results.isEmpty()) Text(stringResource(Res.string.loading))
        else if (state.results.isEmpty()) Text(stringResource(Res.string.results_none))
        state.results.forEach { r ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text("${state.subjects[r.subjectId]?.resolve(language).orEmpty()} · ${stringResource(periodText(r.periodKind))}", style = MaterialTheme.typography.titleSmall)
                    Text(r.percent?.let { "${num(it)}%" } ?: "—", style = MaterialTheme.typography.headlineSmall)
                    r.letter?.let { Text(it) } ?: r.passed?.let { Text(stringResource(if (it) Res.string.result_passed else Res.string.result_failed)) }
                    r.classRank?.let { Text(stringResource(Res.string.rank_of, it, r.classSize), style = MaterialTheme.typography.bodySmall) }
                    r.classAverage?.let { Text(stringResource(Res.string.class_average, num(it) + "%"), style = MaterialTheme.typography.bodySmall) }
                    if (savePdf != null && r.periodKind == "EXAM" && r.periodRef != null) {
                        TextButton(onClick = { store.dispatch(ResultsIntent.Paper(r)) }, enabled = state.fetching == null) {
                            LineIcon(IconPaths.Download, null, Modifier.padding(end = 8.dp), size = 18.dp)
                            Text(stringResource(Res.string.exam_paper_download))
                        }
                    }
                    if (canAppeal && r.periodKind == "EXAM" && r.periodRef != null) {
                        TextButton(onClick = { store.dispatch(ResultsIntent.OpenAppeal(r)) }) { Text(stringResource(Res.string.appeal_file)) }
                    }
                }
            }
            if (state.appealing == r) AppealForm(store)
        }
        if (state.appeals.isNotEmpty()) {
            Text(stringResource(Res.string.appeals_title), style = MaterialTheme.typography.titleMedium)
            state.appeals.forEach { a ->
                Card(Modifier.fillMaxWidth()) {
                    Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                        Text(a.assessmentTitle.resolve(language), style = MaterialTheme.typography.titleSmall)
                        AssistChip(onClick = {}, label = { Text(stringResource(appealText(a.status))) })
                        a.decisionReason?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
                        if (canAppeal && a.status in setOf("SUBMITTED", "AWAITING_PAYMENT", "UNDER_REVIEW")) {
                            TextButton(onClick = { store.dispatch(ResultsIntent.Withdraw(a.id)) }) { Text(stringResource(Res.string.appeal_withdraw)) }
                        }
                    }
                }
            }
        }
    }
}

@Composable
private fun AppealForm(store: ResultsStore) {
    val state by store.state.collectAsState()
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            val filed = state.filed
            if (filed != null) {
                Text(
                    if (filed.status == "AWAITING_PAYMENT") stringResource(Res.string.appeal_awaiting_payment, filed.fee?.let { num(it.amountMinor / 100.0) } ?: "")
                    else stringResource(Res.string.appeal_filed),
                )
                TextButton(onClick = { store.dispatch(ResultsIntent.CloseAppeal) }) { Text(stringResource(Res.string.cancel)) }
            } else {
                OutlinedTextField(state.reason, { store.dispatch(ResultsIntent.Reason(it)) }, label = { Text(stringResource(Res.string.appeal_reason)) }, minLines = 3, modifier = Modifier.fillMaxWidth())
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(onClick = { store.dispatch(ResultsIntent.SendAppeal) }, enabled = !state.sending && state.reason.trim().length >= 10) { Text(stringResource(Res.string.appeal_send)) }
                    TextButton(onClick = { store.dispatch(ResultsIntent.CloseAppeal) }) { Text(stringResource(Res.string.cancel)) }
                }
            }
        }
    }
}
