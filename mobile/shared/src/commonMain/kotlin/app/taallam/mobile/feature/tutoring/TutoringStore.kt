package app.taallam.mobile.feature.tutoring

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.BookSeat
import app.taallam.mobile.api.Booking
import app.taallam.mobile.api.LearnerProfile
import app.taallam.mobile.api.OnlinePaymentRequest
import app.taallam.mobile.api.OnlinePaymentSession
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.TutoringOffering
import app.taallam.mobile.feature.fees.FeesStore
import app.taallam.mobile.feature.fees.PayOption
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlin.uuid.ExperimentalUuidApi
import kotlin.uuid.Uuid

enum class TutoringTab { BOOK, MINE }

data class TutoringState(
    val loading: Boolean = false,
    val busy: Boolean = false,
    val tab: TutoringTab = TutoringTab.BOOK,
    val offerings: List<TutoringOffering> = emptyList(),
    val bookings: List<Booking> = emptyList(),
    /** A guardian books for a child; empty for learners who book for themselves. */
    val children: List<StudentSummary> = emptyList(),
    val childId: String? = null,
    /** Set for external learners only (R26.2). */
    val profile: LearnerProfile? = null,
    val consentCode: String = "",
    /** How to pay online; null when this account or deployment cannot, and seats are paid at the centre. */
    val option: PayOption? = null,
    val payOnline: Boolean = false,
    /** The booking whose cancellation is being confirmed. */
    val cancelling: String? = null,
    val checkout: OnlinePaymentSession? = null,
    /** Check-in codes as PNG images, by booking id. */
    val codes: Map<String, ByteArray> = emptyMap(),
    val error: String? = null,
) {
    val consentPending: Boolean get() = profile?.guardianConsent == "PENDING"
}

sealed interface TutoringIntent {
    data object Load : TutoringIntent
    data class Show(val tab: TutoringTab) : TutoringIntent
    data class SelectChild(val id: String) : TutoringIntent
    data class PayOnline(val online: Boolean) : TutoringIntent
    data class ConsentChanged(val code: String) : TutoringIntent
    data object ConfirmConsent : TutoringIntent
    data object ResendConsent : TutoringIntent
    data class Book(val sessionId: String) : TutoringIntent
    data class Pay(val bookingId: String) : TutoringIntent
    data class ShowCode(val bookingId: String) : TutoringIntent
    data class AskCancel(val bookingId: String?) : TutoringIntent
    data object ConfirmCancel : TutoringIntent
}

/**
 * Tutoring for learners and guardians (M26): browse sessions, book a seat (held until it is paid online, or confirmed
 * at once when paid at the centre), pay, show the check-in code and cancel. The server decides every state.
 */
class TutoringStore(
    private val api: TaallamApi,
    private val role: () -> String?,
    private val scope: CoroutineScope,
    private val newKey: () -> String = ::randomKey,
) {
    private val _state = MutableStateFlow(TutoringState())
    val state: StateFlow<TutoringState> = _state
    // One key per choice until it succeeds: a retry after a lost answer returns the same booking or checkout.
    private val keys = mutableMapOf<String, String>()

    fun dispatch(intent: TutoringIntent) {
        when (intent) {
            TutoringIntent.Load -> load()
            is TutoringIntent.Show -> {
                _state.update { it.copy(tab = intent.tab, error = null, cancelling = null) }
                // A hold runs out and a payment confirms in the background: opening the list shows the current state.
                if (intent.tab == TutoringTab.MINE) act { refreshBookings() }
            }
            is TutoringIntent.SelectChild -> _state.update { it.copy(childId = intent.id) }
            is TutoringIntent.PayOnline -> _state.update { it.copy(payOnline = intent.online && it.option != null) }
            is TutoringIntent.ConsentChanged -> _state.update { it.copy(consentCode = intent.code.filter(Char::isDigit).take(6)) }
            TutoringIntent.ConfirmConsent -> act {
                val profile = api.confirmGuardianConsent(_state.value.consentCode)
                _state.update { it.copy(profile = profile, consentCode = "") }
            }
            TutoringIntent.ResendConsent -> act {
                val profile = api.resendGuardianConsent()
                _state.update { it.copy(profile = profile, consentCode = "") }
            }
            is TutoringIntent.Book -> book(intent.sessionId)
            is TutoringIntent.Pay -> act { pay(intent.bookingId) }
            is TutoringIntent.ShowCode -> {
                val id = intent.bookingId
                if (id in _state.value.codes) _state.update { it.copy(codes = it.codes - id) }
                else act {
                    val png = api.bookingCode(id)
                    _state.update { it.copy(codes = it.codes + (id to png)) }
                }
            }
            is TutoringIntent.AskCancel -> _state.update { it.copy(cancelling = intent.bookingId) }
            TutoringIntent.ConfirmCancel -> {
                val id = _state.value.cancelling ?: return
                act {
                    api.cancelBooking(id)
                    _state.update { it.copy(cancelling = null) }
                    refreshBookings()
                    refreshOfferings()
                }
            }
        }
    }

    private fun load() {
        _state.update { it.copy(loading = true, error = null) }
        guard {
            val children = if (role() == "parent") api.students().items else emptyList()
            val profile = if (role() == "external-learner") api.learnerProfile() else null
            val option = runCatching { api.paymentGateways() }
                .getOrElse { e -> if (e is ApiException && e.status == 403) emptyList() else throw e }
                .flatMap { g -> g.methods.map { PayOption(g.key, it) } }
                .let { all -> all.firstOrNull { it.method == "CARD" } ?: all.firstOrNull() }
            refreshOfferings()
            refreshBookings()
            _state.update { it.copy(loading = false, children = children, childId = it.childId ?: children.firstOrNull()?.id, profile = profile, option = option, payOnline = option != null) }
        }
    }

    private fun book(sessionId: String) {
        val s = _state.value
        if (s.consentPending) return _state.update { it.copy(error = "guardian-consent-required") }
        if (role() == "parent" && s.childId == null) return _state.update { it.copy(error = "learner-required") }
        val payAt = if (s.payOnline) "ONLINE" else "CENTER"
        val attempt = "book|$sessionId|${s.childId}|$payAt"
        act {
            val booking = api.bookSeat(BookSeat(sessionId, s.childId, payAt), keys.getOrPut(attempt, newKey))
            keys.remove(attempt)
            _state.update { it.copy(tab = TutoringTab.MINE) }
            refreshBookings()
            refreshOfferings()
            // A held seat is lost in minutes unless it is paid, so the payment page opens right away.
            if (booking.status == "HELD") pay(booking.id)
        }
    }

    private suspend fun pay(bookingId: String) {
        val booking = _state.value.bookings.firstOrNull { it.id == bookingId } ?: return
        val option = _state.value.option ?: return
        val invoice = booking.invoiceId ?: return
        val session = api.payOnline(OnlinePaymentRequest(listOf(invoice), option.gateway, option.method, FeesStore.RETURN_URL), keys.getOrPut("pay|$invoice", newKey))
        keys.remove("pay|$invoice")
        _state.update { it.copy(checkout = session) }
    }

    private suspend fun refreshOfferings() {
        val offerings = api.tutoringOfferings()
        _state.update { it.copy(offerings = offerings) }
    }

    private suspend fun refreshBookings() {
        val bookings = api.myBookings()
        // A finished payment's checkout is of no more use.
        _state.update { s -> s.copy(bookings = bookings, checkout = s.checkout.takeIf { bookings.any { b -> b.status == "HELD" || (b.status == "CONFIRMED" && !b.paid) } }) }
    }

    /** One action at a time: a double tap starts nothing. */
    private fun act(block: suspend () -> Unit) {
        if (_state.value.busy) return
        _state.update { it.copy(busy = true, error = null) }
        guard {
            block()
            _state.update { it.copy(busy = false) }
        }
    }

    private fun guard(block: suspend () -> Unit): Job = scope.launch {
        try {
            block()
        } catch (e: ApiException) {
            _state.update { it.copy(loading = false, busy = false, error = e.code) }
        } catch (e: IOException) {
            _state.update { it.copy(loading = false, busy = false, error = "network") }
        }
    }

    private companion object {
        @OptIn(ExperimentalUuidApi::class)
        fun randomKey(): String = Uuid.random().toString()
    }
}
