package app.taallam.people.internal

import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.UuidListConverter
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

enum class StudentStatus { APPLICANT, ACTIVE, WITHDRAWN, TRANSFERRED, GRADUATED, ALUMNI }
enum class Gender { MALE, FEMALE }
enum class Relation { FATHER, MOTHER, GRANDPARENT, SIBLING, UNCLE, AUNT, LEGAL_GUARDIAN, OTHER }
enum class EnrollmentStatus { ENROLLED, PROMOTED, RETAINED, TRANSFERRED_OUT, WITHDRAWN, GRADUATED }
enum class DocType { BIRTH_CERTIFICATE, NATIONAL_ID, PASSPORT, PHOTO, VACCINATION, PREVIOUS_TRANSCRIPT, TRANSFER_LETTER, CONTRACT, CERTIFICATE, OTHER }
enum class Verification { PENDING, VERIFIED, REJECTED }
enum class ContractKind { FULL_TIME, PART_TIME, HOURLY, FREELANCE }
enum class PayBasis { MONTHLY, PER_SESSION, MIXED }
enum class ApplicationStatus { OPEN, ACCEPTED, REJECTED, ENROLLED, WITHDRAWN }
enum class InterviewResult { PENDING, PASSED, FAILED, NO_SHOW }

@Entity
@Table(name = "student", schema = "people")
class Student(
    @Column(name = "branch_id", nullable = false) var branchId: UUID,
    @Column(name = "student_code", nullable = false, updatable = false) val studentCode: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "full_name", nullable = false, columnDefinition = "jsonb")
    var fullName: LocalizedText,
    @Column(name = "birth_date", nullable = false) var birthDate: LocalDate,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var gender: Gender,
) : TenantEntity() {
    /** AES-GCM ciphertext; [nationalIdHash] (HMAC) supports duplicate detection without decrypting. */
    @Column(name = "national_id_enc") var nationalIdEnc: String? = null
    @Column(name = "national_id_hash") var nationalIdHash: String? = null
    @Column(name = "national_id_last4") var nationalIdLast4: String? = null
    var nationality: String? = null
    var religion: String? = null
    var address: String? = null
    @Column(name = "photo_file_id") var photoFileId: UUID? = null
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: StudentStatus = StudentStatus.ACTIVE
    @Column(name = "user_id") var userId: UUID? = null
}

@Entity
@Table(name = "guardian", schema = "people")
class Guardian(
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "full_name", nullable = false, columnDefinition = "jsonb")
    var fullName: LocalizedText,
    @Column(name = "phone_e164", nullable = false) var phone: String,
) : TenantEntity() {
    var email: String? = null
    @Column(name = "national_id_enc") var nationalIdEnc: String? = null
    var occupation: String? = null
    @Column(name = "user_id") var userId: UUID? = null
}

@Entity
@Table(name = "student_guardian", schema = "people")
class StudentGuardian(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "guardian_id", nullable = false, updatable = false) val guardianId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var relation: Relation,
) : TenantEntity() {
    @Column(name = "is_primary", nullable = false) var isPrimary: Boolean = false
    @Column(name = "financially_responsible", nullable = false) var financiallyResponsible: Boolean = false
    @Column(name = "can_pickup", nullable = false) var canPickup: Boolean = false
    @Column(name = "can_view", nullable = false) var canView: Boolean = true
}

@Entity
@Table(name = "enrollment", schema = "people")
class Enrollment(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "class_section_id", nullable = false, updatable = false) val classSectionId: UUID,
    @Column(name = "enrolled_on", nullable = false) var enrolledOn: LocalDate,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: EnrollmentStatus = EnrollmentStatus.ENROLLED
    @Column(name = "left_on") var leftOn: LocalDate? = null
    var reason: String? = null

    val isOpen: Boolean get() = leftOn == null && !isDeleted

    fun activeOn(date: LocalDate) = !isDeleted && !date.isBefore(enrolledOn) && (leftOn == null || !date.isAfter(leftOn))

    fun close(on: LocalDate, newStatus: EnrollmentStatus, why: String?) {
        leftOn = if (on.isBefore(enrolledOn)) enrolledOn.minusDays(1) else on
        status = newStatus
        reason = why
    }
}

@Entity
@Table(name = "person_document", schema = "people")
class PersonDocument(
    @Column(name = "owner_id", nullable = false, updatable = false) val ownerId: UUID,
    @Column(name = "owner_type", nullable = false, updatable = false) val ownerType: String,
    @Enumerated(EnumType.STRING) @Column(name = "doc_type", nullable = false) var docType: DocType,
    @Column(name = "file_id", nullable = false) var fileId: UUID,
    @Column(name = "expires_on") var expiresOn: LocalDate?,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var verification: Verification = Verification.PENDING
}

/** Medical notes are encrypted (minors' health data, Law 151/2020); only the short alert summary is clear text. */
@Entity
@Table(name = "medical_profile", schema = "people")
class MedicalProfile(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
) : TenantEntity() {
    @Column(name = "blood_type") var bloodType: String? = null
    @Column(name = "allergies_enc") var allergiesEnc: String? = null
    @Column(name = "conditions_enc") var conditionsEnc: String? = null
    @Column(name = "medications_enc") var medicationsEnc: String? = null
    @Column(name = "alert_summary") var alertSummary: String? = null
    @Column(name = "emergency_contacts_enc") var emergencyContactsEnc: String? = null
}

@Entity
@Table(name = "staff", schema = "people")
class Staff(
    @Column(name = "branch_id", nullable = false) var branchId: UUID,
    @Column(name = "staff_code", nullable = false, updatable = false) val staffCode: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "full_name", nullable = false, columnDefinition = "jsonb")
    var fullName: LocalizedText,
    @Column(name = "job_title", nullable = false) var jobTitle: String,
) : TenantEntity() {
    @Column(name = "phone_e164") var phone: String? = null
    var email: String? = null
    @Column(name = "user_id") var userId: UUID? = null
    @Column(name = "max_weekly_periods") var maxWeeklyPeriods: Int? = null
}

@Entity
@Table(name = "staff_contract", schema = "people")
class StaffContract(
    @Column(name = "staff_id", nullable = false, updatable = false) val staffId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var kind: ContractKind,
    @Column(name = "starts_on", nullable = false) var startsOn: LocalDate,
    @Column(name = "ends_on") var endsOn: LocalDate?,
    @Enumerated(EnumType.STRING) @Column(name = "pay_basis", nullable = false) var payBasis: PayBasis,
    @Column(name = "monthly_minor") var monthlyMinor: Long?,
    @Column(name = "per_session_minor") var perSessionMinor: Long?,
    @Column(nullable = false) var currency: String,
) : TenantEntity()

@Entity
@Table(name = "staff_qualification", schema = "people")
class StaffQualification(
    @Column(name = "staff_id", nullable = false, updatable = false) val staffId: UUID,
    @Column(nullable = false) var title: String,
    var institution: String?,
    var year: Int?,
) : TenantEntity()

@Entity
@Table(name = "staff_teachable", schema = "people")
class StaffTeachable(
    @Column(name = "staff_id", nullable = false, updatable = false) val staffId: UUID,
    @Column(name = "subject_id", nullable = false) var subjectId: UUID,
    @Column(name = "grade_node_id") var gradeNodeId: UUID?,
) : TenantEntity()

@Entity
@Table(name = "admission_stage", schema = "people")
class AdmissionStage(
    @Column(name = "stage_key", nullable = false) var key: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(nullable = false) var ordinal: Int,
    @Column(nullable = false) var terminal: Boolean,
) : TenantEntity()

/** Applicant and guardian details are stored encrypted as JSON (they may include national IDs of minors). */
@Entity
@Table(name = "application", schema = "people")
class Application(
    @Column(nullable = false, updatable = false) val number: String,
    @Column(name = "branch_id", nullable = false) var branchId: UUID,
    @Column(name = "academic_year_id", nullable = false) var academicYearId: UUID,
    @Column(name = "target_grade_node_id", nullable = false) var targetGradeNodeId: UUID,
    @Column(name = "applicant_enc", nullable = false) var applicantEnc: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "applicant_name", nullable = false, columnDefinition = "jsonb")
    var applicantName: LocalizedText,
    @Column(name = "guardian_enc", nullable = false) var guardianEnc: String,
    @Column(name = "guardian_phone", nullable = false) var guardianPhone: String,
    @Column(name = "previous_school") var previousSchool: String?,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "document_file_ids", columnDefinition = "jsonb")
    var documentFileIds: List<UUID>?,
    @Column(name = "stage_id", nullable = false) var stageId: UUID,
    @Column(name = "submitted_at", nullable = false) val submittedAt: Instant,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: ApplicationStatus = ApplicationStatus.OPEN
    @Column(name = "student_id") var studentId: UUID? = null
}

@Entity
@Table(name = "interview", schema = "people")
class Interview(
    @Column(name = "application_id", nullable = false, updatable = false) val applicationId: UUID,
    @Column(nullable = false) var at: Instant,
    @Column(name = "interviewer_id", nullable = false) var interviewerId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var result: InterviewResult = InterviewResult.PENDING,
    var notes: String? = null,
) : TenantEntity()
