package app.taallam.kernel

import java.time.LocalDate
import java.time.temporal.ChronoUnit

/** Inclusive date range. */
data class DateRange(val start: LocalDate, val endInclusive: LocalDate) {
    init {
        require(!endInclusive.isBefore(start)) { "Range end $endInclusive is before start $start" }
    }

    operator fun contains(date: LocalDate): Boolean = !date.isBefore(start) && !date.isAfter(endInclusive)

    fun overlaps(other: DateRange): Boolean = !other.start.isAfter(endInclusive) && !other.endInclusive.isBefore(start)

    fun encloses(other: DateRange): Boolean = other.start in this && other.endInclusive in this

    val days: Long get() = ChronoUnit.DAYS.between(start, endInclusive) + 1

    fun dates(): Sequence<LocalDate> = generateSequence(start) { it.plusDays(1) }.takeWhile { !it.isAfter(endInclusive) }
}
