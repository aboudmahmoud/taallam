package app.taallam.people.internal

import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.data.jpa.repository.Query
import java.time.LocalDate
import java.util.UUID

interface StudentRepository : JpaRepository<Student, UUID> {
    fun findByStudentCode(code: String): Student?
    fun findByNationalIdHashAndDeletedAtIsNull(hash: String): Student?
}

interface GuardianRepository : JpaRepository<Guardian, UUID> {
    fun findByPhoneAndDeletedAtIsNull(phone: String): Guardian?
}

interface StudentGuardianRepository : JpaRepository<StudentGuardian, UUID> {
    fun findAllByStudentIdAndDeletedAtIsNull(studentId: UUID): List<StudentGuardian>
    fun findAllByGuardianIdAndDeletedAtIsNull(guardianId: UUID): List<StudentGuardian>
    fun findAllByGuardianIdInAndDeletedAtIsNull(guardianIds: Collection<UUID>): List<StudentGuardian>
    fun findByStudentIdAndGuardianIdAndDeletedAtIsNull(studentId: UUID, guardianId: UUID): StudentGuardian?
}

interface EnrollmentRepository : JpaRepository<Enrollment, UUID> {
    fun findAllByStudentIdAndDeletedAtIsNullOrderByEnrolledOnDesc(studentId: UUID): List<Enrollment>
    fun findByStudentIdAndLeftOnIsNullAndDeletedAtIsNull(studentId: UUID): Enrollment?
    fun findAllByStudentIdInAndLeftOnIsNullAndDeletedAtIsNull(studentIds: Collection<UUID>): List<Enrollment>
    fun findAllByClassSectionIdInAndLeftOnIsNullAndDeletedAtIsNull(classIds: Collection<UUID>): List<Enrollment>

    @Query(
        """select e from Enrollment e where e.deletedAt is null and e.classSectionId in :classIds
           and e.enrolledOn <= :day and (e.leftOn is null or e.leftOn >= :day)""",
    )
    fun activeInClassesOn(classIds: Collection<UUID>, day: LocalDate): List<Enrollment>
}

interface PersonDocumentRepository : JpaRepository<PersonDocument, UUID> {
    fun findAllByOwnerIdAndDeletedAtIsNullOrderByCreatedAt(ownerId: UUID): List<PersonDocument>
    fun findAllByFileIdAndDeletedAtIsNull(fileId: UUID): List<PersonDocument>
}

interface MedicalProfileRepository : JpaRepository<MedicalProfile, UUID> {
    fun findByStudentId(studentId: UUID): MedicalProfile?
    fun findAllByStudentIdIn(studentIds: Collection<UUID>): List<MedicalProfile>
}

interface StaffRepository : JpaRepository<Staff, UUID> {
    fun findByStaffCode(code: String): Staff?
    fun findByPhoneAndDeletedAtIsNull(phone: String): Staff?
    fun findByUserIdAndDeletedAtIsNull(userId: UUID): Staff?
    fun findAllByDeletedAtIsNullOrderByStaffCode(): List<Staff>
}

interface StaffContractRepository : JpaRepository<StaffContract, UUID> {
    fun findAllByStaffIdAndDeletedAtIsNullOrderByStartsOnDesc(staffId: UUID): List<StaffContract>
}

interface StaffQualificationRepository : JpaRepository<StaffQualification, UUID> {
    fun findAllByStaffId(staffId: UUID): List<StaffQualification>
}

interface StaffTeachableRepository : JpaRepository<StaffTeachable, UUID> {
    fun findAllByStaffId(staffId: UUID): List<StaffTeachable>
}

interface AdmissionStageRepository : JpaRepository<AdmissionStage, UUID> {
    fun findAllByDeletedAtIsNullOrderByOrdinal(): List<AdmissionStage>
}

interface ApplicationRepository : JpaRepository<Application, UUID> {
    fun findAllByDeletedAtIsNullOrderBySubmittedAtDesc(): List<Application>
    fun findAllByStageIdAndDeletedAtIsNullOrderBySubmittedAtDesc(stageId: UUID): List<Application>
}

interface InterviewRepository : JpaRepository<Interview, UUID> {
    fun findAllByApplicationIdAndDeletedAtIsNullOrderByAt(applicationId: UUID): List<Interview>
}
