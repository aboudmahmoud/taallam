package app.taallam.attendance

import java.time.LocalDate
import java.util.UUID

/** Public interface of the attendance module (M8/M9) for payroll. Dates are inclusive. */
interface AttendanceApi {
    /** Attendance sessions each teacher (staff id) took in the range: the delivered-session count for per-session pay. */
    fun sessionsTaught(from: LocalDate, to: LocalDate): Map<UUID, Int>

    /** The days each staff member was recorded ABSENT in the range (ON_LEAVE is paid and not included). */
    fun staffAbsences(from: LocalDate, to: LocalDate): Map<UUID, Set<LocalDate>>

    /** Recorded days per status (PRESENT, LATE, ABSENT, ON_LEAVE) of one staff member in the range (teacher punctuality). */
    fun staffStatusCounts(staffId: UUID, from: LocalDate, to: LocalDate): Map<String, Int>
}
