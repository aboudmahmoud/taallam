package app.taallam.attendance.internal

import app.taallam.academic.AcademicApi
import app.taallam.academic.ClassInfo
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.DomainEvent
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.DelayedEvents
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.attendance.AttendanceRecorded
import app.taallam.attendance.RecordedStatus
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.AccessDeniedProblem
import app.taallam.platform.security.DataScope
import app.taallam.scheduling.SchedulingApi
import app.taallam.tenancy.TenancyApi
import org.springframework.beans.factory.annotation.Value
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.math.RoundingMode
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

data class RecordDto(
    val id: UUID? = null, val studentId: UUID, val status: AttendanceStatus, val minutesLate: Int? = null, val excuseReason: String? = null,
    val source: RecordSource? = null, val takenAt: Instant? = null, val version: Long? = null,
)

data class SessionDto(
    val id: UUID? = null, val classSectionId: UUID, val onDate: LocalDate, val periodNo: Int? = null, val subjectId: UUID? = null,
    val mode: AttendanceMode, val records: List<RecordDto>, val submittedAt: Instant? = null,
)

data class RecordPatch(val status: AttendanceStatus? = null, val minutesLate: Int? = null, val excuseReason: String? = null)

data class ExcuseDto(val studentId: UUID, val from: LocalDate, val to: LocalDate, val reason: String, val documentFileId: UUID? = null)

data class SummaryRow(val studentId: UUID, val present: Int, val absent: Int, val late: Int, val excused: Int, val attendanceRate: BigDecimal?)

data class StaffAttendanceDto(val id: UUID, val staffId: UUID, val onDate: LocalDate, val checkIn: Instant?, val checkOut: Instant?, val status: StaffStatus)

enum class Direction { IN, OUT }

/** Released (after the correction delay) when a student is still marked absent on a day; the absence notifier tells the guardians. */
data class StudentAbsent(
    override val tenantId: UUID,
    val studentId: UUID,
    val onDate: LocalDate,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Student"
    override val aggregateId = studentId
    override val eventType = EVENT_TYPE

    companion object {
        const val EVENT_TYPE = "attendance.student-absent"
    }
}

@Service
@Transactional
class AttendanceService(
    private val sessions: AttendanceSessionRepository,
    private val records: AttendanceRecordRepository,
    private val excuses: AttendanceExcuseRepository,
    private val staffAttendance: StaffAttendanceRepository,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val scheduling: SchedulingApi,
    private val tenancy: TenancyApi,
    private val delayed: DelayedEvents,
    private val outbox: OutboxWriter,
    private val jdbc: JdbcTemplate,
    private val clock: Clock,
    @Value("\${taallam.attendance.absence-notify-delay:PT3M}") private val absenceDelay: Duration,
    @Value("\${taallam.attendance.late-grace-minutes:10}") private val lateGraceMinutes: Long,
    @Value("\${taallam.attendance.teacher-backfill-days:7}") private val teacherBackfillDays: Long,
) {
    // ---- class attendance (R9.1, R9.2)

    /**
     * Records a session (creating it or merging into the existing one for that class, day and period). Per record the
     * newest `takenAt` wins; a record an administrator edited (locked) is kept against teachers' submissions.
     */
    fun submit(d: SessionDto, source: RecordSource = RecordSource.MANUAL, defaultTakenAt: Instant? = null): SessionDto {
        val c = classFor(d.classSectionId)
        val today = today()
        if (d.onDate.isAfter(today)) throw DomainException("future-date", "Attendance cannot be taken for a future day")
        if ((d.mode == AttendanceMode.PERIOD) != (d.periodNo != null)) throw DomainException("period-required", "Period attendance needs periodNo; daily attendance has none")
        val teacher = requireTakes(c, d.onDate, d.periodNo, d.subjectId)
        val roster = people.rosters(listOf(c.id), d.onDate)[c.id].orEmpty().toSet()
        val outside = d.records.map { it.studentId }.filter { it !in roster }
        if (outside.isNotEmpty()) throw DomainException("not-in-class", "Students not enrolled in the class on ${d.onDate}: ${outside.joinToString()}", mapOf("studentIds" to outside))
        if (d.records.map { it.studentId }.toSet().size != d.records.size) throw DomainException("duplicate-student", "A student appears twice")

        val now = Instant.now(clock)
        val session = sessions.find(c.id, d.onDate, d.periodNo) ?: sessions.save(
            AttendanceSession(c.branchId, c.id, d.onDate, d.periodNo, d.subjectId, d.mode, TaallamContext.require().userId, teacher, now),
        )
        if (session.mode != d.mode) throw DomainException("mode-mismatch", "This session was taken in ${session.mode} mode")
        session.submittedAt = now
        session.takenBy = TaallamContext.require().userId ?: session.takenBy
        if (teacher != null) session.teacherId = teacher
        d.subjectId?.let { session.subjectId = it }

        val admin = isAdministrator()
        val existing = records.findAllBySessionIdInAndDeletedAtIsNull(listOf(session.id)).associateBy { it.studentId }
        val excusesByStudent = d.records.associate { it.studentId to excuses.overlapping(it.studentId, d.onDate, d.onDate) }
        for (r in d.records) {
            val takenAt = r.takenAt ?: defaultTakenAt ?: now
            val excuse = excusesByStudent[r.studentId].orEmpty().firstOrNull { it.covers(d.onDate) }
            val status = if (r.status == AttendanceStatus.ABSENT && excuse != null) AttendanceStatus.EXCUSED else r.status
            val current = existing[r.studentId]
            if (current == null) {
                records.save(
                    AttendanceRecord(session.id, r.studentId, status, r.minutesLate.takeIf { status == AttendanceStatus.LATE }, r.excuseReason ?: excuse?.reason,
                        excuse?.id.takeIf { status == AttendanceStatus.EXCUSED }, source, takenAt).also { it.locked = admin },
                )
            } else if ((admin || !current.locked) && !takenAt.isBefore(current.takenAt)) {
                current.status = status
                current.minutesLate = r.minutesLate.takeIf { status == AttendanceStatus.LATE }
                current.excuseReason = r.excuseReason ?: excuse?.reason ?: current.excuseReason.takeIf { status == AttendanceStatus.EXCUSED }
                current.excuseId = excuse?.id.takeIf { status == AttendanceStatus.EXCUSED }
                current.source = source
                current.takenAt = takenAt
                if (admin) current.locked = true
            }
        }
        records.flush()
        touch(session.id)
        d.records.forEach { refreshAbsenceAlert(it.studentId, d.onDate) }
        return dto(session)
    }

    fun update(recordId: UUID, patch: RecordPatch, ifMatch: String?, takenAt: Instant? = null): RecordDto {
        val r = records.findById(recordId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("AttendanceRecord", recordId)
        val s = sessions.findById(r.sessionId).orElseThrow()
        val c = classFor(s.classSectionId)
        requireTakes(c, s.onDate, s.periodNo, s.subjectId)
        Versioning.check(r, ifMatch)
        val admin = isAdministrator()
        if (r.locked && !admin) throw app.taallam.kernel.ConflictException("record-locked", "An administrator corrected this record")
        val at = takenAt ?: Instant.now(clock)
        patch.status?.let { r.status = it }
        if (patch.minutesLate != null || patch.status != null) r.minutesLate = patch.minutesLate.takeIf { r.status == AttendanceStatus.LATE }
        patch.excuseReason?.let { r.excuseReason = it.trim().take(1000) }
        r.takenAt = maxOf(r.takenAt, at)
        if (admin) r.locked = true
        records.flush()
        touch(s.id)
        refreshAbsenceAlert(r.studentId, s.onDate)
        return r.dto()
    }

    fun recordDto(id: UUID): RecordDto = records.findById(id).orElse(null)?.takeIf { !it.isDeleted }?.dto() ?: throw NotFoundException("AttendanceRecord", id)

    @Transactional(readOnly = true)
    fun list(classId: UUID?, from: LocalDate?, to: LocalDate?): List<SessionDto> {
        val end = to ?: today()
        val start = from ?: end.minusDays(6)
        if (end.isBefore(start) || start.plusDays(93).isBefore(end)) throw DomainException("invalid-range", "Give a range of at most 93 days")
        val scope = TaallamContext.require().scope
        val list = when {
            classId != null -> {
                val c = academic.classInfo(classId) ?: throw NotFoundException("ClassSection", classId)
                DataScope.requireBranch(c.branchId)
                if (scope is AccessScope.Assignments && classId !in teacherClasses(scope.teacherId, end)) throw NotFoundException("ClassSection", classId)
                sessions.ofClasses(listOf(classId), start, end)
            }
            scope is AccessScope.Assignments -> sessions.ofClasses(teacherClasses(scope.teacherId, end), start, end)
            else -> sessions.between(start, end).filter { DataScope.branches()?.contains(it.branchId) ?: true }
        }
        // Parents and students see only their own rows of the sessions.
        val visibleStudents: Set<UUID>? = when (scope) {
            is AccessScope.Children -> scope.studentIds
            is AccessScope.Self -> setOfNotNull(scope.personId)
            AccessScope.None -> emptySet()
            else -> null
        }
        val recordsBySession = records.findAllBySessionIdInAndDeletedAtIsNull(list.map { it.id }).groupBy { it.sessionId }
        return list.mapNotNull { s ->
            val rows = recordsBySession[s.id].orEmpty().filter { visibleStudents == null || it.studentId in visibleStudents }
            if (visibleStudents != null && rows.isEmpty()) null else dto(s, rows)
        }
    }

    // ---- QR at the gate or in class (R9.3)

    fun scan(qrPayload: String, scannedAt: Instant, direction: Direction?): RecordDto {
        val now = Instant.now(clock)
        if (scannedAt.isAfter(now.plusSeconds(300))) throw DomainException("future-scan", "The scan time is in the future")
        val student = people.verifyStudentCard(qrPayload)
        val classId = student.classId ?: throw DomainException("no-class", "The student is not enrolled in a class")
        val c = classFor(classId)
        val zone = zone()
        val local = scannedAt.atZone(zone)
        val day = local.toLocalDate()
        val bounds = scheduling.schoolDay(c.branchId, day)
        val session = sessions.find(c.id, day, null)
            ?: sessions.save(AttendanceSession(c.branchId, c.id, day, null, null, AttendanceMode.DAILY, TaallamContext.require().userId, null, now))
        val record = records.findBySessionIdAndStudentIdAndDeletedAtIsNull(session.id, student.id)
        val result = when (direction ?: Direction.IN) {
            Direction.IN -> {
                val late = bounds?.let { (start, _) -> Duration.between(start.plusMinutes(lateGraceMinutes), local.toLocalTime()).toMinutes() }?.takeIf { it > 0 }
                val status = if (late != null) AttendanceStatus.LATE else AttendanceStatus.PRESENT
                when {
                    record == null -> records.save(AttendanceRecord(session.id, student.id, status, late?.toInt(), null, null, RecordSource.QR, scannedAt))
                    // First arrival counts; a student marked absent who then arrives is late, unless an administrator decided otherwise.
                    record.status == AttendanceStatus.ABSENT && !record.locked -> record.apply {
                        this.status = AttendanceStatus.LATE
                        minutesLate = (late ?: 0).toInt()
                        source = RecordSource.QR
                        takenAt = scannedAt
                    }
                    else -> record
                }
            }
            Direction.OUT -> {
                val early = bounds?.let { (_, end) -> local.toLocalTime().isBefore(end) } ?: false
                when {
                    record == null -> records.save(AttendanceRecord(session.id, student.id, if (early) AttendanceStatus.EARLY_LEAVE else AttendanceStatus.PRESENT, null, null, null, RecordSource.QR, scannedAt))
                    early && !record.locked && record.status in setOf(AttendanceStatus.PRESENT, AttendanceStatus.LATE) -> record.apply {
                        status = AttendanceStatus.EARLY_LEAVE
                        source = RecordSource.QR
                        takenAt = scannedAt
                    }
                    else -> record
                }
            }
        }
        records.flush()
        touch(session.id)
        refreshAbsenceAlert(student.id, day)
        return result.dto()
    }

    // ---- excuses (R9.2)

    fun submitExcuse(d: ExcuseDto) {
        requireStudentAccess(d.studentId)
        if (d.to.isBefore(d.from)) throw DomainException("invalid-range", "The excuse ends before it starts")
        if (d.from.plusDays(30).isBefore(d.to)) throw DomainException("invalid-range", "An excuse covers at most 31 days")
        if (d.reason.isBlank()) throw DomainException("reason-required", "Give the reason")
        val excuse = excuses.save(Excuse(d.studentId, d.from, d.to, d.reason.trim().take(1000), d.documentFileId, TaallamContext.require().userId))
        val affected = records.ofStudents(listOf(d.studentId), d.from, d.to).filter { it.status == AttendanceStatus.ABSENT && !it.locked }
        val sessionDays = sessions.findAllById(affected.map { it.sessionId }.toSet()).associate { it.id to it.onDate }
        affected.forEach {
            it.status = AttendanceStatus.EXCUSED
            it.excuseReason = excuse.reason
            it.excuseId = excuse.id
        }
        records.flush()
        affected.map { it.sessionId }.toSet().forEach(::touch)
        generateSequence(d.from) { it.plusDays(1) }.takeWhile { !it.isAfter(d.to) }.forEach { refreshAbsenceAlert(d.studentId, it) }
        sessionDays.values.toSet().forEach { refreshAbsenceAlert(d.studentId, it) }
    }

    // ---- summary

    @Transactional(readOnly = true)
    fun summary(studentId: UUID?, classId: UUID?, from: LocalDate?, to: LocalDate?): List<SummaryRow> {
        val end = to ?: today()
        val start = from ?: end.minusDays(29)
        if (end.isBefore(start) || start.plusDays(400).isBefore(end)) throw DomainException("invalid-range", "Give a range of at most 400 days")
        val students: List<UUID> = when {
            studentId != null -> listOf(studentId).also { requireStudentAccess(studentId) }
            classId != null -> {
                val c = classFor(classId)
                val scope = TaallamContext.require().scope
                if (scope is AccessScope.Children || scope is AccessScope.Self) throw NotFoundException("ClassSection", classId)
                if (scope is AccessScope.Assignments && c.id !in teacherClasses(scope.teacherId, end)) throw NotFoundException("ClassSection", classId)
                people.rosters(listOf(c.id), end)[c.id].orEmpty()
            }
            else -> throw DomainException("owner-required", "Give studentId or classId")
        }
        val byStudent = records.ofStudents(students, start, end).groupBy { it.studentId }
        return students.map { id ->
            val rows = byStudent[id].orEmpty()
            val present = rows.count { it.status == AttendanceStatus.PRESENT || it.status == AttendanceStatus.EARLY_LEAVE }
            val absent = rows.count { it.status == AttendanceStatus.ABSENT }
            val late = rows.count { it.status == AttendanceStatus.LATE }
            val excused = rows.count { it.status == AttendanceStatus.EXCUSED }
            val counted = present + late + absent
            SummaryRow(id, present, absent, late, excused, if (counted == 0) null else BigDecimal(present + late).divide(BigDecimal(counted), 4, RoundingMode.HALF_UP))
        }
    }

    // ---- staff attendance (R9.5)

    fun staffCheck(staffId: UUID?, direction: Direction, at: Instant?, qrPayload: String?, source: RecordSource = RecordSource.MANUAL): StaffAttendanceDto {
        if (qrPayload != null) throw DomainException("staff-badge-unsupported", "Staff badges are not issued yet; check in by staff record")
        val ctx = TaallamContext.require()
        val self = ctx.userId?.let { people.staffByUser(it) }
        val target = when {
            staffId == null || staffId == self?.id -> self ?: throw DomainException("not-staff", "Your account has no staff record")
            ctx.scope is AccessScope.Assignments || ctx.scope is AccessScope.Self || ctx.scope is AccessScope.Children ->
                throw AccessDeniedProblem("attendance:staff:check (others)")
            else -> people.staff(listOf(staffId))[staffId] ?: throw NotFoundException("Staff", staffId)
        }
        DataScope.requireBranch(target.branchId)
        val now = Instant.now(clock)
        val time = at ?: now
        if (time.isAfter(now.plusSeconds(300))) throw DomainException("future-scan", "The time is in the future")
        val local = time.atZone(zone())
        val day = local.toLocalDate()
        val row = staffAttendance.findByStaffIdAndOnDateAndDeletedAtIsNull(target.id, day)
            ?: staffAttendance.save(StaffAttendance(target.id, target.branchId, day, source, StaffStatus.PRESENT))
        when (direction) {
            Direction.IN -> if (row.checkIn == null || time.isBefore(row.checkIn)) {
                row.checkIn = time
                val start = scheduling.schoolDay(target.branchId, day)?.first
                row.status = if (start != null && local.toLocalTime().isAfter(start.plusMinutes(lateGraceMinutes))) StaffStatus.LATE else StaffStatus.PRESENT
                row.source = source
            }
            Direction.OUT -> if (row.checkOut == null || time.isAfter(row.checkOut)) row.checkOut = time
        }
        return row.dto()
    }

    @Transactional(readOnly = true)
    fun staffList(from: LocalDate?, to: LocalDate?, branchId: UUID?): List<StaffAttendanceDto> {
        val end = to ?: today()
        val start = from ?: end
        if (end.isBefore(start) || start.plusDays(93).isBefore(end)) throw DomainException("invalid-range", "Give a range of at most 93 days")
        val ctx = TaallamContext.require()
        val own = when (ctx.scope) {
            is AccessScope.Assignments, is AccessScope.Self -> ctx.userId?.let { people.staffByUser(it) }?.id ?: return emptyList()
            is AccessScope.Children, AccessScope.None -> return emptyList()
            else -> null
        }
        return staffAttendance.between(start, end).filter {
            (own == null || it.staffId == own) && (branchId == null || it.branchId == branchId) && (DataScope.branches()?.contains(it.branchId) ?: true)
        }.map { it.dto() }
    }

    // ---- absence alerts (R9.4)

    /**
     * One alert per student and day, sent after the correction delay unless every absence of the day was corrected in
     * the meantime. Re-marking within the window does not postpone it.
     */
    private fun refreshAbsenceAlert(studentId: UUID, day: LocalDate) {
        val tenant = TaallamContext.require().requireTenant()
        val key = alertKey(studentId, day)
        if (isAbsent(studentId, day)) {
            if (!delayed.isPending(tenant, key)) delayed.schedule(key, StudentAbsent(tenant, studentId, day), Instant.now(clock).plus(absenceDelay))
        } else {
            delayed.cancel(tenant, key)
        }
    }

    /** Whether the student is still recorded absent on [day] (used again when the delayed alert is released). */
    @Transactional(readOnly = true)
    fun isAbsent(studentId: UUID, day: LocalDate): Boolean =
        records.ofStudents(listOf(studentId), day, day).any { it.status == AttendanceStatus.ABSENT }

    private fun alertKey(studentId: UUID, day: LocalDate) = "absence:$studentId:$day"

    // ---- helpers

    private fun classFor(id: UUID): ClassInfo {
        val c = academic.classInfo(id) ?: throw NotFoundException("ClassSection", id)
        DataScope.requireBranch(c.branchId)
        return c
    }

    /**
     * Who may take attendance for a class: administrators of its branch; a teacher who is its homeroom teacher, teaches
     * it that day, or (per period) gives that period's lesson, including as a substitute. Returns the teacher's staff id.
     */
    private fun requireTakes(c: ClassInfo, day: LocalDate, periodNo: Int?, subjectId: UUID?): UUID? {
        val scope = TaallamContext.require().scope
        if (scope !is AccessScope.Assignments) {
            if (scope is AccessScope.Children || scope is AccessScope.Self || scope == AccessScope.None) throw AccessDeniedProblem("attendance:record:create")
            return null
        }
        val teacher = scope.teacherId
        if (day.isBefore(today().minusDays(teacherBackfillDays))) throw DomainException("too-old", "Teachers can record attendance for the last $teacherBackfillDays days")
        val lessons = scheduling.lessonsOfClass(c.id, day)
        val allowed = when {
            periodNo != null && lessons.isNotEmpty() -> lessons.any { it.periodNo == periodNo && it.teacherId == teacher }
            else -> c.homeroomTeacherId == teacher || lessons.any { it.teacherId == teacher } ||
                curriculum.activeAssignments(day, teacher).any { it.classSectionId == c.id && (subjectId == null || it.subjectId == subjectId) }
        }
        if (!allowed) throw NotFoundException("ClassSection", c.id)
        return teacher
    }

    private fun teacherClasses(teacherId: UUID, day: LocalDate): Set<UUID> =
        curriculum.activeAssignments(day, teacherId).mapNotNull { it.classSectionId }.toSet() +
            academic.homeroomClasses(teacherId)

    private fun requireStudentAccess(studentId: UUID) {
        val scope = TaallamContext.require().scope
        val allowed = when (scope) {
            is AccessScope.Children -> studentId in scope.studentIds
            is AccessScope.Self -> studentId == scope.personId
            is AccessScope.Assignments -> people.currentClasses(listOf(studentId))[studentId]?.let { it in teacherClasses(scope.teacherId, today()) } ?: false
            AccessScope.None -> false
            else -> people.studentBranches(listOf(studentId))[studentId]?.let { DataScope.branches()?.contains(it) ?: true } ?: false
        }
        if (!allowed) throw NotFoundException("Student", studentId)
    }

    /** Administrators are roles not limited to their own classes or children. */
    private fun isAdministrator(): Boolean = when (TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches, is AccessScope.Department -> true
        else -> false
    }

    /** Marks the session changed and publishes it as it now stands (for analytics, ADR-0020). */
    private fun touch(sessionId: UUID) {
        jdbc.update("update attendance.session set updated_at = now() where id = ?", sessionId)
        val s = sessions.findById(sessionId).orElse(null) ?: return
        val rows = records.findAllBySessionIdInAndDeletedAtIsNull(listOf(sessionId))
        outbox.append(
            AttendanceRecorded(
                s.tenantId!!, s.id, s.branchId, s.classSectionId, s.onDate, s.periodNo, s.subjectId, s.teacherId,
                rows.map { RecordedStatus(it.studentId, it.status.name, it.minutesLate) },
            ),
        )
    }

    fun zone(): ZoneId = TaallamContext.require().tenantId?.let { tenancy.tenantInfo(it) }?.settings?.timeZone
        ?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: ZoneId.of("Africa/Cairo")

    fun today(): LocalDate = LocalDate.now(clock.withZone(zone()))

    fun dto(s: AttendanceSession, rows: List<AttendanceRecord>? = null) = SessionDto(
        s.id, s.classSectionId, s.onDate, s.periodNo, s.subjectId, s.mode,
        (rows ?: records.findAllBySessionIdInAndDeletedAtIsNull(listOf(s.id))).map { it.dto() }, s.submittedAt,
    )

    private fun AttendanceRecord.dto() = RecordDto(id, studentId, status, minutesLate, excuseReason, source, takenAt, version)

    private fun StaffAttendance.dto() = StaffAttendanceDto(id, staffId, onDate, checkIn, checkOut, status)
}
