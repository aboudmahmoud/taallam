package app.taallam.mobile.feature.tickets

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.CommentWrite
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.Ticket
import app.taallam.mobile.api.TicketWrite
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

data class TicketsState(
    val loading: Boolean = false,
    val items: List<Ticket> = emptyList(),
    val open: Ticket? = null,
    val busy: Boolean = false,
    val error: String? = null,
)

sealed interface TicketsIntent {
    data object Load : TicketsIntent
    data class Open(val id: String) : TicketsIntent
    data object Close : TicketsIntent
    data class Create(val kind: String, val subject: String, val body: String, val category: String? = null) : TicketsIntent
    data class Comment(val body: String) : TicketsIntent
    /** The requester rates a resolved ticket, which closes it. */
    data class Rate(val stars: Int) : TicketsIntent
    data object Reopen : TicketsIntent
}

/** Complaints, suggestions and requests on the phone (R10.3): raise, follow, comment, rate the resolution. */
class TicketsStore(private val api: TaallamApi, private val scope: CoroutineScope) {
    private val _state = MutableStateFlow(TicketsState())
    val state: StateFlow<TicketsState> = _state

    fun dispatch(intent: TicketsIntent) {
        when (intent) {
            TicketsIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                guard { _state.update { it.copy(loading = false, items = api.tickets().items) } }
            }
            is TicketsIntent.Open -> guard { _state.update { it.copy(open = api.ticket(intent.id), error = null) } }
            TicketsIntent.Close -> {
                _state.update { it.copy(open = null, error = null) }
                dispatch(TicketsIntent.Load)
            }
            is TicketsIntent.Create -> {
                if (intent.subject.isBlank() || intent.body.isBlank()) {
                    _state.update { it.copy(error = if (intent.subject.isBlank()) "subject-required" else "body-required") }
                    return
                }
                busy {
                    val t = api.createTicket(TicketWrite(kind = intent.kind, subject = intent.subject.trim(), body = intent.body.trim(), category = intent.category?.takeIf { it.isNotBlank() }))
                    _state.update { s -> s.copy(items = listOf(t) + s.items, open = api.ticket(t.id)) }
                }
            }
            is TicketsIntent.Comment -> {
                val t = _state.value.open ?: return
                if (intent.body.isBlank()) return
                busy {
                    api.commentTicket(t.id, CommentWrite(intent.body.trim()))
                    _state.update { it.copy(open = api.ticket(t.id)) }
                }
            }
            is TicketsIntent.Rate -> patch(TicketWrite(status = "CLOSED", satisfaction = intent.stars.coerceIn(1, 5)))
            TicketsIntent.Reopen -> patch(TicketWrite(status = "OPEN"))
        }
    }

    private fun patch(body: TicketWrite) {
        val t = _state.value.open ?: return
        busy {
            api.updateTicket(t.id, t.version, body)
            _state.update { it.copy(open = api.ticket(t.id)) }
        }
    }

    private fun busy(block: suspend () -> Unit) {
        _state.update { it.copy(busy = true, error = null) }
        guard {
            block()
            _state.update { it.copy(busy = false) }
        }
    }

    private fun guard(block: suspend () -> Unit) {
        scope.launch {
            try {
                block()
            } catch (e: ApiException) {
                _state.update { it.copy(loading = false, busy = false, error = e.code) }
            } catch (_: IOException) {
                _state.update { it.copy(loading = false, busy = false, error = "network") }
            }
        }
    }
}
