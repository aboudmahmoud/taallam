package app.taallam.platform.context

import java.util.Locale
import java.util.UUID

/**
 * Who is calling and in which tenant / role context. Populated per request from the access token
 * (or explicitly for jobs and public flows) and cleared afterwards.
 */
data class RequestContext(
    val tenantId: UUID?,
    val userId: UUID? = null,
    val assignmentId: UUID? = null,
    val sessionId: UUID? = null,
    val permissions: Set<String> = emptySet(),
    val scope: AccessScope = AccessScope.None,
    val locale: Locale = Locale.forLanguageTag("ar"),
    val requestId: String? = null,
    val supportSessionId: UUID? = null,
) {
    fun requireTenant(): UUID = tenantId ?: throw IllegalStateException("No tenant in context")
    fun requireUser(): UUID = userId ?: throw IllegalStateException("No user in context")
}

/** Data scope of the active role assignment (docs/02-permission-matrix.md §4). */
sealed interface AccessScope {
    data object None : AccessScope
    data object Platform : AccessScope
    data object Tenant : AccessScope
    data class Branches(val branchIds: Set<UUID>) : AccessScope
    data class Department(val branchIds: Set<UUID>, val subjectIds: Set<UUID>) : AccessScope
    data class Assignments(val teacherId: UUID) : AccessScope
    data class Children(val studentIds: Set<UUID>) : AccessScope
    data class Self(val personId: UUID?) : AccessScope
}

object TaallamContext {
    private val holder = ThreadLocal<RequestContext?>()

    fun current(): RequestContext? = holder.get()

    fun require(): RequestContext = holder.get() ?: throw IllegalStateException("No request context")

    fun tenantIdOrNull(): UUID? = holder.get()?.tenantId

    fun set(ctx: RequestContext?) {
        if (ctx == null) holder.remove() else holder.set(ctx)
    }

    fun clear() = holder.remove()

    /** Runs [block] with [ctx] and restores the previous context afterwards. */
    fun <T> runWith(ctx: RequestContext, block: () -> T): T {
        val previous = holder.get()
        holder.set(ctx)
        try {
            return block()
        } finally {
            if (previous == null) holder.remove() else holder.set(previous)
        }
    }

    /** Runs [block] as a system actor inside [tenantId] (jobs, event consumers, public flows). */
    fun <T> runAsTenant(tenantId: UUID, userId: UUID? = null, block: () -> T): T =
        runWith(RequestContext(tenantId = tenantId, userId = userId, scope = AccessScope.Tenant, permissions = setOf("*")), block)
}
