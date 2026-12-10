package app.taallam.platform.sync

import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.RequiresPermission
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.time.Instant
import java.util.UUID

@Configuration(proxyBeanMethods = false)
class SyncConfig {
    @Bean
    fun syncService(collections: List<SyncCollection>, handlers: List<SyncOpHandler>, jdbc: JdbcTemplate, tx: TenantTransactions, json: JsonMapper) =
        SyncService(collections, handlers, jdbc, tx, json)

    @Bean
    fun syncOpPurger(jdbc: JdbcTemplate) = SyncOpPurger(jdbc)
}

/**
 * Drops sync op outcomes after 30 days (ADR-0006) and idempotency keys after 24 hours. The delete-only retention
 * policies (V0003) allow this across tenants, for expired rows only.
 */
open class SyncOpPurger(private val jdbc: JdbcTemplate) {
    @Scheduled(cron = "\${taallam.sync.purge-cron:0 30 3 * * *}")
    open fun purge() {
        jdbc.update("delete from platform.sync_op where created_at < now() - interval '30 days'")
        jdbc.update("delete from platform.idempotency_key where created_at < now() - interval '24 hours'")
    }
}

data class SyncOpBody(val opId: UUID, val type: String, val payload: JsonNode, val baseVersion: Long? = null, val createdAt: Instant)

@RestController
class SyncController(private val sync: SyncService) {
    @GetMapping("/api/v1/sync/{collection}")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun pull(@PathVariable collection: String, @RequestParam(required = false) since: String?, @RequestParam(defaultValue = "200") limit: Int) =
        sync.pull(collection, since, limit)

    @PostMapping("/api/v1/sync/ops")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun push(@RequestBody ops: List<SyncOpBody>) = sync.push(ops.map { SyncOpCommand(it.opId, it.type, it.payload, it.baseVersion, it.createdAt) })
}
