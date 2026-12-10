package app.taallam.scheduling.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.DomainException
import app.taallam.people.PeopleApi
import app.taallam.platform.sync.SyncCollection
import app.taallam.platform.sync.SyncPage
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
import java.nio.charset.StandardCharsets
import java.time.Clock
import java.time.LocalDate
import java.time.format.DateTimeFormatter
import java.util.Base64
import java.util.UUID

/**
 * Offline timetable (ADR-0006 §6.1): the caller's weekly lessons from published timetables. Rows changed after the
 * cursor are sent as items when they are live and the caller's, otherwise as tombstones. The cursor also carries a
 * fingerprint of whose lessons these are, so a change of class or child restarts the sync from the beginning.
 */
@Component
@Transactional(readOnly = true)
class TimetableSync(
    private val jdbc: JdbcTemplate,
    private val calendar: CalendarService,
    private val scheduling: SchedulingService,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val clock: Clock,
) : SyncCollection {
    override val name = "timetable"
    override val permission = "scheduling:timetable:view"

    private data class Row(
        val id: UUID, val seq: Long, val live: Boolean, val timetableId: UUID, val effectiveFrom: LocalDate, val templateId: UUID, val slotId: UUID,
        val classId: UUID?, val groupId: UUID?, val subjectId: UUID, val teacherId: UUID, val roomId: UUID?,
    )

    override fun pull(since: String?, limit: Int): SyncPage {
        val target = calendar.target(OwnerType.ME, null, LocalDate.now(clock))
        val fingerprint = target.fingerprint()
        val (seq, fp) = decode(since)
        val from = if (fp == fingerprint) seq else 0L
        val rows = jdbc.query(
            """select e.id, e.change_seq, e.deleted_at is null and t.deleted_at is null and t.status = 'PUBLISHED' as live, t.id as timetable_id,
                      t.effective_from, t.period_template_id, e.period_slot_id, e.class_section_id, e.elective_group_id, e.subject_id, e.teacher_id, e.room_id
               from scheduling.timetable_entry e join scheduling.timetable t on t.id = e.timetable_id
               where e.change_seq > ? order by e.change_seq limit ?""",
            { rs, _ ->
                Row(
                    rs.getObject("id", UUID::class.java), rs.getLong("change_seq"), rs.getBoolean("live"), rs.getObject("timetable_id", UUID::class.java),
                    rs.getObject("effective_from", LocalDate::class.java), rs.getObject("period_template_id", UUID::class.java),
                    rs.getObject("period_slot_id", UUID::class.java), rs.getObject("class_section_id", UUID::class.java),
                    rs.getObject("elective_group_id", UUID::class.java), rs.getObject("subject_id", UUID::class.java),
                    rs.getObject("teacher_id", UUID::class.java), rs.getObject("room_id", UUID::class.java),
                )
            },
            from, limit + 1,
        )
        val page = rows.take(limit)
        val mine = page.filter { r ->
            r.live && (r.classId in target.classIds || r.groupId in target.groupIds || r.teacherId == target.teacherId)
        }
        val slots = scheduling.slotsOf(mine.map { it.templateId }.toSet())
        val subjects = academic.subjects(mine.map { it.subjectId }.toSet())
        val classes = academic.classes(mine.mapNotNull { it.classId }.toSet())
        val groups = curriculum.electiveGroups(mine.mapNotNull { it.groupId }.toSet())
        val teachers = people.staff(mine.map { it.teacherId }.toSet())
        val rooms = academic.rooms(mine.mapNotNull { it.roomId }.toSet())
        val hhmm = DateTimeFormatter.ofPattern("HH:mm")
        val items = mine.mapNotNull { r ->
            val slot = slots[r.slotId] ?: return@mapNotNull null
            mapOf(
                "id" to r.id, "timetableId" to r.timetableId, "effectiveFrom" to r.effectiveFrom.toString(), "dayOfWeek" to slot.dayOfWeek,
                "periodNo" to slot.periodNo, "startsAt" to hhmm.format(slot.startsAt), "endsAt" to hhmm.format(slot.endsAt),
                "subjectId" to r.subjectId, "subjectName" to subjects[r.subjectId]?.name, "teacherId" to r.teacherId, "teacherName" to teachers[r.teacherId]?.fullName,
                "classSectionId" to r.classId, "electiveGroupId" to r.groupId,
                "groupName" to (r.classId?.let { classes[it]?.name } ?: r.groupId?.let { groups[it]?.name }),
                "roomId" to r.roomId, "roomName" to r.roomId?.let { rooms[it]?.name },
            )
        }
        val sent = items.map { it["id"] as UUID }.toSet()
        val tombstones = page.map { it.id }.filter { it !in sent }
        val last = page.lastOrNull()?.seq ?: from
        return SyncPage(items, tombstones, encode(last, fingerprint), rows.size > limit)
    }

    private fun encode(seq: Long, fp: String) = Base64.getUrlEncoder().withoutPadding().encodeToString("t:$seq:$fp".toByteArray(StandardCharsets.UTF_8))

    private fun decode(cursor: String?): Pair<Long, String?> {
        if (cursor.isNullOrBlank()) return 0L to null
        val parts = runCatching { String(Base64.getUrlDecoder().decode(cursor), StandardCharsets.UTF_8) }.getOrNull()?.split(':')
        if (parts == null || parts.size != 3 || parts[0] != "t") throw DomainException("invalid-cursor", "The sync cursor is not valid")
        return (parts[1].toLongOrNull() ?: throw DomainException("invalid-cursor", "The sync cursor is not valid")) to parts[2]
    }
}
