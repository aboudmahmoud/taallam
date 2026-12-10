package app.taallam.attendance.internal

import app.taallam.platform.persistence.TenantEntity
import jakarta.persistence.Column
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.data.jpa.repository.Query
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

enum class AttendanceMode { DAILY, PERIOD }

enum class AttendanceStatus { PRESENT, ABSENT, LATE, EXCUSED, EARLY_LEAVE }

enum class RecordSource { MANUAL, QR, KIOSK }

enum class StaffStatus { PRESENT, LATE, ABSENT, ON_LEAVE }

@Entity
@Table(name = "session", schema = "attendance")
class AttendanceSession(
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "class_section_id", nullable = false, updatable = false) val classSectionId: UUID,
    @Column(name = "on_date", nullable = false, updatable = false) val onDate: LocalDate,
    @Column(name = "period_no", updatable = false) val periodNo: Int?,
    @Column(name = "subject_id") var subjectId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val mode: AttendanceMode,
    @Column(name = "taken_by") var takenBy: UUID?,
    @Column(name = "teacher_id") var teacherId: UUID?,
    @Column(name = "submitted_at", nullable = false) var submittedAt: Instant,
) : TenantEntity()

@Entity
@Table(name = "record", schema = "attendance")
class AttendanceRecord(
    @Column(name = "session_id", nullable = false, updatable = false) val sessionId: UUID,
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: AttendanceStatus,
    @Column(name = "minutes_late") var minutesLate: Int?,
    @Column(name = "excuse_reason") var excuseReason: String?,
    @Column(name = "excuse_id") var excuseId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var source: RecordSource,
    @Column(name = "taken_at", nullable = false) var takenAt: Instant,
) : TenantEntity() {
    @Column(nullable = false) var locked: Boolean = false
}

@Entity
@Table(name = "excuse", schema = "attendance")
class Excuse(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "from_date", nullable = false) var fromDate: LocalDate,
    @Column(name = "to_date", nullable = false) var toDate: LocalDate,
    @Column(nullable = false) var reason: String,
    @Column(name = "document_file_id") var documentFileId: UUID?,
    @Column(name = "submitted_by") var submittedBy: UUID?,
) : TenantEntity() {
    fun covers(day: LocalDate) = !isDeleted && !day.isBefore(fromDate) && !day.isAfter(toDate)
}

@Entity
@Table(name = "staff_attendance", schema = "attendance")
class StaffAttendance(
    @Column(name = "staff_id", nullable = false, updatable = false) val staffId: UUID,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "on_date", nullable = false, updatable = false) val onDate: LocalDate,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var source: RecordSource,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: StaffStatus,
) : TenantEntity() {
    @Column(name = "check_in") var checkIn: Instant? = null
    @Column(name = "check_out") var checkOut: Instant? = null
}

interface AttendanceSessionRepository : JpaRepository<AttendanceSession, UUID> {
    @Query(
        """select s from AttendanceSession s where s.deletedAt is null and s.classSectionId = :classId and s.onDate = :day
           and ((:periodNo is null and s.periodNo is null) or s.periodNo = :periodNo)""",
    )
    fun find(classId: UUID, day: LocalDate, periodNo: Int?): AttendanceSession?

    @Query("select s from AttendanceSession s where s.deletedAt is null and s.onDate between :from and :to order by s.onDate, s.periodNo")
    fun between(from: LocalDate, to: LocalDate): List<AttendanceSession>

    @Query("select s from AttendanceSession s where s.deletedAt is null and s.classSectionId in :classIds and s.onDate between :from and :to order by s.onDate, s.periodNo")
    fun ofClasses(classIds: Collection<UUID>, from: LocalDate, to: LocalDate): List<AttendanceSession>
}

interface AttendanceRecordRepository : JpaRepository<AttendanceRecord, UUID> {
    fun findAllBySessionIdInAndDeletedAtIsNull(sessionIds: Collection<UUID>): List<AttendanceRecord>
    fun findBySessionIdAndStudentIdAndDeletedAtIsNull(sessionId: UUID, studentId: UUID): AttendanceRecord?

    @Query(
        """select r from AttendanceRecord r, AttendanceSession s where r.sessionId = s.id and r.deletedAt is null and s.deletedAt is null
           and r.studentId in :studentIds and s.onDate between :from and :to""",
    )
    fun ofStudents(studentIds: Collection<UUID>, from: LocalDate, to: LocalDate): List<AttendanceRecord>
}

interface AttendanceExcuseRepository : JpaRepository<Excuse, UUID> {
    @Query("select e from Excuse e where e.deletedAt is null and e.studentId = :studentId and e.toDate >= :from and e.fromDate <= :to")
    fun overlapping(studentId: UUID, from: LocalDate, to: LocalDate): List<Excuse>
}

interface StaffAttendanceRepository : JpaRepository<StaffAttendance, UUID> {
    fun findByStaffIdAndOnDateAndDeletedAtIsNull(staffId: UUID, onDate: LocalDate): StaffAttendance?

    @Query("select a from StaffAttendance a where a.deletedAt is null and a.onDate between :from and :to order by a.onDate")
    fun between(from: LocalDate, to: LocalDate): List<StaffAttendance>
}
