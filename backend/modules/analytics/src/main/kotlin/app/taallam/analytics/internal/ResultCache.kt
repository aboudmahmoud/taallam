package app.taallam.analytics.internal

import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import com.github.benmanes.caffeine.cache.Caffeine
import org.springframework.beans.factory.annotation.Value
import org.springframework.stereotype.Component
import java.time.Duration
import java.util.UUID

/**
 * Keeps the result of a heavy report for a short time (`taallam.analytics.result-cache`, 30 seconds by default), shared by
 * the people of one institution whose scope and permissions are the same: they would get the same answer. People who ask
 * for a report that is being computed wait for it instead of computing it again. A result may therefore be that much behind.
 *
 * The whole scope and every permission are part of the key, so a result never reaches somebody whose own request could
 * have been refused or narrower. Refusals are not kept. Each server keeps its own results.
 */
@Component
class ResultCache(@Value("\${taallam.analytics.result-cache:PT30S}") ttl: Duration) {
    private data class Key(val tenant: UUID, val scope: AccessScope, val permissions: Set<String>, val report: String, val args: List<Any?>)

    private val results = Caffeine.newBuilder().expireAfterWrite(ttl).maximumSize(2_000).build<Key, Any>()

    @Suppress("UNCHECKED_CAST")
    fun <T : Any> get(report: String, vararg args: Any?, compute: () -> T): T {
        val ctx = TaallamContext.require()
        return results.get(Key(ctx.requireTenant(), ctx.scope, ctx.permissions, report, args.toList())) { compute() } as T
    }

    /** Forgets what is kept for an institution, after its figures were rebuilt. */
    fun clear(tenant: UUID) {
        results.asMap().keys.removeIf { it.tenant == tenant }
    }
}
