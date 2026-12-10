package app.taallam.mobile.feature.notifications

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.MarkRead
import app.taallam.mobile.api.NotificationItem
import app.taallam.mobile.api.TaallamApi
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException

data class NotificationsState(
    val loading: Boolean = false,
    val items: List<NotificationItem> = emptyList(),
    val unread: Int = 0,
    val error: String? = null,
)

sealed interface NotificationsIntent {
    data object Load : NotificationsIntent
    data class Read(val id: String) : NotificationsIntent
    data object ReadAll : NotificationsIntent
}

/** The in-app inbox (R10.3): absence alerts for parents, cover lessons for teachers, and the rest. */
class NotificationsStore(private val api: TaallamApi, private val scope: CoroutineScope) {
    private val _state = MutableStateFlow(NotificationsState())
    val state: StateFlow<NotificationsState> = _state

    fun dispatch(intent: NotificationsIntent) {
        when (intent) {
            NotificationsIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                guard {
                    val page = api.notifications()
                    _state.value = NotificationsState(items = page.items, unread = page.unreadCount)
                }
            }
            is NotificationsIntent.Read -> guard {
                if (_state.value.items.any { it.id == intent.id && it.readAt == null }) {
                    api.markRead(MarkRead(ids = listOf(intent.id)))
                    _state.update { s ->
                        s.copy(items = s.items.map { if (it.id == intent.id) it.copy(readAt = "now") else it }, unread = (s.unread - 1).coerceAtLeast(0))
                    }
                }
            }
            NotificationsIntent.ReadAll -> guard {
                api.markRead(MarkRead(all = true))
                _state.update { s -> s.copy(items = s.items.map { if (it.readAt == null) it.copy(readAt = "now") else it }, unread = 0) }
            }
        }
    }

    private fun guard(block: suspend () -> Unit) {
        scope.launch {
            try {
                block()
            } catch (e: ApiException) {
                _state.update { it.copy(loading = false, error = e.code) }
            } catch (e: IOException) {
                _state.update { it.copy(loading = false, error = "network") }
            }
        }
    }
}
