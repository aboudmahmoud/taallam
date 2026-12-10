package app.taallam.people.internal

import app.taallam.academic.AcademicApi
import app.taallam.academic.EnrollmentCounter
import app.taallam.files.FileAccessResolver
import app.taallam.identity.ScopeDataProvider
import app.taallam.people.PayTerms
import app.taallam.people.PeopleApi
import app.taallam.people.StaffInfo
import app.taallam.people.StudentSummary
import app.taallam.people.TeachingScopeProvider
import org.springframework.beans.factory.ObjectProvider
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
import java.time.Clock
import java.time.LocalDate
import java.util.UUID

@Component
@Transactional(readOnly = true)
class PeopleApiImpl(
    private val studentService: StudentService,
    private val students: StudentRepository,
    private val enrollments: EnrollmentRepository,
    private val staff: StaffRepository,
    private val links: StudentGuardianRepository,
    private val guardians: GuardianRepository,
    private val cards: IdCardService,
    private val contracts: StaffContractRepository,
    private val medical: MedicalProfileRepository,
    private val enc: app.taallam.platform.crypto.FieldEncryptor,
) : PeopleApi {
    override fun studentSummaries(ids: List<UUID>): List<StudentSummary> = studentService.summaries(ids)

    override fun rosters(classIds: Collection<UUID>, day: LocalDate): Map<UUID, List<UUID>> =
        if (classIds.isEmpty()) emptyMap() else enrollments.activeInClassesOn(classIds, day).groupBy({ it.classSectionId }, { it.studentId })

    override fun currentClasses(studentIds: Collection<UUID>): Map<UUID, UUID> = studentService.currentClasses(studentIds)

    override fun staff(ids: Collection<UUID>): Map<UUID, StaffInfo> =
        if (ids.isEmpty()) emptyMap() else staff.findAllById(ids.toSet()).filter { !it.isDeleted }.associate { it.id to it.info() }

    override fun staffByCode(code: String): StaffInfo? = staff.findByStaffCode(code.trim())?.takeIf { !it.isDeleted }?.info()

    override fun studentIdByCode(code: String): UUID? = students.findByStudentCode(code.trim())?.takeIf { !it.isDeleted }?.id

    override fun studentBranches(ids: Collection<UUID>): Map<UUID, UUID> =
        if (ids.isEmpty()) emptyMap() else students.findAllById(ids.toSet()).filter { !it.isDeleted }.associate { it.id to it.branchId }

    override fun staffByUser(userId: UUID): StaffInfo? = staff.findByUserIdAndDeletedAtIsNull(userId)?.info()

    override fun guardianUsers(studentIds: Collection<UUID>): Map<UUID, List<UUID>> {
        val bystudent = studentIds.toSet().associateWith { links.findAllByStudentIdAndDeletedAtIsNull(it).filter { l -> l.canView } }
        val users = guardians.findAllById(bystudent.values.flatten().map { it.guardianId }.toSet()).filter { !it.isDeleted && it.userId != null }
            .associate { it.id to it.userId!! }
        return bystudent.mapValues { (_, l) -> l.mapNotNull { users[it.guardianId] }.distinct() }
    }

    override fun studentUsers(studentIds: Collection<UUID>): Map<UUID, UUID> =
        students.findAllById(studentIds.toSet()).filter { !it.isDeleted && it.userId != null }.associate { it.id to it.userId!! }

    override fun pickupGuardians(studentId: UUID): List<app.taallam.people.PickupGuardian> {
        val may = links.findAllByStudentIdAndDeletedAtIsNull(studentId).filter { it.canPickup }.associateBy { it.guardianId }
        return guardians.findAllById(may.keys).filter { !it.isDeleted }.map { app.taallam.people.PickupGuardian(it.id, it.fullName, may.getValue(it.id).relation.name, it.phone) }
    }

    override fun birthDates(studentIds: Collection<UUID>): Map<UUID, LocalDate> =
        students.findAllById(studentIds.toSet()).filter { !it.isDeleted }.associate { it.id to it.birthDate }

    override fun allergies(studentId: UUID): List<String> =
        enc.decrypt(medical.findByStudentId(studentId)?.allergiesEnc).orEmpty().split(',', '،', ';', '؛', '\n', '/').map { it.trim() }.filter { it.isNotEmpty() }.distinct()

    override fun verifyStudentCard(payload: String): StudentSummary = cards.verify(payload)

    override fun siblingOrder(studentIds: Collection<UUID>): Map<UUID, Int> = studentIds.toSet().associateWith { id ->
        val guardianIds = links.findAllByStudentIdAndDeletedAtIsNull(id).map { it.guardianId }
        val family = (links.findAllByGuardianIdInAndDeletedAtIsNull(guardianIds).map { it.studentId } + id).toSet()
        val active = students.findAllById(family).filter { !it.isDeleted && (it.id == id || it.status == StudentStatus.ACTIVE) }
        active.sortedWith(compareBy<Student>({ it.birthDate }, { it.createdAt })).indexOfFirst { it.id == id } + 1
    }

    override fun staffChildren(studentIds: Collection<UUID>): Set<UUID> {
        val staffUsers = staff.findAllByDeletedAtIsNullOrderByStaffCode().mapNotNull { it.userId }.toSet()
        if (staffUsers.isEmpty()) return emptySet()
        return studentIds.filter { id ->
            val guardianIds = links.findAllByStudentIdAndDeletedAtIsNull(id).map { it.guardianId }
            guardians.findAllById(guardianIds).any { !it.isDeleted && it.userId in staffUsers }
        }.toSet()
    }

    override fun payTerms(day: LocalDate, branchId: UUID?): List<PayTerms> =
        staff.findAllByDeletedAtIsNullOrderByStaffCode().filter { branchId == null || it.branchId == branchId }.mapNotNull { s ->
            contracts.findAllByStaffIdAndDeletedAtIsNullOrderByStartsOnDesc(s.id)
                .firstOrNull { !it.startsOn.isAfter(day) && (it.endsOn == null || !it.endsOn!!.isBefore(day)) }
                ?.let { PayTerms(s.id, s.branchId, it.payBasis.name, it.monthlyMinor, it.perSessionMinor, it.currency) }
        }

    private fun Staff.info() = StaffInfo(id, staffCode, fullName, branchId, userId, maxWeeklyPeriods)
}

/** Resolves person-based data scopes for the identity module (guardian → children, department → branch and subjects). */
@Component
@Transactional(readOnly = true)
class PeopleScopeData(
    private val links: StudentGuardianRepository,
    private val students: StudentRepository,
    private val academic: AcademicApi,
    private val teaching: ObjectProvider<TeachingScopeProvider>,
    private val clock: Clock,
) : ScopeDataProvider {
    /** Only links with can_view and active students: a guardian without view rights sees nothing (R2.1). */
    override fun childrenOfGuardian(guardianPersonId: UUID): Set<UUID> {
        val ids = links.findAllByGuardianIdAndDeletedAtIsNull(guardianPersonId).filter { it.canView }.map { it.studentId }
        return students.findAllById(ids).filter { !it.isDeleted && it.status != StudentStatus.ALUMNI }.map { it.id }.toSet()
    }

    override fun departmentSubjects(departmentId: UUID): Set<UUID> = academic.departmentScope(departmentId).subjectIds

    override fun departmentBranches(departmentId: UUID): Set<UUID> = academic.departmentScope(departmentId).branchIds

    override fun teacherClasses(teacherPersonId: UUID): Set<UUID> = teaching.ifAvailable?.classesOf(teacherPersonId, LocalDate.now(clock)).orEmpty()
}

@Component
class StudentFileAccess(private val studentService: StudentService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = studentService.canReadFile(fileId)
}

@Component
@Transactional(readOnly = true)
class EnrollmentCounts(private val enrollments: EnrollmentRepository) : EnrollmentCounter {
    override fun enrolledCounts(classIds: Collection<UUID>): Map<UUID, Int> =
        if (classIds.isEmpty()) emptyMap() else enrollments.findAllByClassSectionIdInAndLeftOnIsNullAndDeletedAtIsNull(classIds).groupingBy { it.classSectionId }.eachCount()
}
