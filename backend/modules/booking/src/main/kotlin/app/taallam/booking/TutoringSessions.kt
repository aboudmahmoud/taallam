package app.taallam.booking

import app.taallam.kernel.LocalizedText
import java.time.Instant
import java.util.UUID

/** A tutoring session; [learnerIds] are the people holding a confirmed seat. */
data class TutoringSessionInfo(
    val id: UUID, val branchId: UUID, val teacherId: UUID, val title: LocalizedText, val startsAt: Instant, val endsAt: Instant, val learnerIds: List<UUID>,
)

/** Public interface of the booking module for live classes. Call inside a tenant transaction. */
interface TutoringSessions {
    /** A scheduled session, or null. */
    fun session(id: UUID): TutoringSessionInfo?

    /** Sets (or clears) the link learners join through; only learners with a confirmed seat see it. */
    fun setOnlineUrl(id: UUID, url: String?)
}
