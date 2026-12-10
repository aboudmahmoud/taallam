package app.taallam.scheduling

import java.time.LocalDate
import java.time.LocalTime
import java.util.UUID

/** One lesson on a date, from the published timetable with that day's substitution applied. */
data class Lesson(
    val entryId: UUID,
    val periodNo: Int,
    val startsAt: LocalTime,
    val endsAt: LocalTime,
    val subjectId: UUID,
    /** Who teaches it on that date: the substitute when there is one. */
    val teacherId: UUID,
    val regularTeacherId: UUID,
    val classSectionId: UUID?,
    val electiveGroupId: UUID?,
    val roomId: UUID?,
    val substitutionId: UUID?,
)

/** Public interface of the scheduling module (M8) for attendance, calendar consumers and tutoring. */
interface SchedulingApi {
    /** Lessons of a class on [day] (its own lessons; elective lessons belong to their groups). */
    fun lessonsOfClass(classSectionId: UUID, day: LocalDate): List<Lesson>

    /** Lessons a teacher gives on [day], including substitutions they cover and excluding those covered by someone else. */
    fun lessonsOfTeacher(teacherId: UUID, day: LocalDate): List<Lesson>

    /** The lesson of timetable entry [entryId] on [day], or null when it is not taught that day. */
    fun lesson(entryId: UUID, day: LocalDate): Lesson?

    /** Start of the first and end of the last lesson period of [branchId] on [day], or null when it is not a school day. */
    fun schoolDay(branchId: UUID, day: LocalDate): Pair<LocalTime, LocalTime>?
}
