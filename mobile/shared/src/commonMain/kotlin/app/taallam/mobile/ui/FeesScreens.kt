package app.taallam.mobile.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.Checkbox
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
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.Money
import app.taallam.mobile.feature.fees.FeesIntent
import app.taallam.mobile.feature.fees.FeesStore
import app.taallam.mobile.feature.fees.PayOption
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.back
import app.taallam.mobile.resources.fees_balance
import app.taallam.mobile.resources.fees_due_on
import app.taallam.mobile.resources.fees_kiosk_reference
import app.taallam.mobile.resources.fees_next_due
import app.taallam.mobile.resources.fees_no_online
import app.taallam.mobile.resources.fees_nothing_due
import app.taallam.mobile.resources.fees_open_checkout
import app.taallam.mobile.resources.fees_overdue
import app.taallam.mobile.resources.fees_pay
import app.taallam.mobile.resources.fees_paid_refresh
import app.taallam.mobile.resources.fees_pay_with
import app.taallam.mobile.resources.fees_title
import app.taallam.mobile.resources.method_card
import app.taallam.mobile.resources.method_kiosk
import app.taallam.mobile.resources.method_wallet
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.stringResource

private val LtrStyle = TextStyle(textDirection = TextDirection.Ltr)

/** "1,500.00 ج.م" / "EGP 1,500.00": integer formatting only, so no rounding ever reaches the screen. */
@Composable
fun money(m: Money?): String {
    if (m == null) return "—"
    return if (Locale.current.language == "ar" && m.currency == "EGP") "${m.plain()} ج.م" else "${m.currency} ${m.plain()}"
}

fun methodText(method: String): StringResource? = when (method) {
    "CARD" -> Res.string.method_card
    "WALLET" -> Res.string.method_wallet
    "KIOSK" -> Res.string.method_kiosk
    else -> null
}

/** Balance, what is due, and online payment for each child (R21). */
@Composable
fun FeesScreen(store: FeesStore, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    val lng = Locale.current.language
    val uri = LocalUriHandler.current
    LaunchedEffect(store) { store.dispatch(FeesIntent.Load) }

    Column(
        Modifier.widthIn(max = 720.dp).fillMaxWidth().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        TextButton(onClick = onBack) { Text(stringResource(Res.string.back)) }
        Text(stringResource(Res.string.fees_title), style = MaterialTheme.typography.headlineSmall)
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }

        if (state.children.size > 1) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                state.children.forEach { c ->
                    FilterChip(selected = c.id == state.childId, onClick = { store.dispatch(FeesIntent.SelectChild(c.id)) }, label = { Text(c.fullName.resolve(lng)) })
                }
            }
        }
        if (state.loading) CircularProgressIndicator()

        state.ledger?.let { l ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text("${stringResource(Res.string.fees_balance)}: ${money(l.balance)}", style = MaterialTheme.typography.titleMedium)
                    if (l.overdue.amountMinor > 0) Text("${stringResource(Res.string.fees_overdue)}: ${money(l.overdue)}", color = MaterialTheme.colorScheme.error)
                    l.nextDue?.let { Text("${stringResource(Res.string.fees_next_due)}: ${it.dueOn} · ${money(it.amount)}") }
                }
            }
        }

        if (!state.loading && state.ledger != null && state.invoices.isEmpty()) Text(stringResource(Res.string.fees_nothing_due))
        state.invoices.forEach { inv ->
            val checked = inv.id in state.selected
            Row(
                Modifier.fillMaxWidth().toggleable(value = checked, role = Role.Checkbox, onValueChange = { store.dispatch(FeesIntent.Toggle(inv.id)) }).padding(4.dp),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.spacedBy(8.dp),
            ) {
                Checkbox(checked = checked, onCheckedChange = null)
                Column(Modifier.weight(1f)) {
                    Text(inv.number ?: "", style = LtrStyle)
                    Text(stringResource(Res.string.fees_due_on, inv.dueOn), style = MaterialTheme.typography.bodySmall,
                        color = if (inv.status == "OVERDUE") MaterialTheme.colorScheme.error else MaterialTheme.colorScheme.onSurfaceVariant)
                }
                Text(money(inv.balance), style = MaterialTheme.typography.titleSmall)
            }
        }

        if (state.invoices.isNotEmpty()) {
            if (state.options.isEmpty()) {
                Text(stringResource(Res.string.fees_no_online), style = MaterialTheme.typography.bodySmall)
            } else {
                Text(stringResource(Res.string.fees_pay_with), style = MaterialTheme.typography.titleSmall)
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    state.options.forEach { o: PayOption ->
                        FilterChip(selected = o == state.option, onClick = { store.dispatch(FeesIntent.Choose(o)) },
                            label = { Text(methodText(o.method)?.let { stringResource(it) } ?: o.method) })
                    }
                }
                Button(
                    onClick = { store.dispatch(FeesIntent.Pay) },
                    enabled = state.selected.isNotEmpty() && !state.paying && state.option != null,
                    modifier = Modifier.fillMaxWidth(),
                ) { Text(stringResource(Res.string.fees_pay, money(state.selectedTotal))) }
            }
        }

        state.checkout?.let { session ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    session.referenceCode?.takeIf { session.redirectUrl == null }?.let {
                        Text(stringResource(Res.string.fees_kiosk_reference))
                        Text(it, style = MaterialTheme.typography.headlineMedium.merge(LtrStyle))
                    }
                    session.redirectUrl?.let { url ->
                        // The gateway's own page takes the card details; the app never sees them.
                        LaunchedEffect(url) { uri.openUri(url) }
                        OutlinedButton(onClick = { uri.openUri(url) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.fees_open_checkout)) }
                    }
                    Button(onClick = { store.dispatch(FeesIntent.Returned) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.fees_paid_refresh)) }
                }
            }
        }
    }
}
