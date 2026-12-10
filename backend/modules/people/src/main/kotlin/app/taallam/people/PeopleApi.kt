package app.taallam.people

import app.taallam.kernel.DomainEvent
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/** Contract schema StudentSummary. */
data class StudentSummary(
    val id: UUID,
    val studentCode: String,
    val fullName: LocalizedText,
    val photoUrl: String?,
    val classId: UUID?,
    val className: LocalizedText?,
    val status: String,
    val hasMedicalAlert: Boolean,
)

/** A staff member's pay terms in force on a date (contract schema StaffContract), for payroll. */
data class PayTerms(val staffId: UUID, val branchId: UUID, val payBasis: String, val monthlyMinor: Long?, val perSessionMinor: Long?, val currency: String)

data class StaffInfo(val id: UUID, val staffCode: String, val fullName: LocalizedText, val branchId: UUID, val userId: UUID?, val maxWeeklyPeriods: Int?)

data class PickupGuardian(val guardianId: UUID, val fullName: LocalizedText, val relation: String, val phone: String)

/** Public interface of the people module (M2/M3) for curriculum, attendance, grading, finance and imports. */
interface PeopleApi {
    /** Summaries in the order of [ids]; unknown ids are skipped. Callers apply their own data-scope rules first. */
    fun studentSummaries(ids: List<UUID>): List<StudentSummary>

    /** Student ids enrolled in each class on [day] (enrollment history, so past dates return past rosters). */
    fun rosters(classIds: Collection<UUID>, day: LocalDate): Map<UUID, List<UUID>>

    /** Current class of each student that has an open enrollment. */
    fun currentClasses(studentIds: Collection<UUID>): Map<UUID, UUID>

    fun staff(ids: Collection<UUID>): Map<UUID, StaffInfo>
    fun staffByCode(code: String): StaffInfo?
    fun studentIdByCode(code: String): UUID?

    /** Branch of each student. */
    fun studentBranches(ids: Collection<UUID>): Map<UUID, UUID>

    /** The staff record linked to a user account (teachers, gate staff). */
    fun staffByUser(userId: UUID): StaffInfo?

    /** User accounts of the guardians allowed to view each student (can_view), for notifications. */
    fun guardianUsers(studentIds: Collection<UUID>): Map<UUID, List<UUID>>

    /** The user account of each student that has one (students who sign in to the app). */
    fun studentUsers(studentIds: Collection<UUID>): Map<UUID, UUID>

    /** Verifies a scanned student ID card (signature, tenant, current code); throws invalid-card / not-found. */
    fun verifyStudentCard(payload: String): StudentSummary

    /**
     * Position of each student among the active siblings who share a guardian with them, eldest first (1 = eldest),
     * for sibling discounts. A student without siblings is 1.
     */
    fun siblingOrder(studentIds: Collection<UUID>): Map<UUID, Int>

    /** Students with a guardian whose user account is also a staff member's (staff-child discounts). */
    fun staffChildren(studentIds: Collection<UUID>): Set<UUID>

    /** Guardians who may collect the child (can_pickup). */
    fun pickupGuardians(studentId: UUID): List<PickupGuardian>

    fun birthDates(studentIds: Collection<UUID>): Map<UUID, LocalDate>

    /** Allergies in the student's medical file, one per entry, for the canteen's safety check. The caller checks scope first. */
    fun allergies(studentId: UUID): List<String>

    /** Pay terms of every staff member with a contract in force on [day], optionally in one branch. */
    fun payTerms(day: LocalDate, branchId: UUID?): List<PayTerms>
}

/** Implemented by the curriculum module: what a teacher (staff id) teaches now, for the ASSIGNMENTS data scope. */
interface TeachingScopeProvider {
    fun classesOf(teacherId: UUID, day: LocalDate): Set<UUID>
    fun electiveStudentsOf(teacherId: UUID, day: LocalDate): Set<UUID>

    /** Weekly periods of the teacher's active assignments (R3.2 current workload). */
    fun weeklyPeriodsOf(teacherId: UUID, day: LocalDate): Int
}

/** Published when a student is enrolled in a class (new enrollment, admission, transfer or rollover). Finance assigns fees from it. */
data class StudentEnrolled(
    override val tenantId: UUID,
    val studentId: UUID,
    val enrollmentId: UUID,
    val academicYearId: UUID,
    val classSectionId: UUID,
    val branchId: UUID,
    val enrolledOn: LocalDate,
    val feeStructureId: UUID? = null,
    val installmentPlanId: UUID? = null,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Student"
    override val aggregateId = studentId
    override val eventType = "people.student-enrolled"
}

/** Published when a student leaves (withdrawal, transfer out, graduation). */
data class StudentLeft(
    override val tenantId: UUID,
    val studentId: UUID,
    val reason: String,
    val effectiveOn: LocalDate,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Student"
    override val aggregateId = studentId
    override val eventType = "people.student-left"
}

/** Implemented by the grading module: whether each student passed [academicYearId] (rollover rule PASSED_ONLY). */
fun interface PromotionDecisions {
    fun passed(studentIds: Collection<UUID>, academicYearId: UUID): Map<UUID, Boolean>
}
