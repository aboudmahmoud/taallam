package app.taallam.attendance.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.sync.SyncCollection
import app.taallam.platform.sync.SyncCursor
import app.taallam.platform.sync.SyncOpCommand
import app.taallam.platform.sync.SyncOpHandler
import app.taallam.platform.sync.SyncOutcome
import app.taallam.platform.sync.SyncPage
import app.taallam.scheduling.SchedulingApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.security.MessageDigest
import java.time.Instant
import java.time.format.DateTimeFormatter
import java.util.Base64
import java.util.UUID

/**
 * The teacher's class rosters for offline attendance, with today's lessons per class. A snapshot collection: when the
 * content changed since the cursor, every roster is sent again (the device replaces its copy); otherwise nothing.
 */
@Component
@Transactional(readOnly = true)
class RostersSync(
    private val attendance: AttendanceService,
    private val curriculum: CurriculumApi,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val scheduling: SchedulingApi,
    private val json: JsonMapper,
) : SyncCollection {
    override val name = "rosters"
    override val permission = "attendance:record:create"

    override fun pull(since: String?, limit: Int): SyncPage {
        val scope = TaallamContext.require().scope as? AccessScope.Assignments ?: return SyncPage(emptyList(), emptyList(), since ?: "", false)
        val today = attendance.today()
        val classIds = (curriculum.activeAssignments(today, scope.teacherId).mapNotNull { it.classSectionId } + academic.homeroomClasses(scope.teacherId)).toSet()
        val classes = academic.classes(classIds)
        val rosters = people.rosters(classIds, today)
        val hhmm = DateTimeFormatter.ofPattern("HH:mm")
        val items = classes.values.sortedBy { it.code }.map { c ->
            mapOf(
                "classSectionId" to c.id, "className" to c.name, "onDate" to today.toString(),
                "students" to people.studentSummaries(rosters[c.id].orEmpty()).sortedBy { it.fullName.ar }
                    .map { mapOf("id" to it.id, "studentCode" to it.studentCode, "fullName" to it.fullName, "hasMedicalAlert" to it.hasMedicalAlert) },
                "lessons" to scheduling.lessonsOfClass(c.id, today).filter { it.teacherId == scope.teacherId }
                    .map { mapOf("periodNo" to it.periodNo, "startsAt" to hhmm.format(it.startsAt), "endsAt" to hhmm.format(it.endsAt), "subjectId" to it.subjectId) },
            )
        }
        val hash = Base64.getUrlEncoder().withoutPadding()
            .encodeToString(MessageDigest.getInstance("SHA-256").digest(json.writeValueAsBytes(items)).copyOf(12))
        return if (hash == since) SyncPage(emptyList(), emptyList(), hash, false) else SyncPage(items, emptyList(), hash, false)
    }
}

/** Sessions of the caller's classes (teachers) changed since the cursor, last 14 days, for reviewing attendance offline. */
@Component
@Transactional(readOnly = true)
class AttendanceSessionsSync(private val jdbc: JdbcTemplate, private val attendance: AttendanceService, private val curriculum: CurriculumApi, private val academic: AcademicApi) : SyncCollection {
    override val name = "attendance"
    override val permission = "attendance:record:create"

    override fun pull(since: String?, limit: Int): SyncPage {
        val scope = TaallamContext.require().scope as? AccessScope.Assignments ?: return SyncPage(emptyList(), emptyList(), since ?: SyncCursor.encode(0), false)
        val today = attendance.today()
        val classIds = (curriculum.activeAssignments(today, scope.teacherId).mapNotNull { it.classSectionId } + academic.homeroomClasses(scope.teacherId)).toSet()
        val from = SyncCursor.decode(since)
        val rows = jdbc.query(
            "select id, change_seq, class_section_id, on_date from attendance.session where change_seq > ? and deleted_at is null order by change_seq limit ?",
            { rs, _ -> Triple(rs.getObject("id", UUID::class.java), rs.getLong("change_seq"), rs.getObject("class_section_id", UUID::class.java) to rs.getObject("on_date", java.time.LocalDate::class.java)) },
            from, limit + 1,
        )
        val page = rows.take(limit)
        val wanted = page.filter { (_, _, cd) -> cd.first in classIds && !cd.second.isBefore(today.minusDays(14)) }.map { it.first }
        val items = attendance.list(null, today.minusDays(14), today).filter { it.id in wanted }
        return SyncPage(items, emptyList(), SyncCursor.encode(page.lastOrNull()?.second ?: from), rows.size > limit)
    }
}

data class RecordUpdateOp(
    val recordId: UUID, val status: AttendanceStatus? = null, val minutesLate: Int? = null, val excuseReason: String? = null, val takenAt: Instant? = null,
)

data class StaffCheckOp(val direction: Direction, val at: Instant? = null)

/** Offline `attendance.submit`: a whole session; per record the newest takenAt wins (op createdAt when absent). */
@Component
class SubmitAttendanceOp(private val attendance: AttendanceService, private val json: JsonMapper) : SyncOpHandler {
    override val type = "attendance.submit"
    override val permission = "attendance:record:create"

    override fun apply(op: SyncOpCommand): SyncOutcome {
        val session = json.treeToValue(op.payload, SessionDto::class.java)
        return SyncOutcome.Applied(attendance.submit(session, RecordSource.MANUAL, op.createdAt))
    }
}

/**
 * Offline `attendance.update`: last writer by takenAt wins. An older edit, or any teacher edit of a record an
 * administrator corrected (locked), comes back as CONFLICT with the server's record.
 */
@Component
class UpdateAttendanceOp(private val attendance: AttendanceService, private val records: AttendanceRecordRepository, private val json: JsonMapper) : SyncOpHandler {
    override val type = "attendance.update"
    override val permission = "attendance:record:update"

    override fun apply(op: SyncOpCommand): SyncOutcome {
        val u = json.treeToValue(op.payload, RecordUpdateOp::class.java)
        val current = records.findById(u.recordId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("AttendanceRecord", u.recordId)
        val takenAt = u.takenAt ?: op.createdAt
        val admin = when (TaallamContext.require().scope) {
            AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches, is AccessScope.Department -> true
            else -> false
        }
        if ((current.locked && !admin) || takenAt.isBefore(current.takenAt)) return SyncOutcome.Conflict(attendance.recordDto(current.id))
        if (u.status == null && u.minutesLate == null && u.excuseReason == null) throw DomainException("empty-update", "Nothing to change")
        return SyncOutcome.Applied(attendance.update(u.recordId, RecordPatch(u.status, u.minutesLate, u.excuseReason), null, takenAt))
    }
}

/** Offline `staff.check`: the signed-in staff member's own check-in or check-out at the recorded time. */
@Component
class StaffCheckSyncOp(private val attendance: AttendanceService, private val json: JsonMapper) : SyncOpHandler {
    override val type = "staff.check"
    override val permission = "attendance:staff:check"

    override fun apply(op: SyncOpCommand): SyncOutcome {
        val c = json.treeToValue(op.payload, StaffCheckOp::class.java)
        return SyncOutcome.Applied(attendance.staffCheck(null, c.direction, c.at ?: op.createdAt, null))
    }
}

