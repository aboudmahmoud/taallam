package app.taallam.scheduling.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainEvent
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.security.AccessDeniedProblem
import app.taallam.platform.security.DataScope
import app.taallam.scheduling.Lesson
import app.taallam.scheduling.SchedulingApi
import org.springframework.beans.factory.annotation.Value
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.time.format.DateTimeFormatter
import java.util.UUID

data class SlotDto(val id: UUID? = null, val dayOfWeek: Int, val periodNo: Int, val startsAt: String, val endsAt: String, val isBreak: Boolean = false)

data class PeriodTemplateDto(val id: UUID? = null, val branchId: UUID, val name: LocalizedText, val slots: List<SlotDto>)

data class TimetableDto(
    val id: UUID? = null, val branchId: UUID, val academicYearId: UUID, val termId: UUID? = null, val periodTemplateId: UUID,
    val status: TimetableStatus? = null, val effectiveFrom: LocalDate,
)

data class EntryDto(
    val id: UUID? = null, val periodSlotId: UUID, val classSectionId: UUID? = null, val electiveGroupId: UUID? = null,
    val subjectId: UUID, val teacherId: UUID, val roomId: UUID? = null,
)

enum class ConflictKind { TEACHER, ROOM, CLASS, TEACHER_MAX_DAILY, ROOM_CAPACITY }

enum class Severity { ERROR, WARNING }

/** Contract schema ScheduleConflict. */
data class ConflictDto(
    val kind: ConflictKind, val severity: Severity, val periodSlotId: UUID?, val date: LocalDate? = null, val resourceId: UUID?,
    val existingEntryId: UUID?, val message: String,
)

data class SubstitutionDto(
    val id: UUID? = null, val entryId: UUID, val onDate: LocalDate, val substituteTeacherId: UUID, val roomId: UUID? = null, val reason: String? = null,
)

/** Published when a timetable goes live; devices refresh their offline timetable. */
data class TimetablePublished(
    override val tenantId: UUID,
    val timetableId: UUID,
    val branchId: UUID,
    val effectiveFrom: LocalDate,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Timetable"
    override val aggregateId = timetableId
    override val eventType = "scheduling.timetable-published"
}

@Service
@Transactional
class SchedulingService(
    private val templates: PeriodTemplateRepository,
    private val slots: PeriodSlotRepository,
    private val timetables: TimetableRepository,
    private val entries: TimetableEntryRepository,
    private val substitutions: SubstitutionRepository,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val notifications: NotificationApi,
    private val outbox: OutboxWriter,
    private val jdbc: JdbcTemplate,
    private val clock: Clock,
    @Value("\${taallam.scheduling.teacher-max-daily:7}") private val teacherMaxDaily: Int,
) : SchedulingApi {
    private val hhmm = DateTimeFormatter.ofPattern("HH:mm")

    // ---- period templates (R8.1)

    @Transactional(readOnly = true)
    fun listTemplates(branchId: UUID?): List<PeriodTemplateDto> {
        requireStaffView()
        val list = (branchId?.let { templates.findAllByBranchIdAndDeletedAtIsNull(it) } ?: templates.findAllByDeletedAtIsNull())
            .filter { t -> DataScope.branches()?.contains(t.branchId) ?: true }
        val bySlots = slots.findAllByTemplateIdInAndDeletedAtIsNull(list.map { it.id }).groupBy { it.templateId }
        return list.sortedBy { it.name.ar }.map { it.dto(bySlots[it.id].orEmpty()) }
    }

    fun createTemplate(d: PeriodTemplateDto): PeriodTemplateDto {
        DataScope.requireBranch(d.branchId)
        if (d.slots.isEmpty()) throw DomainException("slots-required", "Add at least one period")
        val parsed = d.slots.map { s ->
            if (s.dayOfWeek !in 1..7) throw DomainException("invalid-day", "dayOfWeek is 1 (Monday) to 7 (Sunday)")
            val from = time(s.startsAt)
            val to = time(s.endsAt)
            if (!to.isAfter(from)) throw DomainException("invalid-period", "Period ${s.periodNo} ends before it starts")
            Triple(s, from, to)
        }
        parsed.groupBy { it.first.dayOfWeek to it.first.periodNo }.values.firstOrNull { it.size > 1 }?.let {
            throw DomainException("duplicate-period", "Period ${it.first().first.periodNo} appears twice on day ${it.first().first.dayOfWeek}")
        }
        parsed.groupBy { it.first.dayOfWeek }.forEach { (day, list) ->
            list.sortedBy { it.second }.zipWithNext().firstOrNull { (a, b) -> b.second < a.third }?.let { (a, b) ->
                throw DomainException("overlapping-periods", "Periods ${a.first.periodNo} and ${b.first.periodNo} overlap on day $day")
            }
        }
        val t = templates.save(PeriodTemplate(d.branchId, d.name))
        val saved = slots.saveAll(parsed.map { (s, from, to) -> PeriodSlot(t.id, s.dayOfWeek, s.periodNo, from, to, s.isBreak) })
        return t.dto(saved)
    }

    private fun PeriodTemplate.dto(list: List<PeriodSlot>) = PeriodTemplateDto(
        id, branchId, name,
        list.sortedWith(compareBy({ it.dayOfWeek }, { it.startsAt })).map { SlotDto(it.id, it.dayOfWeek, it.periodNo, hhmm.format(it.startsAt), hhmm.format(it.endsAt), it.isBreak) },
    )

    private fun time(s: String): LocalTime = runCatching { LocalTime.parse(s, hhmm) }.getOrElse { throw DomainException("invalid-time", "Times look like 08:00") }

    // ---- timetables

    @Transactional(readOnly = true)
    fun listTimetables(branchId: UUID?, yearId: UUID?): List<TimetableDto> {
        requireStaffView()
        return timetables.findAllByDeletedAtIsNull().filter {
            (branchId == null || it.branchId == branchId) && (yearId == null || it.academicYearId == yearId) && (DataScope.branches()?.contains(it.branchId) ?: true)
        }.sortedWith(compareByDescending<Timetable> { it.effectiveFrom }.thenByDescending { it.createdAt }).map { it.dto() }
    }

    fun createTimetable(d: TimetableDto): TimetableDto {
        DataScope.requireBranch(d.branchId)
        val year = academic.year(d.academicYearId) ?: throw NotFoundException("AcademicYear", d.academicYearId)
        if (year.branchId != d.branchId) throw DomainException("branch-mismatch", "The academic year belongs to another branch")
        if (year.status == "CLOSED") throw ConflictException("year-closed", "The academic year is closed")
        val template = templates.findById(d.periodTemplateId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("PeriodTemplate", d.periodTemplateId)
        if (template.branchId != d.branchId) throw DomainException("branch-mismatch", "The period template belongs to another branch")
        d.termId?.let { termId ->
            val term = academic.term(termId) ?: throw NotFoundException("Term", termId)
            if (term.academicYearId != year.id) throw DomainException("term-mismatch", "The term belongs to another year")
        }
        if (d.effectiveFrom.isBefore(year.startsOn) || d.effectiveFrom.isAfter(year.endsOn)) {
            throw DomainException("outside-year", "effectiveFrom must fall inside the academic year")
        }
        return timetables.save(Timetable(d.branchId, year.id, d.termId, template.id, d.effectiveFrom)).dto()
    }

    private fun Timetable.dto() = TimetableDto(id, branchId, academicYearId, termId, periodTemplateId, status, effectiveFrom)

    private fun timetable(id: UUID): Timetable {
        val t = timetables.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Timetable", id)
        DataScope.requireBranch(t.branchId)
        return t
    }

    @Transactional(readOnly = true)
    fun listEntries(timetableId: UUID): List<EntryDto> {
        requireStaffView()
        return entries.findAllByTimetableIdAndDeletedAtIsNull(timetable(timetableId).id).map { it.dto() }
    }

    fun addEntry(timetableId: UUID, d: EntryDto): EntryDto {
        val t = timetable(timetableId)
        if (t.status == TimetableStatus.ARCHIVED) throw ConflictException("timetable-archived", "An archived timetable cannot change")
        validateReferences(t, d)
        val conflicts = conflicts(t, listOf(d))
        val errors = conflicts.filter { it.severity == Severity.ERROR }
        if (errors.isNotEmpty()) throw ConflictException("schedule-conflict", errors.first().message, mapOf("conflicts" to errors))
        return entries.save(TimetableEntry(t.id, d.periodSlotId, d.classSectionId, d.electiveGroupId, d.subjectId, d.teacherId, d.roomId)).dto()
    }

    fun removeEntry(timetableId: UUID, entryId: UUID) {
        val t = timetable(timetableId)
        if (t.status == TimetableStatus.ARCHIVED) throw ConflictException("timetable-archived", "An archived timetable cannot change")
        val e = entries.findById(entryId).orElse(null)?.takeIf { !it.isDeleted && it.timetableId == t.id } ?: throw NotFoundException("TimetableEntry", entryId)
        e.softDelete()
    }

    /** Dry run (R8.2): conflicts the candidates would cause against the timetable and among themselves. */
    @Transactional(readOnly = true)
    fun checkConflicts(timetableId: UUID, candidates: List<EntryDto>): List<ConflictDto> {
        val t = timetable(timetableId)
        candidates.forEach { validateReferences(t, it) }
        return conflicts(t, candidates)
    }

    fun publish(timetableId: UUID): TimetableDto {
        val t = timetable(timetableId)
        if (t.status == TimetableStatus.PUBLISHED) return t.dto()
        if (t.status == TimetableStatus.ARCHIVED) throw ConflictException("timetable-archived", "An archived timetable cannot be published")
        val all = entries.findAllByTimetableIdAndDeletedAtIsNull(t.id)
        if (all.isEmpty()) throw DomainException("timetable-empty", "Add lessons before publishing")
        val errors = conflictsAmong(t, all.map { it.dto() }, emptyList()).filter { it.severity == Severity.ERROR }
        if (errors.isNotEmpty()) throw ConflictException("schedule-conflict", errors.first().message, mapOf("conflicts" to errors))
        // A timetable that would never take effect (same branch and year, starting on or after this one) is superseded.
        timetables.findAllByBranchIdAndDeletedAtIsNull(t.branchId)
            .filter { it.id != t.id && it.status == TimetableStatus.PUBLISHED && it.academicYearId == t.academicYearId && !it.effectiveFrom.isBefore(t.effectiveFrom) }
            .forEach { old ->
                old.status = TimetableStatus.ARCHIVED
                touchEntries(old.id) // devices receive tombstones for its lessons
            }
        t.status = TimetableStatus.PUBLISHED
        t.publishedAt = Instant.now(clock)
        touchEntries(t.id)
        outbox.append(TimetablePublished(TaallamContext.require().requireTenant(), t.id, t.branchId, t.effectiveFrom))
        return t.dto()
    }

    private fun touchEntries(timetableId: UUID) {
        jdbc.update("update scheduling.timetable_entry set updated_at = now() where timetable_id = ?", timetableId)
    }

    private fun validateReferences(t: Timetable, d: EntryDto) {
        val slot = slots.findById(d.periodSlotId).orElse(null)?.takeIf { !it.isDeleted && it.templateId == t.periodTemplateId }
            ?: throw DomainException("invalid-slot", "The period does not belong to this timetable's template")
        if (slot.isBreak) throw DomainException("break-slot", "No lessons in a break")
        if ((d.classSectionId == null) == (d.electiveGroupId == null)) throw DomainException("target-required", "Give exactly one of classSectionId or electiveGroupId")
        d.classSectionId?.let { cid ->
            val c = academic.classInfo(cid) ?: throw NotFoundException("ClassSection", cid)
            if (c.academicYearId != t.academicYearId) throw DomainException("year-mismatch", "The class belongs to another academic year")
        }
        d.electiveGroupId?.let { gid ->
            val g = curriculum.electiveGroups(listOf(gid))[gid] ?: throw NotFoundException("ElectiveGroup", gid)
            if (g.academicYearId != t.academicYearId) throw DomainException("year-mismatch", "The elective group belongs to another academic year")
        }
        academic.subject(d.subjectId) ?: throw NotFoundException("Subject", d.subjectId)
        val teacher = people.staff(listOf(d.teacherId))[d.teacherId] ?: throw NotFoundException("Staff", d.teacherId)
        if (teacher.branchId != t.branchId) throw DomainException("branch-mismatch", "The teacher works in another branch")
        d.roomId?.let { rid ->
            val room = academic.rooms(listOf(rid))[rid] ?: throw NotFoundException("Room", rid)
            if (room.branchId != t.branchId) throw DomainException("branch-mismatch", "The room is in another branch")
        }
    }

    private fun conflicts(t: Timetable, candidates: List<EntryDto>): List<ConflictDto> =
        conflictsAmong(t, candidates, entries.findAllByTimetableIdAndDeletedAtIsNull(t.id).map { it.dto() })

    /**
     * Checks each candidate against [existing] plus the candidates before it. Hard: the same teacher, room, class or
     * elective group twice in a slot, or a class lesson while some of its students are in an elective in that slot.
     * Soft: a teacher over the daily maximum, a room smaller than the class.
     */
    private fun conflictsAmong(t: Timetable, candidates: List<EntryDto>, existing: List<EntryDto>): List<ConflictDto> {
        val slotById = slots.findAllByTemplateIdAndDeletedAtIsNull(t.periodTemplateId).associateBy { it.id }
        val all = existing + candidates
        val groupIds = all.mapNotNull { it.electiveGroupId }.toSet()
        val members = curriculum.electiveMembers(groupIds, t.effectiveFrom)
        val memberClasses = people.currentClasses(members.values.flatten().toSet())
        val groupClasses = members.mapValues { (_, ids) -> ids.mapNotNull { memberClasses[it] }.toSet() }
        val classIds = all.mapNotNull { it.classSectionId }.toSet()
        val enrolled = people.rosters(classIds, t.effectiveFrom).mapValues { it.value.size }
        val rooms = academic.rooms(all.mapNotNull { it.roomId }.toSet())
        val staffNames = people.staff(all.map { it.teacherId }.toSet())
        val classNames = academic.classes(classIds)

        val result = mutableListOf<ConflictDto>()
        val pool = existing.toMutableList()
        for (c in candidates) {
            val slot = slotById[c.periodSlotId] ?: continue
            val same = pool.filter { it.periodSlotId == c.periodSlotId && (it.id == null || it.id != c.id) }
            fun hard(kind: ConflictKind, resource: UUID?, other: EntryDto, message: String) =
                result.add(ConflictDto(kind, Severity.ERROR, c.periodSlotId, null, resource, other.id, message))
            val where = "day ${slot.dayOfWeek} period ${slot.periodNo}"
            same.firstOrNull { it.teacherId == c.teacherId }?.let {
                hard(ConflictKind.TEACHER, c.teacherId, it, "${staffNames[c.teacherId]?.fullName?.ar ?: "The teacher"} already teaches in $where")
            }
            if (c.roomId != null) same.firstOrNull { it.roomId == c.roomId }?.let {
                hard(ConflictKind.ROOM, c.roomId, it, "Room ${rooms[c.roomId]?.code ?: c.roomId} is already used in $where")
            }
            if (c.classSectionId != null) {
                same.firstOrNull { it.classSectionId == c.classSectionId }?.let {
                    hard(ConflictKind.CLASS, c.classSectionId, it, "${classNames[c.classSectionId]?.name?.ar ?: "The class"} already has a lesson in $where")
                }
                same.firstOrNull { o -> o.electiveGroupId != null && c.classSectionId in groupClasses[o.electiveGroupId].orEmpty() }?.let {
                    hard(ConflictKind.CLASS, c.classSectionId, it, "Students of ${classNames[c.classSectionId]?.name?.ar ?: "the class"} are in an elective in $where")
                }
            }
            if (c.electiveGroupId != null) {
                same.firstOrNull { it.electiveGroupId == c.electiveGroupId }?.let {
                    hard(ConflictKind.CLASS, c.electiveGroupId, it, "The elective group already has a lesson in $where")
                }
                val busyClasses = groupClasses[c.electiveGroupId].orEmpty()
                same.firstOrNull { o -> o.classSectionId != null && o.classSectionId in busyClasses }?.let {
                    hard(ConflictKind.CLASS, it.classSectionId, it, "Some elective students have a class lesson in $where")
                }
            }
            val daily = pool.count { e -> e.teacherId == c.teacherId && slotById[e.periodSlotId]?.dayOfWeek == slot.dayOfWeek } + 1
            if (daily > teacherMaxDaily) {
                result.add(ConflictDto(ConflictKind.TEACHER_MAX_DAILY, Severity.WARNING, c.periodSlotId, null, c.teacherId, null,
                    "${staffNames[c.teacherId]?.fullName?.ar ?: "The teacher"} would teach $daily periods on day ${slot.dayOfWeek} (maximum $teacherMaxDaily)"))
            }
            val capacity = c.roomId?.let { rooms[it]?.capacity }
            val size = c.classSectionId?.let { enrolled[it] } ?: c.electiveGroupId?.let { members[it]?.size }
            if (capacity != null && size != null && size > capacity) {
                result.add(ConflictDto(ConflictKind.ROOM_CAPACITY, Severity.WARNING, c.periodSlotId, null, c.roomId, null,
                    "Room ${rooms[c.roomId]?.code} seats $capacity but the group has $size students"))
            }
            pool.add(c)
        }
        return result
    }

    private fun TimetableEntry.dto() = EntryDto(id, periodSlotId, classSectionId, electiveGroupId, subjectId, teacherId, roomId)

    /** Full timetables are for staff; parents and students read their own calendar instead. */
    private fun requireStaffView() {
        when (TaallamContext.require().scope) {
            is AccessScope.Children, is AccessScope.Self, AccessScope.None -> throw AccessDeniedProblem("scheduling:timetable:view")
            else -> Unit
        }
    }

    // ---- substitutions (R8.3)

    @Transactional(readOnly = true)
    fun listSubstitutions(from: LocalDate?, to: LocalDate?): List<SubstitutionDto> {
        val start = from ?: LocalDate.now(clock)
        val end = to ?: start.plusDays(30)
        if (end.isBefore(start) || start.plusDays(366).isBefore(end)) throw DomainException("invalid-range", "Give a range of at most one year")
        val list = substitutions.between(start, end)
        val byEntry = entries.findAllById(list.map { it.entryId }.toSet()).associateBy { it.id }
        val tts = timetables.findAllById(byEntry.values.map { it.timetableId }.toSet()).associateBy { it.id }
        val scope = TaallamContext.require().scope
        return list.filter { s ->
            val e = byEntry[s.entryId] ?: return@filter false
            when (scope) {
                is AccessScope.Assignments -> s.substituteTeacherId == scope.teacherId || e.teacherId == scope.teacherId
                is AccessScope.Self -> s.substituteTeacherId == scope.personId || e.teacherId == scope.personId
                is AccessScope.Children -> false
                else -> DataScope.branches()?.contains(tts[e.timetableId]?.branchId) ?: true
            }
        }.map { it.dto() }
    }

    fun createSubstitution(d: SubstitutionDto): SubstitutionDto {
        val entry = entries.findById(d.entryId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("TimetableEntry", d.entryId)
        val t = timetable(entry.timetableId)
        if (t.status != TimetableStatus.PUBLISHED) throw DomainException("timetable-not-published", "Substitutions apply to the published timetable")
        if (inEffect(t.branchId, d.onDate)?.id != t.id) throw DomainException("not-in-effect", "This timetable is not in effect on ${d.onDate}")
        val slot = slots.findById(entry.periodSlotId).orElseThrow()
        if (slot.dayOfWeek != d.onDate.dayOfWeek.value) throw DomainException("wrong-day", "The lesson is not given on ${d.onDate}")
        if (d.substituteTeacherId == entry.teacherId) throw DomainException("same-teacher", "The substitute is the regular teacher")
        val sub = people.staff(listOf(d.substituteTeacherId))[d.substituteTeacherId] ?: throw NotFoundException("Staff", d.substituteTeacherId)
        if (sub.branchId != t.branchId) throw DomainException("branch-mismatch", "The substitute works in another branch")
        substitutions.findByEntryIdAndOnDateAndDeletedAtIsNull(entry.id, d.onDate)?.let {
            throw ConflictException("substitution-exists", "This lesson already has a substitute on ${d.onDate}")
        }
        val overlapping = { l: Lesson -> l.startsAt < slot.endsAt && slot.startsAt < l.endsAt }
        val clashes = mutableListOf<ConflictDto>()
        lessonsOfTeacher(d.substituteTeacherId, d.onDate).firstOrNull(overlapping)?.let {
            clashes += ConflictDto(ConflictKind.TEACHER, Severity.ERROR, slot.id, d.onDate, d.substituteTeacherId, it.entryId, "${sub.fullName.ar} teaches another lesson at that time")
        }
        d.roomId?.let { room ->
            lessonsInBranch(t, d.onDate).firstOrNull { it.roomId == room && it.entryId != entry.id && overlapping(it) }?.let {
                clashes += ConflictDto(ConflictKind.ROOM, Severity.ERROR, slot.id, d.onDate, room, it.entryId, "The room is used at that time")
            }
        }
        if (clashes.isNotEmpty()) throw ConflictException("schedule-conflict", clashes.first().message, mapOf("conflicts" to clashes))
        val saved = substitutions.save(Substitution(entry.id, d.onDate, d.substituteTeacherId, d.roomId, d.reason?.trim()?.take(500)))
        sub.userId?.let { userId ->
            val subject = academic.subject(entry.subjectId)?.name?.ar.orEmpty()
            val className = entry.classSectionId?.let { academic.classInfo(it)?.name?.ar } ?: entry.electiveGroupId?.let { curriculum.electiveGroups(listOf(it))[it]?.name?.ar }
            notifications.notify(
                NotificationRequest(
                    listOf(userId), "scheduling.substitution-assigned", NotificationCategory.SCHEDULE,
                    mapOf("subject" to subject, "class" to className.orEmpty(), "date" to d.onDate.toString(), "periodNo" to slot.periodNo.toString(),
                        "time" to "${hhmm.format(slot.startsAt)}–${hhmm.format(slot.endsAt)}"),
                    dedupKey = "substitution:${saved.id}", deepLink = "taallam://calendar?date=${d.onDate}",
                ),
            )
        }
        return saved.dto()
    }

    private fun Substitution.dto() = SubstitutionDto(id, entryId, onDate, substituteTeacherId, roomId, reason)

    // ---- SchedulingApi: the timetable in effect on a date

    /** The published timetable in effect for [branchId] on [day]: the latest one started by then, inside its year (and term). */
    @Transactional(readOnly = true)
    fun inEffect(branchId: UUID, day: LocalDate): Timetable? =
        timetables.findAllByBranchIdAndDeletedAtIsNull(branchId).filter { it.status == TimetableStatus.PUBLISHED && !it.effectiveFrom.isAfter(day) }
            .filter { t ->
                val year = academic.year(t.academicYearId)
                val term = t.termId?.let { academic.term(it) }
                year != null && !day.isBefore(year.startsOn) && !day.isAfter(year.endsOn) && (term == null || (!day.isBefore(term.startsOn) && !day.isAfter(term.endsOn)))
            }
            .maxWithOrNull(compareBy<Timetable> { it.effectiveFrom }.thenBy { it.publishedAt })

    private fun isHoliday(branchId: UUID, day: LocalDate) = academic.events(branchId, day, day).any { it.kind == "HOLIDAY" }

    /** Every lesson of the branch's timetable on [day] with substitutions applied (empty on holidays). */
    private fun lessonsInBranch(t: Timetable, day: LocalDate): List<Lesson> {
        if (isHoliday(t.branchId, day)) return emptyList()
        val daySlots = slots.findAllByTemplateIdAndDeletedAtIsNull(t.periodTemplateId).filter { it.dayOfWeek == day.dayOfWeek.value && !it.isBreak }.associateBy { it.id }
        if (daySlots.isEmpty()) return emptyList()
        val subs = substitutions.findAllByOnDateAndDeletedAtIsNull(day).associateBy { it.entryId }
        return entries.findAllByTimetableIdAndDeletedAtIsNull(t.id).mapNotNull { e ->
            val slot = daySlots[e.periodSlotId] ?: return@mapNotNull null
            val s = subs[e.id]
            Lesson(e.id, slot.periodNo, slot.startsAt, slot.endsAt, e.subjectId, s?.substituteTeacherId ?: e.teacherId, e.teacherId,
                e.classSectionId, e.electiveGroupId, s?.roomId ?: e.roomId, s?.id)
        }.sortedBy { it.startsAt }
    }

    @Transactional(readOnly = true)
    override fun lessonsOfClass(classSectionId: UUID, day: LocalDate): List<Lesson> {
        val c = academic.classInfo(classSectionId) ?: return emptyList()
        val t = inEffect(c.branchId, day) ?: return emptyList()
        return lessonsInBranch(t, day).filter { it.classSectionId == classSectionId }
    }

    @Transactional(readOnly = true)
    override fun lessonsOfTeacher(teacherId: UUID, day: LocalDate): List<Lesson> {
        val staff = people.staff(listOf(teacherId))[teacherId] ?: return emptyList()
        val t = inEffect(staff.branchId, day) ?: return emptyList()
        return lessonsInBranch(t, day).filter { it.teacherId == teacherId }
    }

    @Transactional(readOnly = true)
    override fun lesson(entryId: UUID, day: LocalDate): Lesson? {
        val e = entries.findById(entryId).orElse(null)?.takeIf { !it.isDeleted } ?: return null
        val t = timetables.findById(e.timetableId).orElse(null) ?: return null
        return lessonsOfBranch(t.branchId, day).firstOrNull { it.entryId == entryId }
    }

    @Transactional(readOnly = true)
    fun lessonsOfBranch(branchId: UUID, day: LocalDate): List<Lesson> = inEffect(branchId, day)?.let { lessonsInBranch(it, day) }.orEmpty()

    @Transactional(readOnly = true)
    override fun schoolDay(branchId: UUID, day: LocalDate): Pair<LocalTime, LocalTime>? {
        val t = inEffect(branchId, day) ?: return null
        if (isHoliday(branchId, day)) return null
        val daySlots = slots.findAllByTemplateIdAndDeletedAtIsNull(t.periodTemplateId).filter { it.dayOfWeek == day.dayOfWeek.value && !it.isBreak }
        if (daySlots.isEmpty()) return null
        return daySlots.minOf { it.startsAt } to daySlots.maxOf { it.endsAt }
    }

    /** Slots by id across templates (calendar and sync need times). */
    @Transactional(readOnly = true)
    fun slotsOf(templateIds: Collection<UUID>): Map<UUID, PeriodSlot> = slots.findAllByTemplateIdInAndDeletedAtIsNull(templateIds).associateBy { it.id }
}
