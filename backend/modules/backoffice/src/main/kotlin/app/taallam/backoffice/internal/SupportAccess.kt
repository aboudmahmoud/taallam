package app.taallam.backoffice.internal

import app.taallam.identity.IdentityApi
import app.taallam.identity.SupportToken
import app.taallam.identity.SupportTokens
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.SupportAccessResolver
import app.taallam.tenancy.TenantAdministration
import jakarta.servlet.http.HttpServletRequest
import jakarta.servlet.http.HttpServletResponse
import org.springframework.beans.factory.ObjectProvider
import org.springframework.context.annotation.Configuration
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.web.servlet.HandlerInterceptor
import org.springframework.web.servlet.config.annotation.InterceptorRegistry
import org.springframework.web.servlet.config.annotation.WebMvcConfigurer
import java.sql.ResultSet
import java.sql.Timestamp
import java.time.Instant
import java.util.UUID

data class SupportRequestBody(val tenantId: UUID, val reason: String, val durationMinutes: Int)
data class SupportDecision(val decision: String, val comment: String? = null)

data class SupportSessionDto(
    val id: UUID, val tenantId: UUID, val platformUserId: UUID, val operatorName: String, val reason: String, val durationMinutes: Int, val status: String,
    val approvedBy: UUID?, val requestedAt: Instant, val startsAt: Instant?, val endsAt: Instant?,
)

/**
 * Support access with consent (R33.3). An operator asks; someone of the institution who holds `tenancy:support:consent`
 * approves, and only then can the operator open the institution, for the minutes agreed, with a token that is checked
 * against this table on every request. The institution can end it at any moment.
 */
@Service
class SupportAccessService(
    private val jdbc: JdbcTemplate,
    private val platform: PlatformContext,
    private val tenants: TenantAdministration,
    private val tokens: SupportTokens,
    private val identity: IdentityApi,
    private val notifications: NotificationApi,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
) : SupportAccessResolver {
    private fun row(rs: ResultSet): SupportSessionDto {
        val ends = rs.getTimestamp("ends_at")?.toInstant()
        val status = rs.getString("status").let { if (it == "APPROVED") (if (ends!!.isAfter(platform.now())) "ACTIVE" else "EXPIRED") else it }
        return SupportSessionDto(
            rs.getObject("id", UUID::class.java), rs.getObject("tenant_id", UUID::class.java), rs.getObject("operator_user_id", UUID::class.java), rs.getString("operator_name"),
            rs.getString("reason"), rs.getInt("duration_minutes"), status, if (rs.getString("status") == "REJECTED") null else rs.getObject("decided_by", UUID::class.java),
            rs.getTimestamp("requested_at").toInstant(), rs.getTimestamp("starts_at")?.toInstant(), ends,
        )
    }

    private fun find(id: UUID): SupportSessionDto? = jdbc.query("select * from backoffice.support_session where id = ?", { rs, _ -> row(rs) }, id).firstOrNull()

    /** An institution sees the requests about itself, an operator their platform's (the row policies decide). */
    fun list(): List<SupportSessionDto> = tx.newTransaction {
        jdbc.query("select * from backoffice.support_session order by requested_at desc limit 200") { rs, _ -> row(rs) }
    }

    fun request(b: SupportRequestBody): SupportSessionDto {
        platform.requireOperator()
        val reason = b.reason.trim()
        if (reason.length < 10 || reason.length > 500) throw DomainException("reason-required", "Explain the reason in 10 to 500 characters")
        if (b.durationMinutes !in 5..240) throw DomainException("invalid-duration", "Between 5 and 240 minutes")
        tenants.summary(b.tenantId) ?: throw NotFoundException("Tenant", b.tenantId)
        val ctx = TaallamContext.require()
        val me = ctx.requireUser()
        val id = Ids.newId()
        val name = tx.newTransaction { identity.displayName(me) } ?: "Support"
        tx.newTransaction {
            jdbc.update(
                """insert into backoffice.support_session (id, tenant_id, operator_tenant_id, operator_user_id, operator_name, reason, duration_minutes, status, requested_at)
                   values (?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)""",
                id, b.tenantId, ctx.requireTenant(), me, name, reason, b.durationMinutes, Timestamp.from(platform.now()),
            )
            audit.record("support-access.request", "SupportSession", id, after = mapOf("tenantId" to b.tenantId, "reason" to reason))
        }
        tx.asSystem(b.tenantId) {
            audit.record("support-access.requested", "SupportSession", id, after = mapOf("operator" to name, "reason" to reason, "minutes" to b.durationMinutes))
            notifications.notify(
                NotificationRequest(
                    identity.usersWithRoles(setOf("owner"), null), "platform.support-requested", NotificationCategory.SYSTEM,
                    mapOf("operator" to name, "reason" to reason, "minutes" to b.durationMinutes.toString()), "support-request:$id", deepLink = "/support-access",
                ),
            )
        }
        return tx.newTransaction { find(id)!! }
    }

    private fun decideOwn(id: UUID): SupportSessionDto {
        val s = find(id)
        // An operator must not approve their own request, even from a platform role that carries the permission.
        if (s == null || s.tenantId != TaallamContext.require().requireTenant()) throw NotFoundException("SupportSession", id)
        return s
    }

    fun decide(id: UUID, d: SupportDecision): SupportSessionDto = tx.newTransaction {
        val s = decideOwn(id)
        if (s.status != "PENDING") throw ConflictException("already-decided", "The request was already decided")
        val approve = when (d.decision) { "APPROVE" -> true; "REJECT", "RETURN" -> false; else -> throw DomainException("invalid-decision", "APPROVE or REJECT") }
        val now = platform.now()
        jdbc.update(
            "update backoffice.support_session set status = ?, decided_by = ?, decision_comment = ?, starts_at = ?, ends_at = ? where id = ? and status = 'PENDING'",
            if (approve) "APPROVED" else "REJECTED", TaallamContext.require().requireUser(), d.comment?.trim()?.take(500), if (approve) Timestamp.from(now) else null,
            if (approve) Timestamp.from(now.plusSeconds(s.durationMinutes * 60L)) else null, id,
        )
        audit.record(if (approve) "support-access.approve" else "support-access.reject", "SupportSession", id, after = mapOf("operator" to s.operatorName, "minutes" to s.durationMinutes))
        find(id)!!
    }

    fun revoke(id: UUID): SupportSessionDto = tx.newTransaction {
        val s = decideOwn(id)
        if (s.status != "ACTIVE") throw ConflictException("not-active", "Support access is not active")
        jdbc.update("update backoffice.support_session set status = 'REVOKED', ends_at = ? where id = ?", Timestamp.from(platform.now()), id)
        audit.record("support-access.revoke", "SupportSession", id, after = mapOf("operator" to s.operatorName))
        find(id)!!
    }

    /** Opens the institution for the operator who asked. Each call is recorded where the institution can see it. */
    fun open(id: UUID): SupportToken {
        platform.requireOperator()
        val me = TaallamContext.require().requireUser()
        val s = tx.newTransaction { find(id) }?.takeIf { it.platformUserId == me } ?: throw NotFoundException("SupportSession", id)
        when (s.status) {
            "ACTIVE" -> Unit
            "PENDING" -> throw app.taallam.kernel.ForbiddenException("consent-required", "The institution has not approved this request yet")
            else -> throw app.taallam.kernel.ForbiddenException("support-access-ended", "This support access is ${s.status.lowercase()}")
        }
        tx.inContext(app.taallam.platform.context.RequestContext(s.tenantId, me, supportSessionId = id)) {
            audit.record("support-access.open", "SupportSession", id, after = mapOf("operator" to s.operatorName))
        }
        return tokens.issue(me, s.tenantId, id, s.endsAt!!, platform.now())
    }

    override fun permissions(tenantId: UUID, supportSessionId: UUID, operatorUserId: UUID): Set<String>? {
        val active = tx.newTransaction {
            jdbc.queryForObject(
                "select count(*) from backoffice.support_session where id = ? and tenant_id = ? and operator_user_id = ? and status = 'APPROVED' and starts_at <= ? and ends_at > ?",
                Int::class.java, supportSessionId, tenantId, operatorUserId, Timestamp.from(platform.now()), Timestamp.from(platform.now()),
            ) == 1
        }
        return if (active) tokens.permissions() else null
    }
}

/**
 * Writes every request made under support access to the institution's audit log (R33.3), reads included and refusals
 * too. It records the path, not the query: a search may contain a child's name.
 */
class SupportRequestAudit(private val audit: AuditTrail) : HandlerInterceptor {
    override fun afterCompletion(request: HttpServletRequest, response: HttpServletResponse, handler: Any, ex: Exception?) {
        val ctx = TaallamContext.current() ?: return
        val session = ctx.supportSessionId ?: return
        audit.record("support-access.request-made", "SupportSession", session, after = mapOf("method" to request.method, "path" to request.requestURI.take(300), "status" to response.status))
    }
}

@Configuration(proxyBeanMethods = false)
class SupportAuditConfig(private val audit: ObjectProvider<AuditTrail>) : WebMvcConfigurer {
    override fun addInterceptors(registry: InterceptorRegistry) {
        // First in the chain, so requests the permission check refuses are recorded too.
        registry.addInterceptor(object : HandlerInterceptor {
            private val delegate by lazy { SupportRequestAudit(audit.getObject()) }
            override fun afterCompletion(request: HttpServletRequest, response: HttpServletResponse, handler: Any, ex: Exception?) = delegate.afterCompletion(request, response, handler, ex)
        }).addPathPatterns("/api/**").order(org.springframework.core.Ordered.HIGHEST_PRECEDENCE)
    }
}
