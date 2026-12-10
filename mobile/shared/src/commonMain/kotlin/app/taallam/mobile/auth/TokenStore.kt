package app.taallam.mobile.auth

import app.taallam.mobile.api.TokenResponse
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlin.time.Clock
import kotlin.time.Duration.Companion.seconds
import kotlin.time.Instant

/** Where a device keeps the session between openings of the app: encrypted by the Android Keystore, or in the iOS Keychain. */
interface SessionVault {
    fun load(): String?

    /** Null forgets it. */
    fun save(value: String?)
}

/**
 * Session tokens (ADR-0013). Refresh is single-flight because refresh tokens are single-use and reuse revokes the session.
 * The access token stays in memory; the refresh token is kept in [vault], so the person signs in once per device.
 */
class TokenStore(private val clock: Clock = Clock.System, private val vault: SessionVault? = null) {
    private val mutex = Mutex()
    private var accessToken: String? = null
    private var refreshToken: String? = null
    private var expiresAt: Instant = Instant.DISTANT_PAST
    private val _signedIn = MutableStateFlow(false)

    var tenantCode: String? = null
        private set

    val signedIn: StateFlow<Boolean> = _signedIn

    init {
        vault?.load()?.split('\n')?.takeIf { it.size == 2 }?.let { (tenant, refresh) ->
            tenantCode = tenant
            refreshToken = refresh
            _signedIn.value = true
        }
    }

    fun save(tenant: String, tokens: TokenResponse) {
        tenantCode = tenant
        accessToken = tokens.accessToken
        refreshToken = tokens.refreshToken
        expiresAt = clock.now() + (tokens.expiresIn - 30).seconds
        vault?.save("$tenant\n${tokens.refreshToken}")
        _signedIn.value = true
    }

    fun clear() {
        accessToken = null
        refreshToken = null
        vault?.save(null)
        _signedIn.value = false
    }

    private fun fresh(): String? = accessToken?.takeIf { clock.now() < expiresAt }

    suspend fun accessToken(refresher: suspend (String, String) -> TokenResponse?): String? =
        fresh() ?: if (refresh(refresher, stale = accessToken)) accessToken else null

    /** Refreshes unless another caller already replaced [stale] meanwhile. */
    suspend fun refresh(refresh: suspend (String, String) -> TokenResponse?, stale: String?): Boolean = mutex.withLock {
        if (accessToken != stale && fresh() != null) return@withLock true
        val rt = refreshToken ?: return@withLock false
        val tenant = tenantCode ?: return@withLock false
        val pair = refresh(tenant, rt)
        if (pair == null) {
            clear()
            false
        } else {
            save(tenant, pair)
            true
        }
    }
}
