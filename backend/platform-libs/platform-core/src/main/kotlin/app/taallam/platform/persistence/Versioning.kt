package app.taallam.platform.persistence

import org.springframework.dao.OptimisticLockingFailureException

/** Optimistic concurrency with `If-Match` (docs/05-api-design.md): the header carries the version the client last read. */
object Versioning {
    /** Parses `"3"`, `W/"3"` or `3`. Returns null when absent; rejects malformed values. */
    fun parse(ifMatch: String?): Long? {
        if (ifMatch.isNullOrBlank() || ifMatch.trim() == "*") return null
        return ifMatch.trim().removePrefix("W/").trim('"').toLongOrNull() ?: throw IllegalArgumentException("If-Match must carry a version number")
    }

    /** Throws (→ 412 stale-version) when the client's version is not the stored one. */
    fun check(entity: AuditedEntity, ifMatch: String?) {
        val expected = parse(ifMatch) ?: return
        if (expected != entity.version) throw OptimisticLockingFailureException("Version $expected is stale; current is ${entity.version}")
    }
}
