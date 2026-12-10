package app.taallam.audit

import app.taallam.kernel.Ids
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.RequiresPermission
import app.taallam.platform.web.Page
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneOffset
import java.util.UUID

/** Append-only audit log (M35). The application role may insert and read but never update or delete. */
@Component
class JdbcAuditTrail(private val jdbc: JdbcTemplate, private val json: JsonMapper) : AuditTrail {
    override fun record(action: String, entityType: String, entityId: UUID?, before: Map<String, Any?>?, after: Map<String, Any?>?) {
        val ctx = TaallamContext.current()
        val tenant = ctx?.tenantId ?: return // platform-level actions without a tenant are logged by the platform module
        jdbc.update(
            """insert into audit.audit_event(id, tenant_id, actor_user_id, support_session_id, action, entity_type, entity_id, before, after, request_id, at)
               values (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?)""",
            Ids.newId(), tenant, ctx.userId, ctx.supportSessionId, action, entityType, entityId,
            before?.let { json.writeValueAsString(it) }, after?.let { json.writeValueAsString(it) }, ctx.requestId, Timestamp.from(Instant.now()),
        )
    }
}

data class AuditEventView(
    val id: UUID, val at: Instant, val actorId: UUID?, val supportSessionId: UUID?, val action: String, val entityType: String,
    val entityId: UUID?, val before: Map<String, Any?>?, val after: Map<String, Any?>?, val requestId: String?,
)

@RestController
class AuditController(private val jdbc: JdbcTemplate, private val json: JsonMapper) {
    @GetMapping("/api/v1/audit-events")
    @RequiresPermission("common:audit:view")
    fun search(
        @RequestParam(required = false) actorId: UUID?,
        @RequestParam(required = false) entityType: String?,
        @RequestParam(required = false) entityId: UUID?,
        @RequestParam(required = false) action: String?,
        @RequestParam(required = false) from: LocalDate?,
        @RequestParam(required = false) to: LocalDate?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(defaultValue = "50") limit: Int,
    ): Page<AuditEventView> {
        val n = limit.coerceIn(1, 200)
        val args = mutableListOf<Any>()
        val where = StringBuilder("where 1=1")
        actorId?.let { where.append(" and actor_user_id = ?"); args += it }
        entityType?.let { where.append(" and entity_type = ?"); args += it }
        entityId?.let { where.append(" and entity_id = ?"); args += it }
        action?.let { where.append(" and action = ?"); args += it }
        from?.let { where.append(" and at >= ?"); args += Timestamp.from(it.atStartOfDay().toInstant(ZoneOffset.UTC)) }
        to?.let { where.append(" and at < ?"); args += Timestamp.from(it.plusDays(1).atStartOfDay().toInstant(ZoneOffset.UTC)) }
        cursor?.let { where.append(" and id < ?"); args += UUID.fromString(it) }
        args += n + 1
        val rows = jdbc.query(
            "select id, at, actor_user_id, support_session_id, action, entity_type, entity_id, before::text b, after::text a, request_id from audit.audit_event $where order by id desc limit ?",
            { rs, _ ->
                AuditEventView(
                    rs.getObject("id", UUID::class.java), rs.getTimestamp("at").toInstant(), rs.getObject("actor_user_id", UUID::class.java),
                    rs.getObject("support_session_id", UUID::class.java), rs.getString("action"), rs.getString("entity_type"),
                    rs.getObject("entity_id", UUID::class.java), rs.getString("b")?.let { json.readValue<Map<String, Any?>>(it) },
                    rs.getString("a")?.let { json.readValue<Map<String, Any?>>(it) }, rs.getString("request_id"),
                )
            },
            *args.toTypedArray(),
        )
        return Page(rows.take(n), if (rows.size > n) rows[n - 1].id.toString() else null)
    }
}
