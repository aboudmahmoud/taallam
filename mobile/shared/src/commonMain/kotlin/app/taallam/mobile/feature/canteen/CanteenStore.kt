package app.taallam.mobile.feature.canteen

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.CanteenProduct
import app.taallam.mobile.api.CanteenWallet
import app.taallam.mobile.api.Money
import app.taallam.mobile.api.OnlinePaymentRequest
import app.taallam.mobile.api.OnlinePaymentSession
import app.taallam.mobile.api.StudentSummary
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.feature.fees.FeesStore
import app.taallam.mobile.feature.fees.PayOption
import app.taallam.mobile.util.parseMinor
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlin.uuid.ExperimentalUuidApi
import kotlin.uuid.Uuid

data class CanteenState(
    val busy: Boolean = false,
    val children: List<StudentSummary> = emptyList(),
    val childId: String? = null,
    val wallet: CanteenWallet? = null,
    val products: List<CanteenProduct> = emptyList(),
    val amount: String = "",
    val limit: String = "",
    val options: List<PayOption> = emptyList(),
    val checkout: OnlinePaymentSession? = null,
    val error: String? = null,
)

sealed interface CanteenIntent {
    data object Load : CanteenIntent
    data class SelectChild(val id: String) : CanteenIntent
    data class AmountChanged(val value: String) : CanteenIntent
    data object TopUp : CanteenIntent
    data class Pay(val option: PayOption) : CanteenIntent
    /** Back from the gateway: reload; the wallet is credited once the payment is confirmed to the server. */
    data object Returned : CanteenIntent
    data class LimitChanged(val value: String) : CanteenIntent
    data object SaveLimit : CanteenIntent
    data class ToggleProduct(val id: String) : CanteenIntent
}

/**
 * The canteen wallet (M34). A guardian tops it up through an invoice, sets a daily limit and picks what may be bought;
 * a student only looks. [ownStudentId] is the signed-in student, null for a guardian.
 */
class CanteenStore(
    private val api: TaallamApi,
    private val ownStudentId: String?,
    private val scope: CoroutineScope,
    private val returnUrl: String = FeesStore.RETURN_URL,
    private val newKey: () -> String = ::randomKey,
) {
    private val _state = MutableStateFlow(CanteenState())
    val state: StateFlow<CanteenState> = _state
    // One key per invoice and method: pressing "pay" again after a lost answer opens the same checkout.
    private var attempt: Pair<Pair<String, PayOption>, String>? = null

    fun dispatch(intent: CanteenIntent) {
        when (intent) {
            CanteenIntent.Load -> act {
                if (ownStudentId != null) {
                    _state.update { it.copy(childId = ownStudentId) }
                } else {
                    val children = api.students().items
                    val options = runCatching { api.paymentGateways() }
                        .getOrElse { e -> if (e is ApiException && e.status == 403) emptyList() else throw e }
                        .flatMap { g -> g.methods.map { PayOption(g.key, it) } }
                    val products = api.canteenProducts()
                    _state.update { it.copy(children = children, options = options, products = products, childId = it.childId ?: children.firstOrNull()?.id) }
                }
                loadWallet()
            }
            is CanteenIntent.SelectChild -> {
                if (_state.value.busy) return
                // Nothing of the other child stays on screen while this one loads.
                _state.update { it.copy(childId = intent.id, wallet = null, amount = "", limit = "", checkout = null) }
                act { loadWallet() }
            }
            is CanteenIntent.AmountChanged -> _state.update { it.copy(amount = intent.value.take(12)) }
            is CanteenIntent.LimitChanged -> _state.update { it.copy(limit = intent.value.take(12)) }
            CanteenIntent.TopUp -> {
                val child = _state.value.childId ?: return
                val minor = parseMinor(_state.value.amount)?.takeIf { it > 0 } ?: return _state.update { it.copy(error = "invalid-amount") }
                act {
                    api.topUpWallet(child, Money(minor, currency()))
                    _state.update { it.copy(amount = "", checkout = null) }
                    loadWallet()
                }
            }
            is CanteenIntent.Pay -> {
                val invoice = _state.value.wallet?.pendingInvoiceId ?: return
                val what = invoice to intent.option
                val key = attempt?.takeIf { it.first == what }?.second ?: newKey().also { attempt = what to it }
                act {
                    val session = api.payOnline(OnlinePaymentRequest(listOf(invoice), intent.option.gateway, intent.option.method, returnUrl), key)
                    _state.update { it.copy(checkout = session) }
                }
            }
            CanteenIntent.Returned -> {
                attempt = null
                act {
                    _state.update { it.copy(checkout = null) }
                    loadWallet()
                }
            }
            CanteenIntent.SaveLimit -> {
                val text = _state.value.limit
                val minor = if (text.isBlank()) null else parseMinor(text) ?: return _state.update { it.copy(error = "invalid-amount") }
                val limit = minor?.let { JsonObject(mapOf("amountMinor" to JsonPrimitive(it), "currency" to JsonPrimitive(currency()))) }
                configure("dailyLimit", limit ?: JsonNull)
            }
            is CanteenIntent.ToggleProduct -> {
                val now = _state.value.wallet?.blockedProductIds ?: return
                val next = if (intent.id in now) now - intent.id else now + intent.id
                configure("blockedProductIds", JsonArray(next.map(::JsonPrimitive)))
            }
        }
    }

    private fun currency() = _state.value.wallet?.balance?.currency ?: "EGP"

    private fun configure(member: String, value: kotlinx.serialization.json.JsonElement) {
        val child = _state.value.childId ?: return
        act { show(api.configureWallet(child, JsonObject(mapOf(member to value)))) }
    }

    private suspend fun loadWallet() {
        show(api.canteenWallet(_state.value.childId ?: return))
    }

    private fun show(wallet: CanteenWallet) =
        _state.update { it.copy(wallet = wallet, limit = wallet.dailyLimit?.plain()?.replace(",", "").orEmpty()) }

    private fun act(block: suspend () -> Unit) {
        if (_state.value.busy) return
        _state.update { it.copy(busy = true, error = null) }
        scope.launch {
            val error = try {
                block()
                null
            } catch (e: ApiException) {
                e.code
            } catch (e: IOException) {
                "network"
            }
            _state.update { it.copy(busy = false, error = error) }
        }
    }

    private companion object {
        @OptIn(ExperimentalUuidApi::class)
        fun randomKey(): String = Uuid.random().toString()
    }
}
