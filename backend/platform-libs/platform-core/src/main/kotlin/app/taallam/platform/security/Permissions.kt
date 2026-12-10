package app.taallam.platform.security

import app.taallam.platform.context.TaallamContext

/**
 * Declares the permission a REST handler requires (`module:resource:action`). Every controller method must carry it;
 * the architecture test enforces this. Use [PUBLIC] or [AUTHENTICATED] for open endpoints.
 */
@Target(AnnotationTarget.FUNCTION)
@Retention(AnnotationRetention.RUNTIME)
annotation class RequiresPermission(val value: String) {
    companion object {
        const val PUBLIC = "public"
        const val AUTHENTICATED = "authenticated"
    }
}

/** Requires a tenant feature flag (module switched on for the tenant). */
@Target(AnnotationTarget.FUNCTION, AnnotationTarget.CLASS)
@Retention(AnnotationRetention.RUNTIME)
annotation class RequiresFeature(val value: String)

object PermissionMatcher {
    /**
     * Grants support wildcards per segment. A trailing `*` matches the rest (`*`, `grading:*`, `grading:mark:*`);
     * a `*` in the middle matches exactly one segment (`academic:*:view` grants every academic view, nothing else).
     * Platform permissions (`platform:…`) are never covered by `*`: an institution's owner is not a platform operator.
     */
    fun matches(granted: String, required: String): Boolean {
        if (granted == required) return true
        if (required.startsWith("platform:") && !granted.startsWith("platform:")) return false
        if (granted == "*") return true
        val g = granted.split(':')
        val r = required.split(':')
        for (i in g.indices) {
            if (g[i] == "*" && i == g.lastIndex) return r.size > i
            if (i >= r.size) return false
            if (g[i] != "*" && g[i] != r[i]) return false
        }
        return g.size == r.size
    }

    fun anyMatches(granted: Collection<String>, required: String): Boolean = granted.any { matches(it, required) }
}

class AccessDeniedProblem(val permission: String) : RuntimeException("Missing permission $permission")

class FeatureDisabledProblem(val feature: String) : RuntimeException("Feature $feature is disabled")

/** Programmatic check for use inside services (e.g. four-eyes rules). */
object Authz {
    fun require(permission: String) {
        val ctx = TaallamContext.current() ?: throw AccessDeniedProblem(permission)
        if (!PermissionMatcher.anyMatches(ctx.permissions, permission)) throw AccessDeniedProblem(permission)
    }

    fun has(permission: String): Boolean =
        TaallamContext.current()?.let { PermissionMatcher.anyMatches(it.permissions, permission) } ?: false
}

/** Port implemented by the tenancy module. */
fun interface FeatureFlags {
    fun isEnabled(feature: String): Boolean
}
