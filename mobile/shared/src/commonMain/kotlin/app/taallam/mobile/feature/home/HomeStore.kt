package app.taallam.mobile.feature.home

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.Me
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.api.UserSession
import app.taallam.mobile.offline.LocalStore
import kotlinx.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.serialization.json.Json

data class HomeState(
    val loading: Boolean = true,
    val me: Me? = null,
    val sessions: List<UserSession> = emptyList(),
    val error: String? = null,
)

sealed interface HomeIntent {
    data object Load : HomeIntent
    data class RevokeSession(val id: String) : HomeIntent
    data object Logout : HomeIntent
}

/** The signed-in person. Their profile is kept on the device ([local]), so the app opens without a connection. */
class HomeStore(private val api: TaallamApi, private val scope: CoroutineScope, private val local: LocalStore? = null) {
    private val json = Json { ignoreUnknownKeys = true }
    private val _state = MutableStateFlow(HomeState(me = local?.read("me")?.let { runCatching { json.decodeFromString<Me>(it) }.getOrNull() }))
    val state: StateFlow<HomeState> = _state

    fun dispatch(intent: HomeIntent) {
        when (intent) {
            HomeIntent.Load -> guard {
                val me = api.me()
                local?.write("me", json.encodeToString(me))
                val sessions = api.sessions()
                _state.update { HomeState(loading = false, me = me, sessions = sessions) }
            }
            is HomeIntent.RevokeSession -> guard {
                api.revokeSession(intent.id)
                _state.update { s -> s.copy(sessions = s.sessions.filterNot { it.id == intent.id }) }
            }
            HomeIntent.Logout -> scope.launch { api.logout() }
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
