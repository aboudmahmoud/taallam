package app.taallam.mobile.ui

import androidx.compose.foundation.Image
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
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
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.intl.Locale
import androidx.compose.ui.text.style.TextDirection
import androidx.compose.ui.unit.dp
import app.taallam.mobile.api.Booking
import app.taallam.mobile.api.TutoringOffering
import app.taallam.mobile.feature.tutoring.TutoringIntent
import app.taallam.mobile.feature.tutoring.TutoringState
import app.taallam.mobile.feature.tutoring.TutoringStore
import app.taallam.mobile.feature.tutoring.TutoringTab
import app.taallam.mobile.resources.Res
import app.taallam.mobile.resources.booking_status_attended
import app.taallam.mobile.resources.booking_status_cancelled
import app.taallam.mobile.resources.booking_status_confirmed
import app.taallam.mobile.resources.booking_status_held
import app.taallam.mobile.resources.booking_status_no_show
import app.taallam.mobile.resources.booking_status_waitlisted
import app.taallam.mobile.resources.fees_kiosk_reference
import app.taallam.mobile.resources.fees_open_checkout
import app.taallam.mobile.resources.fees_paid_refresh
import app.taallam.mobile.resources.resend
import app.taallam.mobile.resources.tutoring_book
import app.taallam.mobile.resources.tutoring_cancel
import app.taallam.mobile.resources.tutoring_cancel_ask
import app.taallam.mobile.resources.tutoring_cancel_no
import app.taallam.mobile.resources.tutoring_cancel_yes
import app.taallam.mobile.resources.tutoring_code
import app.taallam.mobile.resources.tutoring_consent
import app.taallam.mobile.resources.tutoring_consent_code
import app.taallam.mobile.resources.tutoring_consent_confirm
import app.taallam.mobile.resources.tutoring_empty
import app.taallam.mobile.resources.tutoring_free
import app.taallam.mobile.resources.tutoring_full
import app.taallam.mobile.resources.tutoring_hold_until
import app.taallam.mobile.resources.tutoring_join
import app.taallam.mobile.resources.tutoring_join_waitlist
import app.taallam.mobile.resources.tutoring_no_bookings
import app.taallam.mobile.resources.tutoring_package
import app.taallam.mobile.resources.tutoring_pay
import app.taallam.mobile.resources.tutoring_pay_center
import app.taallam.mobile.resources.tutoring_pay_online
import app.taallam.mobile.resources.tutoring_per_month
import app.taallam.mobile.resources.tutoring_per_session
import app.taallam.mobile.resources.tutoring_policy
import app.taallam.mobile.resources.tutoring_position
import app.taallam.mobile.resources.tutoring_refund
import app.taallam.mobile.resources.tutoring_seats
import app.taallam.mobile.resources.tutoring_tab_book
import app.taallam.mobile.resources.tutoring_tab_mine
import app.taallam.mobile.resources.tutoring_title
import kotlinx.datetime.TimeZone
import kotlinx.datetime.isoDayNumber
import kotlinx.datetime.toLocalDateTime
import org.jetbrains.compose.resources.StringResource
import org.jetbrains.compose.resources.decodeToImageBitmap
import org.jetbrains.compose.resources.stringResource
import kotlin.time.Instant

private val Ltr = TextStyle(textDirection = TextDirection.Ltr)

private fun bookingStatus(status: String): StringResource = when (status) {
    "HELD" -> Res.string.booking_status_held
    "CONFIRMED" -> Res.string.booking_status_confirmed
    "WAITLISTED" -> Res.string.booking_status_waitlisted
    "ATTENDED" -> Res.string.booking_status_attended
    "NO_SHOW" -> Res.string.booking_status_no_show
    else -> Res.string.booking_status_cancelled
}

private fun local(iso: String, timeZone: String) =
    Instant.parse(iso).toLocalDateTime(runCatching { TimeZone.of(timeZone) }.getOrDefault(TimeZone.of("Africa/Cairo")))

private fun clock(iso: String, timeZone: String): String = local(iso, timeZone).time.let { "${it.hour.toString().padStart(2, '0')}:${it.minute.toString().padStart(2, '0')}" }

@Composable
private fun sessionTime(iso: String, timeZone: String): String {
    val at = local(iso, timeZone)
    return "${stringResource(dayText(at.date.dayOfWeek.isoDayNumber))} ${at.date} · ${clock(iso, timeZone)}"
}

/** Browse and book tutoring sessions, then pay, show the check-in code or cancel (M26). */
@Composable
fun TutoringScreen(store: TutoringStore, timeZone: String, onBack: () -> Unit) {
    val state by store.state.collectAsState()
    val lng = Locale.current.language
    LaunchedEffect(store) { store.dispatch(TutoringIntent.Load) }

    ScreenColumn(stringResource(Res.string.tutoring_title), onBack) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
            FilterChip(selected = state.tab == TutoringTab.BOOK, onClick = { store.dispatch(TutoringIntent.Show(TutoringTab.BOOK)) }, label = { Text(stringResource(Res.string.tutoring_tab_book)) })
            FilterChip(selected = state.tab == TutoringTab.MINE, onClick = { store.dispatch(TutoringIntent.Show(TutoringTab.MINE)) }, label = { Text(stringResource(Res.string.tutoring_tab_mine)) })
        }
        state.error?.let { Text(stringResource(errorText(it)), color = MaterialTheme.colorScheme.error) }
        if (state.loading || state.busy) CircularProgressIndicator()
        if (state.consentPending) Consent(state, store)
        if (state.tab == TutoringTab.BOOK) {
            if (state.children.size > 1) {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    state.children.forEach { c ->
                        FilterChip(selected = c.id == state.childId, onClick = { store.dispatch(TutoringIntent.SelectChild(c.id)) }, label = { Text(c.fullName.resolve(lng)) })
                    }
                }
            }
            if (state.option != null) {
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    FilterChip(selected = state.payOnline, onClick = { store.dispatch(TutoringIntent.PayOnline(true)) }, label = { Text(stringResource(Res.string.tutoring_pay_online)) })
                    FilterChip(selected = !state.payOnline, onClick = { store.dispatch(TutoringIntent.PayOnline(false)) }, label = { Text(stringResource(Res.string.tutoring_pay_center)) })
                }
            }
            if (!state.loading && state.offerings.isEmpty()) Text(stringResource(Res.string.tutoring_empty))
            state.offerings.forEach { OfferingCard(it, state, timeZone, lng, store) }
        } else {
            Checkout(state, store)
            if (!state.loading && state.bookings.isEmpty()) Text(stringResource(Res.string.tutoring_no_bookings))
            state.bookings.forEach { BookingCard(it, state, timeZone, lng, store) }
        }
    }
}

@Composable
private fun Consent(state: TutoringState, store: TutoringStore) {
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(stringResource(Res.string.tutoring_consent))
            Text(state.profile?.guardianPhone.orEmpty(), style = Ltr)
            OutlinedTextField(
                value = state.consentCode, onValueChange = { store.dispatch(TutoringIntent.ConsentChanged(it)) }, singleLine = true,
                label = { Text(stringResource(Res.string.tutoring_consent_code)) }, textStyle = Ltr,
                keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.NumberPassword), modifier = Modifier.fillMaxWidth(),
            )
            Button(onClick = { store.dispatch(TutoringIntent.ConfirmConsent) }, enabled = !state.busy && state.consentCode.length == 6, modifier = Modifier.fillMaxWidth()) {
                Text(stringResource(Res.string.tutoring_consent_confirm))
            }
            TextButton(onClick = { store.dispatch(TutoringIntent.ResendConsent) }, enabled = !state.busy) { Text(stringResource(Res.string.resend)) }
        }
    }
}

@Composable
private fun OfferingCard(o: TutoringOffering, state: TutoringState, timeZone: String, lng: String, store: TutoringStore) {
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(o.title.resolve(lng), style = MaterialTheme.typography.titleMedium)
            o.teacherName?.let { Text(it, style = MaterialTheme.typography.bodySmall) }
            Text(
                if (o.price.amountMinor == 0L) stringResource(Res.string.tutoring_free)
                else stringResource(if (o.pricing == "MONTHLY") Res.string.tutoring_per_month else Res.string.tutoring_per_session, money(o.price)),
            )
            o.upcomingSessions.forEach { s ->
                Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Column(Modifier.weight(1f)) {
                        Text(sessionTime(s.startsAt, timeZone))
                        Text(
                            if (s.seatsLeft > 0) stringResource(Res.string.tutoring_seats, s.seatsLeft) else stringResource(Res.string.tutoring_full),
                            style = MaterialTheme.typography.bodySmall,
                        )
                    }
                    Button(onClick = { store.dispatch(TutoringIntent.Book(s.id)) }, enabled = !state.busy && !state.consentPending) {
                        Text(stringResource(if (s.seatsLeft > 0) Res.string.tutoring_book else Res.string.tutoring_join_waitlist))
                    }
                }
            }
            if (o.price.amountMinor > 0) o.cancellationPolicy?.let { p ->
                Text(stringResource(Res.string.tutoring_policy, p.fullRefundHoursBefore, p.partialRefundPct.toInt(), p.partialRefundHoursBefore), style = MaterialTheme.typography.bodySmall)
            }
        }
    }
}

/** The gateway's page (opened at once) or the reference to pay at a kiosk; the app never sees card details. */
@Composable
private fun Checkout(state: TutoringState, store: TutoringStore) {
    val uri = LocalUriHandler.current
    val session = state.checkout ?: return
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            session.redirectUrl?.let { url ->
                LaunchedEffect(url) { uri.openUri(url) }
                OutlinedButton(onClick = { uri.openUri(url) }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.fees_open_checkout)) }
            } ?: session.referenceCode?.let {
                Text(stringResource(Res.string.fees_kiosk_reference))
                Text(it, style = MaterialTheme.typography.headlineMedium.merge(Ltr))
            }
            Button(onClick = { store.dispatch(TutoringIntent.Show(TutoringTab.MINE)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.fees_paid_refresh)) }
        }
    }
}

@Composable
private fun BookingCard(b: Booking, state: TutoringState, timeZone: String, lng: String, store: TutoringStore) {
    val uri = LocalUriHandler.current
    val live = b.status in setOf("HELD", "CONFIRMED", "WAITLISTED")
    Card(Modifier.fillMaxWidth()) {
        Column(Modifier.padding(16.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            Text(b.offeringTitle.resolve(lng), style = MaterialTheme.typography.titleMedium)
            Text("${sessionTime(b.sessionStartsAt, timeZone)}${b.learnerName?.let { " · $it" }.orEmpty()}")
            Text(stringResource(bookingStatus(b.status)), color = MaterialTheme.colorScheme.primary)
            if (b.packageSessions > 1) Text(stringResource(Res.string.tutoring_package, b.packageSessions), style = MaterialTheme.typography.bodySmall)
            b.holdExpiresAt?.takeIf { b.status == "HELD" }?.let { Text(stringResource(Res.string.tutoring_hold_until, clock(it, timeZone))) }
            b.waitlistPosition?.takeIf { b.status == "WAITLISTED" }?.let { Text(stringResource(Res.string.tutoring_position, it)) }
            b.refund?.takeIf { it.amountMinor > 0 }?.let { Text(stringResource(Res.string.tutoring_refund, money(it))) }
            b.onlineUrl?.let { url -> TextButton(onClick = { uri.openUri(url) }) { Text(stringResource(Res.string.tutoring_join)) } }

            if (!b.paid && b.invoiceId != null && b.status in setOf("HELD", "CONFIRMED") && state.option != null) {
                Button(onClick = { store.dispatch(TutoringIntent.Pay(b.id)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.tutoring_pay, money(b.price))) }
            }
            if (b.status == "CONFIRMED" && b.checkInQr != null) {
                OutlinedButton(onClick = { store.dispatch(TutoringIntent.ShowCode(b.id)) }, enabled = !state.busy, modifier = Modifier.fillMaxWidth()) { Text(stringResource(Res.string.tutoring_code)) }
                state.codes[b.id]?.let { png ->
                    val bitmap = remember(png) { png.decodeToImageBitmap() }
                    Image(bitmap, contentDescription = stringResource(Res.string.tutoring_code), modifier = Modifier.size(240.dp).align(Alignment.CenterHorizontally))
                }
            }
            if (live && state.cancelling != b.id) TextButton(onClick = { store.dispatch(TutoringIntent.AskCancel(b.id)) }) { Text(stringResource(Res.string.tutoring_cancel)) }
            if (state.cancelling == b.id) {
                Text(stringResource(Res.string.tutoring_cancel_ask))
                Row(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    Button(onClick = { store.dispatch(TutoringIntent.ConfirmCancel) }, enabled = !state.busy) { Text(stringResource(Res.string.tutoring_cancel_yes)) }
                    OutlinedButton(onClick = { store.dispatch(TutoringIntent.AskCancel(null)) }) { Text(stringResource(Res.string.tutoring_cancel_no)) }
                }
            }
        }
    }
}
