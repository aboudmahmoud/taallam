package app.taallam.mobile.feature.fees

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.Invoice
import app.taallam.mobile.api.Money
import app.taallam.mobile.api.OnlinePaymentRequest
import app.taallam.mobile.api.OnlinePaymentSession
import app.taallam.mobile.api.PaymentGatewayInfo
import app.taallam.mobile.api.StudentLedger
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlin.uuid.ExperimentalUuidApi
import kotlin.uuid.Uuid

/** One way to pay online: a gateway and one of its methods (CARD, WALLET, KIOSK). */
data class PayOption(val gateway: String, val method: String)

data class FeesState(
    val loading: Boolean = false,
    val children: List<StudentSummary> = emptyList(),
    val childId: String? = null,
    val ledger: StudentLedger? = null,
    /** Unpaid invoices, oldest due first. */
    val invoices: List<Invoice> = emptyList(),
    val selected: Set<String> = emptySet(),
    val options: List<PayOption> = emptyList(),
    val option: PayOption? = null,
    val paying: Boolean = false,
    /** The checkout to open (redirectUrl) or the reference to pay at a kiosk; set after a successful start. */
    val checkout: OnlinePaymentSession? = null,
    val error: String? = null,
) {
    val selectedTotal: Money
        get() = Money(invoices.filter { it.id in selected }.sumOf { it.balance.amountMinor }, invoices.firstOrNull()?.balance?.currency ?: "EGP")
}

sealed interface FeesIntent {
    data object Load : FeesIntent
    data class SelectChild(val id: String) : FeesIntent
    data class Toggle(val invoiceId: String) : FeesIntent
    data class Choose(val option: PayOption) : FeesIntent
    data object Pay : FeesIntent
    /** The parent came back from the gateway (deep link or button): reload balances; the webhook posts the payment. */
    data object Returned : FeesIntent
}

/**
 * A parent's (or adult student's) fees: balance, what is due, and paying online (R21). The server scopes the children
 * and invoices; the app never decides what a payment covers beyond the invoices the parent ticks.
 */
class FeesStore(
    private val api: TaallamApi,
    private val scope: CoroutineScope,
    private val returnUrl: String = RETURN_URL,
    private val newKey: () -> String = ::randomKey,
) {
    private val _state = MutableStateFlow(FeesState())
    val state: StateFlow<FeesState> = _state
    private var childJob: Job? = null
    // One key per checkout attempt: a retry after a lost response reuses it, so the server returns the same session.
    private var attemptKey: String? = null

    fun dispatch(intent: FeesIntent) {
        when (intent) {
            FeesIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                guard {
                    val children = api.students().items
                    val options = runCatching { api.paymentGateways() }
                        .getOrElse { e -> if (e is ApiException && e.status == 403) emptyList() else throw e }
                        .flatMap { g -> g.methods.map { PayOption(g.key, it) } }
                    _state.update { it.copy(children = children, options = options, option = options.firstOrNull(), loading = false) }
                    children.firstOrNull()?.let { loadChild(it.id) }
                }
            }
            is FeesIntent.SelectChild -> loadChild(intent.id)
            is FeesIntent.Toggle -> {
                attemptKey = null
                _state.update { s -> s.copy(selected = if (intent.invoiceId in s.selected) s.selected - intent.invoiceId else s.selected + intent.invoiceId, checkout = null) }
            }
            is FeesIntent.Choose -> {
                attemptKey = null
                _state.update { it.copy(option = intent.option, checkout = null) }
            }
            FeesIntent.Pay -> {
                val s = _state.value
                val option = s.option ?: return
                if (s.selected.isEmpty() || s.paying) return
                val key = attemptKey ?: newKey().also { attemptKey = it }
                // Keep the invoices in due order so the server allocates the oldest first.
                val ids = s.invoices.filter { it.id in s.selected }.map { it.id }
                _state.update { it.copy(paying = true, error = null) }
                guard {
                    val session = api.payOnline(OnlinePaymentRequest(ids, option.gateway, option.method, returnUrl), key)
                    _state.update { it.copy(paying = false, checkout = session) }
                }
            }
            FeesIntent.Returned -> {
                attemptKey = null
                _state.value.childId?.let { loadChild(it) }
            }
        }
    }

    private fun loadChild(id: String) {
        childJob?.cancel()
        attemptKey = null
        _state.update { it.copy(childId = id, loading = true, selected = emptySet(), checkout = null, error = null) }
        childJob = guard {
            val ledger = api.ledger(id)
            val open = api.invoices(id).items.filter { it.status != "PAID" && it.status != "VOID" && it.balance.amountMinor > 0 }.sortedBy { it.dueOn }
            _state.update { it.copy(ledger = ledger, invoices = open, loading = false) }
        }
    }

    private fun guard(block: suspend () -> Unit): Job = scope.launch {
        try {
            block()
        } catch (e: ApiException) {
            _state.update { it.copy(loading = false, paying = false, error = e.code) }
        } catch (e: IOException) {
            _state.update { it.copy(loading = false, paying = false, error = "network") }
        }
    }

    companion object {
        /** The app's deep link; the gateway sends the parent back here after paying. */
        const val RETURN_URL = "taallam://payments/return"

        @OptIn(ExperimentalUuidApi::class)
        private fun randomKey(): String = Uuid.random().toString()
    }
}
