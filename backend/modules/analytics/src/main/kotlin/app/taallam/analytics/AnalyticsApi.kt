package app.taallam.analytics

import app.taallam.kernel.LocalizedText
import java.util.UUID

/** Public interface of the analytics module for the platform console. */
interface AnalyticsApi {
    /** Rebuilds a tenant's read models from its events; returns how many were replayed. Long-running: call from a job. */
    fun rebuild(tenantId: UUID, progress: (Int) -> Unit): Int
}

data class PlatformFigure(val key: String, val title: LocalizedText, val value: Long, val unit: String)

/** Implemented by the platform console, which owns the figures of the `platform` dashboard. */
fun interface PlatformFigures {
    /** Throws a not-found error unless the caller is a platform operator. */
    fun figures(): List<PlatformFigure>
}
