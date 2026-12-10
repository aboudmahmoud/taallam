package app.taallam.mobile.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.Button
import androidx.compose.material3.Card
import androidx.compose.material3.Checkbox
import androidx.compose.material3.CircularProgressIndicator
import androidx.compose.material3.FilterChip
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.BusRoute
import app.taallam.mobile.api.CanteenWallet
import app.taallam.mobile.feature.bus.BusIntent
import app.taallam.mobile.feature.bus.BusState
import app.taallam.mobile.feature.bus.BusStore
import app.taallam.mobile.feature.canteen.CanteenIntent
import app.taallam.mobile.feature.canteen.CanteenState
import app.taallam.mobile.feature.canteen.CanteenStore
import app.taallam.mobile.resources.*
import kotlinx.coroutines.delay
import kotlinx.datetime.TimeZone
import kotlinx.datetime.toLocalDateTime
import org.jetbrains.compose.resources.stringResource
import kotlin.time.Instant

/** "07:45" in the institution's zone. */
internal fun clockTime(iso: String, timeZone: String): String = runCatching {
    val t = Instant.parse(iso).toLocalDateTime(TimeZone.of(timeZone))
    "${t.hour.toString().padStart(2, '0')}:${t.minute.toString().padStart(2, '0')}"
}.getOrDefault(iso)

/** The school bus: families follow it; whoever runs the route starts and ends the trip and this phone reports the position. */
@Composable
fun BusScreen(store: BusStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    LaunchedEffect(store) {
        store.dispatch(BusIntent.Load)
        while (true) {
            delay(BusStore.REFRESH_MS)
            store.dispatch(BusIntent.Tick)
        }
    }
    val location = rememberBusLocation(tracking = state.reportingTripId != null) { store.dispatch(BusIntent.Located(it)) }
    ScreenColumn(stringResource(Res.string.bus_title), onBack) {
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.loading && state.routes.isEmpty()) CircularProgressIndicator()
        if (!state.loading && state.routes.isEmpty() && state.error == null) Text(stringResource(Res.string.bus_none))
        if (state.reportingTripId != null) {
            when {
                !location.available -> Text(stringResource(Res.string.bus_no_location), color = MaterialTheme.colorScheme.error)
                location.refused -> {
                    Text(stringResource(Res.string.bus_permission), color = MaterialTheme.colorScheme.error)
                    OutlinedButton(onClick = location::askAgain) { Text(stringResource(Res.string.bus_allow)) }
                }
                else -> Text(stringResource(Res.string.bus_reporting))
            }
            if (state.waiting.isNotEmpty()) Text(stringResource(Res.string.bus_waiting, state.waiting.size), style = MaterialTheme.typography.bodySmall)
        }
        state.routes.forEach { RouteCard(it, state, timeZone, store::dispatch) }
    }
}

@Composable
private fun RouteCard(route: BusRoute, state: BusState, timeZone: String, dispatch: (BusIntent) -> Unit) {
    val uri = LocalUriHandler.current
    val trip = route.activeTripId
    val live = trip?.let { state.live[it] }
    val etas = live?.etas.orEmpty().associate { it.stopId to it.eta }
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(6.dp)) {
            Text(listOfNotNull(route.name.resolve(Locale.current.language), route.vehiclePlate).joinToString(" · "), style = MaterialTheme.typography.titleMedium)
            Text(stringResource(if (trip != null) Res.string.bus_on_the_way else Res.string.bus_parked))
            val at = live?.position
            if (at != null) {
                Text(stringResource(Res.string.bus_last_seen, clockTime(at.at, timeZone)), style = MaterialTheme.typography.bodySmall)
                OutlinedButton(onClick = { uri.openUri("https://www.openstreetmap.org/?mlat=${at.lat}&mlon=${at.lng}#map=16/${at.lat}/${at.lng}") }) {
                    Text(stringResource(Res.string.bus_map))
                }
            } else if (trip != null) {
                Text(stringResource(Res.string.bus_no_position), style = MaterialTheme.typography.bodySmall)
            }
            route.stops.forEach { s ->
                val eta = etas[s.id]
                if (eta == null) Text(s.name) else Text(stringResource(Res.string.bus_expected, s.name, clockTime(eta, timeZone)), style = MaterialTheme.typography.titleSmall)
            }
            if (route.canDrive) {
                if (trip == null) {
                    Button(onClick = { dispatch(BusIntent.Start(route.id, true)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.bus_start_to)) }
                    Button(onClick = { dispatch(BusIntent.Start(route.id, false)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.bus_start_from)) }
                } else {
                    if (trip != state.reportingTripId) {
                        OutlinedButton(onClick = { dispatch(BusIntent.Report(trip)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.bus_report_here)) }
                    }
                    Button(onClick = { dispatch(BusIntent.End(trip)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.bus_end)) }
                }
            }
        }
    }
}

/** The canteen wallet: balance and purchases; a guardian also tops up, sets a limit and picks what may be bought. */
@Composable
fun CanteenScreen(store: CanteenStore, canConfigure: Boolean, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    val lng = Locale.current.language
    LaunchedEffect(store) { store.dispatch(CanteenIntent.Load) }
    ScreenColumn(stringResource(Res.string.canteen_title), onBack) {
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.children.size > 1) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                state.children.forEach { c ->
                    FilterChip(selected = c.id == state.childId, onClick = { store.dispatch(CanteenIntent.SelectChild(c.id)) }, label = { Text(c.fullName.resolve(lng)) })
                }
            }
        }
        if (state.busy) CircularProgressIndicator()
        state.wallet?.let { w ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
                    Text("${stringResource(Res.string.canteen_balance)}: ${money(w.balance)}", style = MaterialTheme.typography.titleMedium)
                    Text("${stringResource(Res.string.canteen_spent)}: ${money(w.spentToday)}")
                    w.dailyLimit?.let { Text("${stringResource(Res.string.canteen_limit_is)}: ${money(it)}") }
                    if (w.allergies.isNotEmpty()) {
                        Text(stringResource(Res.string.canteen_allergies, w.allergies.joinToString(" · ")), style = MaterialTheme.typography.bodySmall)
                    }
                }
            }
            if (canConfigure) WalletControls(state, w, store::dispatch)
            if (w.recent.isNotEmpty()) Text(stringResource(Res.string.canteen_recent), style = MaterialTheme.typography.titleSmall)
            w.recent.forEach { e ->
                val kind = stringResource(
                    when (e.kind) {
                        "TOP_UP" -> Res.string.canteen_entry_top_up
                        "REVERSAL" -> Res.string.canteen_entry_reversal
                        else -> Res.string.canteen_entry_purchase
                    },
                )
                Row(Modifier.fillMaxWidth(), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Text((listOf("${e.at.take(10)} ${clockTime(e.at, timeZone)}", kind) + e.items).joinToString(" · "), Modifier.weight(1f), style = MaterialTheme.typography.bodySmall)
                    Text(money(e.total))
                }
            }
        }
    }
}

@Composable
private fun WalletControls(state: CanteenState, wallet: CanteenWallet, dispatch: (CanteenIntent) -> Unit) {
    val uri = LocalUriHandler.current
    val lng = Locale.current.language
    AmountRow(stringResource(Res.string.canteen_amount), state.amount, stringResource(Res.string.canteen_top_up), !state.busy && state.amount.isNotBlank(),
        onChange = { dispatch(CanteenIntent.AmountChanged(it)) }) { dispatch(CanteenIntent.TopUp) }
    if (wallet.pendingInvoiceId != null) {
        Text(stringResource(Res.string.canteen_pending))
        if (state.options.isEmpty()) Text(stringResource(Res.string.fees_no_online), style = MaterialTheme.typography.bodySmall)
        state.options.forEach { o ->
            OutlinedButton(onClick = { dispatch(CanteenIntent.Pay(o)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) {
                Text(stringResource(Res.string.canteen_pay_by, methodText(o.method)?.let { stringResource(it) } ?: o.method))
            }
        }
    }
    state.checkout?.let { session ->
        session.referenceCode?.takeIf { session.redirectUrl == null }?.let {
            Text(stringResource(Res.string.fees_kiosk_reference))
            Text(it, style = MaterialTheme.typography.headlineMedium)
        }
        session.redirectUrl?.let { url ->
            // The gateway's own page takes the card details; the app never sees them.
            LaunchedEffect(url) { uri.openUri(url) }
            OutlinedButton(onClick = { uri.openUri(url) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.fees_open_checkout)) }
        }
        Button(onClick = { dispatch(CanteenIntent.Returned) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.fees_paid_refresh)) }
    }
    AmountRow(stringResource(Res.string.canteen_limit), state.limit, stringResource(Res.string.canteen_save), !state.busy,
        onChange = { dispatch(CanteenIntent.LimitChanged(it)) }) { dispatch(CanteenIntent.SaveLimit) }
    if (state.products.isNotEmpty()) Text(stringResource(Res.string.canteen_allowed), style = MaterialTheme.typography.titleSmall)
    state.products.forEach { p ->
        val allowed = p.id !in wallet.blockedProductIds
        Row(
            Modifier.fillMaxWidth().toggleable(value = allowed, enabled = !state.busy, role = Role.Checkbox, onValueChange = { dispatch(CanteenIntent.ToggleProduct(p.id)) }),
            verticalAlignment = Alignment.CenterVertically,
            horizontalArrangement = Arrangement.spacedBy(8.dp),
        ) {
            Checkbox(checked = allowed, onCheckedChange = null)
            Text(p.name.resolve(lng), Modifier.weight(1f))
            Text(money(p.price))
        }
    }
}

@Composable
private fun AmountRow(label: String, value: String, action: String, enabled: Boolean, onChange: (String) -> Unit, onSubmit: () -> Unit) {
    Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
        OutlinedTextField(
            value = value, onValueChange = onChange, label = { Text(label) }, singleLine = true, modifier = Modifier.weight(1f),
            keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Decimal),
        )
        Button(onClick = onSubmit, enabled = enabled) { Text(action) }
    }
}
