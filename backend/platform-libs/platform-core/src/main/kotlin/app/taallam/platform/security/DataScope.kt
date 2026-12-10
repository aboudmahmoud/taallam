package app.taallam.platform.security

import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import java.util.UUID

/**
 * Turns the caller's data scope (docs/02-permission-matrix.md §3) into the sets a repository filters on.
 * `null` means "no restriction"; an empty set means "nothing". Scopes that depend on module data (teacher's classes)
 * are resolved by the module through [teacherClasses].
 */
data class ScopeFilter(val branchIds: Set<UUID>?, val studentIds: Set<UUID>?, val classIds: Set<UUID>?) {
    val isNothing: Boolean get() = branchIds?.isEmpty() == true || studentIds?.isEmpty() == true || classIds?.isEmpty() == true

    companion object {
        val ALL = ScopeFilter(null, null, null)
        val NONE = ScopeFilter(emptySet(), null, null)
    }
}

object DataScope {
    /** Student-centric filter for the current request. */
    fun students(teacherClasses: (UUID) -> Set<UUID>): ScopeFilter = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> ScopeFilter.ALL
        is AccessScope.Branches -> ScopeFilter(s.branchIds, null, null)
        is AccessScope.Department -> ScopeFilter(s.branchIds, null, null)
        is AccessScope.Assignments -> ScopeFilter(null, null, teacherClasses(s.teacherId))
        is AccessScope.Children -> ScopeFilter(null, s.studentIds, null)
        is AccessScope.Self -> ScopeFilter(null, setOfNotNull(s.personId), null)
        AccessScope.None -> ScopeFilter.NONE
    }

    /** Branch-centric filter (staff, classes, admissions). Person-level scopes see their own branch data only via other rules. */
    fun branches(): Set<UUID>? = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> null
        is AccessScope.Branches -> s.branchIds
        is AccessScope.Department -> s.branchIds
        else -> null
    }

    /** Throws (as 404, never revealing existence) when [branchId] is outside a branch-limited scope. */
    fun requireBranch(branchId: UUID) {
        val allowed = branches() ?: return
        if (branchId !in allowed) throw app.taallam.kernel.NotFoundException("Branch", branchId)
    }
}
