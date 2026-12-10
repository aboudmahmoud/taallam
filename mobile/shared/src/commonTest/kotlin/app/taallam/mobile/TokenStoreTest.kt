package app.taallam.mobile

import app.taallam.mobile.api.TokenResponse
import app.taallam.mobile.auth.TokenStore
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.delay
import kotlinx.coroutines.test.runTest
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertFalse
import kotlin.test.assertNull
import kotlin.time.Clock
import kotlin.time.Duration.Companion.minutes
import kotlin.time.Instant

class TokenStoreTest {
    private class ManualClock(var now: Instant) : Clock {
        override fun now(): Instant = now
    }

    private fun pair(n: Int) = TokenResponse("a$n", "r$n", 600)

    @Test
    fun expiredTokenRefreshesOnceForConcurrentCallers() = runTest {
        val clock = ManualClock(Instant.fromEpochSeconds(0))
        val store = TokenStore(clock)
        store.save("demo", pair(1))
        clock.now += 11.minutes
        var calls = 0
        val refresh: suspend (String, String) -> TokenResponse? = { tenant, rt ->
            calls++
            assertEquals("demo" to "r1", tenant to rt)
            delay(10)
            pair(2)
        }
        val results = List(5) { async { store.accessToken(refresh) } }.awaitAll()
        assertEquals(List(5) { "a2" }, results)
        assertEquals(1, calls)
    }

    @Test
    fun rejectedRefreshSignsOut() = runTest {
        val clock = ManualClock(Instant.fromEpochSeconds(0))
        val store = TokenStore(clock)
        store.save("demo", pair(1))
        clock.now += 1.minutes * 60
        assertNull(store.accessToken { _, _ -> null })
        assertFalse(store.signedIn.value)
    }
}
