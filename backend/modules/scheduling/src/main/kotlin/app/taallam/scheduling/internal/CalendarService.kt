package app.taallam.scheduling.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.DataScope
import app.taallam.scheduling.Lesson
import app.taallam.tenancy.TenancyApi
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.nio.charset.StandardCharsets
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter
import java.util.UUID

enum class OwnerType { STUDENT, TEACHER, CLASS, ROOM, ME }

enum class OccurrenceKind { LESSON, SUBSTITUTION, EVENT, HOLIDAY, EXAM, TUTORING, LIVE_CLASS }

/** Contract schema CalendarOccurrence. */
data class OccurrenceDto(
    val kind: OccurrenceKind,
    val title: LocalizedText,
    val startsAt: Instant,
    val endsAt: Instant,
    val subjectId: UUID? = null,
    val teacherId: UUID? = null,
    val roomId: UUID? = null,
    val classSectionId: UUID? = null,
    val refId: UUID? = null,
    val onlineUrl: String? = null,
    /** Whole-day entries (holidays, events) for renderers and iCal. Not in the contract; additive. */
    val allDay: Boolean = false,
)

/** Whose calendar: the lessons of these classes, elective groups, teacher or room, in these branches. */
data class CalendarTarget(
    val branchIds: Set<UUID>,
    val classIds: Set<UUID> = emptySet(),
    val groupIds: Set<UUID> = emptySet(),
    val teacherId: UUID? = null,
    val roomId: UUID? = null,
) {
    val teacherView: Boolean get() = teacherId != null || roomId != null

    fun matches(l: Lesson) = l.classSectionId in classIds || l.electiveGroupId in groupIds || (teacherId != null && l.teacherId == teacherId) ||
        (roomId != null && l.roomId == roomId)

    /** Stable fingerprint, so a device's sync cursor restarts when the target changes (new class, new child). */
    fun fingerprint(): String = (branchIds.sorted() + classIds.sorted() + groupIds.sorted() + listOfNotNull(teacherId, roomId)).joinToString(",").hashCode().toString(16)

    operator fun plus(o: CalendarTarget) = CalendarTarget(branchIds + o.branchIds, classIds + o.classIds, groupIds + o.groupIds, teacherId ?: o.teacherId, roomId ?: o.roomId)
}

@Service
@Transactional(readOnly = true)
class CalendarService(
    private val scheduling: SchedulingService,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val tenancy: TenancyApi,
    private val clock: Clock,
) {
    fun view(ownerType: OwnerType, ownerId: UUID?, from: LocalDate?, to: LocalDate?): List<OccurrenceDto> {
        val start = from ?: LocalDate.now(clock)
        val end = to ?: start.plusDays(6)
        if (end.isBefore(start) || start.plusDays(62).isBefore(end)) throw DomainException("invalid-range", "Give a range of at most 62 days")
        val target = target(ownerType, ownerId, start)
        return occurrences(target, start, end)
    }

    fun occurrences(target: CalendarTarget, start: LocalDate, end: LocalDate): List<OccurrenceDto> {
        if (target.branchIds.isEmpty()) return emptyList()
        val zone = zone()
        val out = mutableListOf<OccurrenceDto>()
        val lessonsByDay = generateSequence(start) { it.plusDays(1) }.takeWhile { !it.isAfter(end) }
            .associateWith { day -> target.branchIds.flatMap { scheduling.lessonsOfBranch(it, day) }.filter(target::matches) }
        val all = lessonsByDay.values.flatten()
        val subjects = academic.subjects(all.map { it.subjectId }.toSet())
        val classes = academic.classes(all.mapNotNull { it.classSectionId }.toSet())
        val groups = curriculum.electiveGroups(all.mapNotNull { it.electiveGroupId }.toSet())
        for ((day, lessons) in lessonsByDay) {
            for (l in lessons) {
                val subject = subjects[l.subjectId]?.name ?: LocalizedText("—")
                val group = l.classSectionId?.let { classes[it]?.name } ?: l.electiveGroupId?.let { groups[it]?.name }
                val title = if (target.teacherView && group != null) LocalizedText("${subject.ar} · ${group.ar}", subject.en?.let { "$it · ${group.en ?: group.ar}" }) else subject
                out += OccurrenceDto(
                    if (l.substitutionId != null) OccurrenceKind.SUBSTITUTION else OccurrenceKind.LESSON, title,
                    day.atTime(l.startsAt).atZone(zone).toInstant(), day.atTime(l.endsAt).atZone(zone).toInstant(),
                    l.subjectId, l.teacherId, l.roomId, l.classSectionId, l.substitutionId ?: l.entryId,
                )
            }
        }
        target.branchIds.flatMap { academic.events(it, start, end) }.distinctBy { it.id }.forEach { e ->
            val kind = when (e.kind) {
                "HOLIDAY" -> OccurrenceKind.HOLIDAY
                "EXAM_PERIOD" -> OccurrenceKind.EXAM
                else -> OccurrenceKind.EVENT
            }
            out += OccurrenceDto(kind, e.title, e.startsOn.atStartOfDay(zone).toInstant(), e.endsOn.plusDays(1).atStartOfDay(zone).toInstant(), refId = e.id, allDay = true)
        }
        return out.sortedWith(compareBy({ it.startsAt }, { it.kind }))
    }

    /** Resolves and authorizes the requested owner. Anything outside the caller's scope is reported as not found. */
    fun target(ownerType: OwnerType, ownerId: UUID?, day: LocalDate): CalendarTarget {
        val ctx = TaallamContext.require()
        val scope = ctx.scope
        if (ownerType == OwnerType.ME) return me(scope, ctx.userId, day)
        val id = ownerId ?: throw DomainException("owner-required", "ownerId is required for $ownerType")
        val denied = { NotFoundException(ownerType.name.lowercase().replaceFirstChar { it.uppercase() }, id) }
        return when (ownerType) {
            OwnerType.STUDENT -> {
                val branch = people.studentBranches(listOf(id))[id] ?: throw denied()
                val allowed = when (scope) {
                    is AccessScope.Children -> id in scope.studentIds
                    is AccessScope.Self -> id == scope.personId
                    is AccessScope.Assignments -> teaches(scope.teacherId, day).let { (cls, students) -> people.currentClasses(listOf(id))[id] in cls || id in students }
                    AccessScope.None -> false
                    else -> DataScope.branches()?.contains(branch) ?: true
                }
                if (!allowed) throw denied()
                studentTarget(listOf(id), day)
            }
            OwnerType.TEACHER -> {
                val staff = people.staff(listOf(id))[id] ?: throw denied()
                val allowed = when (scope) {
                    is AccessScope.Assignments -> id == scope.teacherId
                    is AccessScope.Self -> id == scope.personId
                    is AccessScope.Children, AccessScope.None -> false
                    else -> DataScope.branches()?.contains(staff.branchId) ?: true
                }
                if (!allowed) throw denied()
                CalendarTarget(setOf(staff.branchId), teacherId = id)
            }
            OwnerType.CLASS -> {
                val c = academic.classInfo(id) ?: throw denied()
                val allowed = when (scope) {
                    is AccessScope.Children -> people.currentClasses(scope.studentIds).values.contains(id)
                    is AccessScope.Self -> scope.personId?.let { people.currentClasses(listOf(it))[it] } == id
                    is AccessScope.Assignments -> id in teaches(scope.teacherId, day).first
                    AccessScope.None -> false
                    else -> DataScope.branches()?.contains(c.branchId) ?: true
                }
                if (!allowed) throw denied()
                CalendarTarget(setOf(c.branchId), classIds = setOf(id))
            }
            OwnerType.ROOM -> {
                val room = academic.rooms(listOf(id))[id] ?: throw denied()
                val allowed = when (scope) {
                    is AccessScope.Children, is AccessScope.Self, AccessScope.None -> false
                    is AccessScope.Assignments -> true
                    else -> DataScope.branches()?.contains(room.branchId) ?: true
                }
                if (!allowed) throw denied()
                CalendarTarget(setOf(room.branchId), roomId = id)
            }
            OwnerType.ME -> error("handled above")
        }
    }

    private fun me(scope: AccessScope, userId: UUID?, day: LocalDate): CalendarTarget = when (scope) {
        is AccessScope.Assignments -> teacherTarget(scope.teacherId)
        is AccessScope.Children -> studentTarget(scope.studentIds, day)
        is AccessScope.Self -> scope.personId?.let { pid ->
            if (people.studentBranches(listOf(pid)).isNotEmpty()) studentTarget(listOf(pid), day) else teacherTarget(pid)
        } ?: CalendarTarget(emptySet())
        // Administrators who also teach see their own lessons.
        else -> userId?.let { people.staffByUser(it) }?.let { teacherTarget(it.id) } ?: CalendarTarget(emptySet())
    }

    private fun teacherTarget(teacherId: UUID) =
        people.staff(listOf(teacherId))[teacherId]?.let { CalendarTarget(setOf(it.branchId), teacherId = teacherId) } ?: CalendarTarget(emptySet())

    private fun studentTarget(studentIds: Collection<UUID>, day: LocalDate): CalendarTarget {
        val branches = people.studentBranches(studentIds).values.toSet()
        val classes = people.currentClasses(studentIds).values.toSet()
        val groups = curriculum.electiveGroupsOfStudents(studentIds, day).values.flatten().toSet()
        return CalendarTarget(branches, classes, groups)
    }

    /** Classes a teacher teaches on [day], and the students of their elective groups. */
    private fun teaches(teacherId: UUID, day: LocalDate): Pair<Set<UUID>, Set<UUID>> {
        val active = curriculum.activeAssignments(day, teacherId)
        val groups = active.mapNotNull { it.electiveGroupId }
        return active.mapNotNull { it.classSectionId }.toSet() to curriculum.electiveMembers(groups, day).values.flatten().toSet()
    }

    fun zone(): ZoneId = TaallamContext.require().tenantId?.let { tenancy.tenantInfo(it) }?.settings?.timeZone
        ?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: ZoneId.of("Africa/Cairo")

    // ---- iCalendar (RFC 5545) export, R8.4

    fun ical(occurrences: List<OccurrenceDto>, calendarName: String, language: String): String {
        val utc = DateTimeFormatter.ofPattern("yyyyMMdd'T'HHmmss'Z'").withZone(ZoneOffset.UTC)
        val date = DateTimeFormatter.BASIC_ISO_DATE
        val zone = zone()
        val stamp = utc.format(Instant.now(clock))
        val lines = mutableListOf("BEGIN:VCALENDAR", "VERSION:2.0", "PRODID:-//Taallam//Calendar//$language", "CALSCALE:GREGORIAN", "METHOD:PUBLISH",
            "X-WR-CALNAME:${escape(calendarName)}")
        for (o in occurrences) {
            val title = if (language == "en") o.title.en ?: o.title.ar else o.title.ar
            lines += "BEGIN:VEVENT"
            lines += "UID:${o.kind.name.lowercase()}-${o.refId}-${utc.format(o.startsAt)}@taallam.app"
            lines += "DTSTAMP:$stamp"
            if (o.allDay) {
                lines += "DTSTART;VALUE=DATE:${date.format(o.startsAt.atZone(zone).toLocalDate())}"
                lines += "DTEND;VALUE=DATE:${date.format(o.endsAt.atZone(zone).toLocalDate())}"
                lines += "TRANSP:TRANSPARENT"
            } else {
                lines += "DTSTART:${utc.format(o.startsAt)}"
                lines += "DTEND:${utc.format(o.endsAt)}"
            }
            lines += "SUMMARY:${escape(title)}"
            lines += "CATEGORIES:${o.kind.name}"
            lines += "END:VEVENT"
        }
        lines += "END:VCALENDAR"
        return lines.joinToString("") { fold(it) + "\r\n" }
    }

    private fun escape(s: String) = s.replace("\\", "\\\\").replace(";", "\\;").replace(",", "\\,").replace("\r\n", "\\n").replace("\n", "\\n")

    /** Folds content lines longer than 75 octets without splitting a UTF-8 character (RFC 5545 §3.1). */
    private fun fold(line: String): String {
        val out = StringBuilder()
        var octets = 0
        var limit = 75
        var i = 0
        while (i < line.length) {
            val cp = line.codePointAt(i)
            val chars = Character.charCount(cp)
            val size = String(Character.toChars(cp)).toByteArray(StandardCharsets.UTF_8).size
            if (octets + size > limit) {
                out.append("\r\n ")
                octets = 0
                limit = 74 // the leading space counts
            }
            out.appendCodePoint(cp)
            octets += size
            i += chars
        }
        return out.toString()
    }
}
