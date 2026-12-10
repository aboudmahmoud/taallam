package app.taallam.platform.security

import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.RequestContext
import app.taallam.platform.context.TaallamContext
import jakarta.servlet.FilterChain
import jakarta.servlet.http.HttpServletRequest
import jakarta.servlet.http.HttpServletResponse
import org.slf4j.MDC
import org.springframework.security.core.context.SecurityContextHolder
import org.springframework.security.oauth2.server.resource.authentication.JwtAuthenticationToken
import org.springframework.web.filter.OncePerRequestFilter
import java.util.Locale
import java.util.UUID

/** Resolved permissions and data scope for an active role assignment. Implemented by the identity module. */
interface ContextResolver {
    fun resolve(tenantId: UUID, userId: UUID, assignmentId: UUID?, sessionId: UUID?): ResolvedContext?
}

data class ResolvedContext(val permissions: Set<String>, val scope: AccessScope)

/**
 * Permissions of a platform operator inside a tenant that consented to support access (R33.3), or null when the session
 * is unknown, expired or revoked. Asked on every request, so revoking consent works at once. Implemented by the platform console.
 */
fun interface SupportAccessResolver {
    fun permissions(tenantId: UUID, supportSessionId: UUID, operatorUserId: UUID): Set<String>?
}

/** Resolves a tenant from a public tenant code (header `X-Tenant-Code`). Implemented by the tenancy module. */
fun interface TenantCodeResolver {
    fun tenantIdFor(code: String): UUID?
}

/**
 * Builds the [RequestContext] after JWT authentication: tenant `tid`, user `sub`, role assignment `ctx`, session `sid`.
 * Clears it after the request. Logs carry tenant and request ids through MDC.
 */
class ContextPopulatingFilter(
    private val contextResolver: ContextResolver,
    private val tenantCodeResolver: TenantCodeResolver?,
    private val supportAccess: SupportAccessResolver? = null,
) : OncePerRequestFilter() {

    override fun doFilterInternal(request: HttpServletRequest, response: HttpServletResponse, chain: FilterChain) {
        val requestId = request.getHeader("X-Request-Id")?.take(64) ?: UUID.randomUUID().toString()
        response.setHeader("X-Request-Id", requestId)
        val locale = request.getHeader("Accept-Language")?.let { if (it.lowercase().startsWith("en")) Locale.ENGLISH else null }
            ?: Locale.forLanguageTag("ar")
        val auth = SecurityContextHolder.getContext().authentication
        val ctx = if (auth is JwtAuthenticationToken) {
            val jwt = auth.token
            val tenantId = jwt.getClaimAsString("tid")?.let(UUID::fromString)
            val userId = UUID.fromString(jwt.subject)
            val assignmentId = jwt.getClaimAsString("ctx")?.let(UUID::fromString)
            val sessionId = jwt.getClaimAsString("sid")?.let(UUID::fromString)
            val supportSessionId = jwt.getClaimAsString("ssid")?.let(UUID::fromString)
            val resolved = tenantId?.let { t ->
                TaallamContext.runWith(RequestContext(t)) {
                    if (supportSessionId != null) supportAccess?.permissions(t, supportSessionId, userId)?.let { ResolvedContext(it, AccessScope.Tenant) }
                    else contextResolver.resolve(t, userId, assignmentId, sessionId)
                }
            }
            if (tenantId != null && resolved == null) {
                // Session revoked or assignment withdrawn: treat as unauthenticated.
                response.sendError(HttpServletResponse.SC_UNAUTHORIZED)
                return
            }
            RequestContext(
                tenantId = tenantId,
                userId = userId,
                assignmentId = assignmentId,
                sessionId = sessionId,
                permissions = resolved?.permissions ?: emptySet(),
                scope = resolved?.scope ?: AccessScope.None,
                locale = locale,
                requestId = requestId,
                supportSessionId = supportSessionId,
            )
        } else {
            val tenantId = request.getHeader("X-Tenant-Code")?.let { code -> tenantCodeResolver?.tenantIdFor(code) }
            RequestContext(tenantId = tenantId, locale = locale, requestId = requestId)
        }
        TaallamContext.set(ctx)
        MDC.put("requestId", requestId)
        ctx.tenantId?.let { MDC.put("tenantId", it.toString()) }
        ctx.userId?.let { MDC.put("userId", it.toString()) }
        try {
            chain.doFilter(request, response)
        } finally {
            TaallamContext.clear()
            MDC.remove("requestId"); MDC.remove("tenantId"); MDC.remove("userId")
        }
    }
}
