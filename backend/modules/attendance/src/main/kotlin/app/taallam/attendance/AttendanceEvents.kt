package app.taallam.attendance

import app.taallam.kernel.DomainEvent
import app.taallam.kernel.Ids
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/** One student's status in a recorded session. */
data class RecordedStatus(val studentId: UUID, val status: String, val minutesLate: Int?)

/**
 * A class attendance session was taken or corrected (R9.1–R9.3). It carries the whole session as it now stands, so a
 * consumer replaces what it held for [sessionId]; replaying the events in order gives the current state.
 */
data class AttendanceRecorded(
    override val tenantId: UUID,
    val sessionId: UUID,
    val branchId: UUID,
    val classSectionId: UUID,
    val onDate: LocalDate,
    val periodNo: Int?,
    val subjectId: UUID?,
    val teacherId: UUID?,
    val records: List<RecordedStatus>,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "AttendanceSession"
    override val aggregateId = sessionId
    override val eventType = EVENT_TYPE

    companion object {
        const val EVENT_TYPE = "attendance.recorded"
    }
}
