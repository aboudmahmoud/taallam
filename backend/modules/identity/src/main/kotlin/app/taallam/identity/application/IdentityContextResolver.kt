package app.taallam.identity.application

import app.taallam.identity.ScopeDataProvider
import app.taallam.identity.domain.ScopeType
import app.taallam.identity.infrastructure.RoleAssignmentRepository
import app.taallam.identity.infrastructure.RoleRepository
import app.taallam.identity.infrastructure.SessionRepository
import app.taallam.identity.infrastructure.UserRepository
import app.taallam.platform.context.AccessScope
import app.taallam.platform.security.ContextResolver
import app.taallam.platform.security.ResolvedContext
import org.springframework.beans.factory.ObjectProvider
import org.springframework.transaction.annotation.Transactional
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap

/**
 * Resolves permissions and data scope for (session, assignment). Results are cached for a few seconds, so revoking a
 * session or a role takes effect within [ttlSeconds] even across instances.
 */
open class IdentityContextResolver(
    private val sessions: SessionRepository,
    private val assignments: RoleAssignmentRepository,
    private val roles: RoleRepository,
    private val users: UserRepository,
    private val scopeData: ObjectProvider<ScopeDataProvider>,
    private val clock: Clock,
    private val tenancy: app.taallam.tenancy.TenancyApi,
    private val ttlSeconds: Long = 15,
) : ContextResolver {
    private data class Key(val tenantId: UUID, val userId: UUID, val assignmentId: UUID?, val sessionId: UUID?)
    private data class Entry(val value: ResolvedContext?, val expires: Instant)

    private val cache = ConcurrentHashMap<Key, Entry>()

    open fun invalidateAll() = cache.clear()

    override fun resolve(tenantId: UUID, userId: UUID, assignmentId: UUID?, sessionId: UUID?): ResolvedContext? {
        val key = Key(tenantId, userId, assignmentId, sessionId)
        val now = clock.instant()
        cache[key]?.takeIf { it.expires.isAfter(now) }?.let { return it.value }
        val value = load(userId, assignmentId, sessionId, now)
        if (cache.size > 50_000) cache.clear()
        cache[key] = Entry(value, now.plusSeconds(ttlSeconds))
        return value
    }

    @Transactional(readOnly = true)
    open fun load(userId: UUID, assignmentId: UUID?, sessionId: UUID?, now: Instant): ResolvedContext? {
        if (sessionId != null) {
            val session = sessions.findById(sessionId).orElse(null) ?: return null
            if (!session.isValid(now) || session.userId != userId) return null
        }
        val user = users.findById(userId).orElse(null) ?: return null
        if (user.isDeleted || user.status.name == "DISABLED") return null
        if (assignmentId == null) return ResolvedContext(emptySet(), AccessScope.Self(user.personId))
        val assignment = assignments.findById(assignmentId).orElse(null) ?: return null
        if (assignment.userId != userId || !assignment.isActiveOn(LocalDate.now(clock))) return null
        val role = roles.findById(assignment.roleId).orElse(null)?.takeIf { !it.isDeleted } ?: return null
        val provider = scopeData.ifAvailable
        val scope = when (assignment.scopeType) {
            ScopeType.TENANT -> AccessScope.Tenant
            ScopeType.BRANCH -> AccessScope.Branches(setOfNotNull(assignment.scopeId))
            ScopeType.DEPARTMENT -> assignment.scopeId?.let { d ->
                AccessScope.Department(provider?.departmentBranches(d) ?: emptySet(), provider?.departmentSubjects(d) ?: emptySet())
            } ?: AccessScope.None
            // The person a scope refers to: the assignment's scopeId when set (a teacher who is also a parent has one
            // user but two persons), else the user's own person.
            ScopeType.ASSIGNMENTS -> (assignment.scopeId ?: user.personId)?.let { AccessScope.Assignments(it) } ?: AccessScope.None
            ScopeType.CHILDREN -> AccessScope.Children((assignment.scopeId ?: user.personId)?.let { provider?.childrenOfGuardian(it) } ?: emptySet())
            ScopeType.SELF -> AccessScope.Self(assignment.scopeId ?: user.personId)
        }
        // Only the platform's own tenant can hold platform permissions, whatever a role says.
        val platform = role.permissions.any { it.startsWith("platform:") } && tenancy.tenantInfo(user.tenantId!!)?.code == app.taallam.tenancy.TenancyApi.PLATFORM_CODE
        return ResolvedContext(role.permissions.filter { platform || !it.startsWith("platform:") }.toSet(), scope)
    }
}
