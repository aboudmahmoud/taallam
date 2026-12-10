package app.taallam.people.internal

import app.taallam.academic.AcademicApi
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/** Stored (encrypted) form of the applicant: the contract's StudentWrite. */
data class ApplicantData(
    val branchId: UUID, val fullName: LocalizedText, val birthDate: LocalDate, val gender: Gender, val nationalId: String?,
    val nationality: String?, val religion: String?, val address: String?,
)

data class ApplicationDetail(val application: Application, val applicant: ApplicantData, val guardian: GuardianInput, val interviews: List<Interview>)

/** R2.5 admissions pipeline with configurable stages (default: application → interview → accepted → enrolled, plus rejected). */
@Service
@Transactional
class AdmissionsService(
    private val stages: AdmissionStageRepository,
    private val applications: ApplicationRepository,
    private val interviews: InterviewRepository,
    private val staff: StaffRepository,
    private val studentService: StudentService,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val files: FilesApi,
    private val sequences: CodeSequences,
    private val nids: NationalIds,
    private val enc: FieldEncryptor,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val clock: Clock,
) {
    fun listStages(): List<AdmissionStage> {
        val existing = stages.findAllByDeletedAtIsNullOrderByOrdinal()
        if (existing.isNotEmpty()) return existing
        return stages.saveAll(
            listOf(
                AdmissionStage(APPLICATION, LocalizedText("طلب جديد", "Application"), 1, false),
                AdmissionStage(INTERVIEW, LocalizedText("مقابلة", "Interview"), 2, false),
                AdmissionStage(ACCEPTED, LocalizedText("مقبول", "Accepted"), 3, false),
                AdmissionStage(ENROLLED, LocalizedText("مُسجَّل", "Enrolled"), 4, true),
                AdmissionStage(REJECTED, LocalizedText("مرفوض", "Rejected"), 5, true),
            ),
        )
    }

    @Transactional(readOnly = true)
    fun list(stageId: UUID?, cursor: String?, limit: Int): Page<ApplicationDetail> {
        val visible = DataScope.branches()
        val all = (if (stageId != null) applications.findAllByStageIdAndDeletedAtIsNullOrderBySubmittedAtDesc(stageId) else applications.findAllByDeletedAtIsNullOrderBySubmittedAtDesc())
            .filter { visible == null || it.branchId in visible }
        val start = cursor?.let { c -> all.indexOfFirst { it.number == c }.let { if (it < 0) all.size else it + 1 } } ?: 0
        val page = all.drop(start).take(limit.coerceIn(1, 200))
        return Page(page.map(::detail), if (start + page.size < all.size) page.last().number else null)
    }

    fun submit(applicant: ApplicantData, guardian: GuardianInput, yearId: UUID, gradeId: UUID, previousSchool: String?, documentFileIds: List<UUID>?): ApplicationDetail {
        if (applicant.branchId !in tenancy.branchIds()) throw NotFoundException("Branch", applicant.branchId)
        DataScope.requireBranch(applicant.branchId)
        val year = academic.year(yearId) ?: throw NotFoundException("AcademicYear", yearId)
        if (year.branchId != applicant.branchId) throw DomainException("branch-mismatch", "The academic year belongs to another branch")
        if (year.status == "CLOSED") throw ConflictException("year-closed", "Applications for a closed year are not accepted")
        val grade = academic.gradeNode(gradeId) ?: throw NotFoundException("StructureNode", gradeId)
        if (grade.branchId != applicant.branchId) throw DomainException("branch-mismatch", "The grade belongs to another branch")
        if (applicant.fullName.ar.isBlank()) throw DomainException("name-required", "The applicant's Arabic name is required")
        val nid = nids.normalize(applicant.nationalId)
        val phone = Phones.require(guardian.phone, "guardian phone")
        if (guardian.fullName.ar.isBlank()) throw DomainException("name-required", "The guardian's Arabic name is required")
        documentFileIds?.forEach { files.requireOwnReadyFile(it, FilePurpose.DOCUMENT) }
        val first = listStages().first()
        val now = Instant.now(clock)
        val number = sequences.generate("application", "APP-{YY}-{SEQ:5}", "", LocalDate.now(clock))
        val a = applications.save(
            Application(
                number, applicant.branchId, yearId, gradeId, enc.encrypt(json.writeValueAsString(applicant.copy(nationalId = nid)))!!, applicant.fullName,
                enc.encrypt(json.writeValueAsString(guardian.copy(phone = phone)))!!, phone, previousSchool?.trim(), documentFileIds, first.id, now,
            ),
        )
        event(a.id, null, first.id, "submitted")
        audit.record("admissions.application.submit", "Application", a.id, after = mapOf("number" to number))
        return detail(a)
    }

    fun transition(id: UUID, toStageId: UUID, note: String?): ApplicationDetail {
        val a = load(id)
        if (a.status in setOf(ApplicationStatus.ENROLLED, ApplicationStatus.WITHDRAWN)) throw ConflictException("application-closed", "The application is closed")
        val all = listStages().associateBy { it.id }
        val to = all[toStageId] ?: throw NotFoundException("AdmissionStage", toStageId)
        if (to.key == ENROLLED) throw DomainException("use-enroll", "Use the enroll action to complete an admission")
        if (to.id == a.stageId) return detail(a)
        val from = a.stageId
        a.stageId = to.id
        a.status = when (to.key) {
            REJECTED -> ApplicationStatus.REJECTED
            ACCEPTED -> ApplicationStatus.ACCEPTED
            else -> ApplicationStatus.OPEN
        }
        applications.save(a)
        event(a.id, from, to.id, note)
        audit.record("admissions.application.transition", "Application", a.id, after = mapOf("to" to to.key))
        return detail(a)
    }

    fun scheduleInterview(id: UUID, at: Instant, interviewerId: UUID, notes: String?): Interview {
        val a = load(id)
        if (a.status != ApplicationStatus.OPEN && a.status != ApplicationStatus.ACCEPTED) throw ConflictException("application-closed", "The application is closed")
        val interviewer = staff.findById(interviewerId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Staff", interviewerId)
        if (interviewer.branchId != a.branchId) throw DomainException("branch-mismatch", "The interviewer works in another branch")
        if (at.isBefore(Instant.now(clock).minusSeconds(3600))) throw DomainException("in-past", "Interviews cannot be scheduled in the past")
        val i = interviews.save(Interview(a.id, at, interviewerId, notes = notes?.trim()))
        stages.findAllByDeletedAtIsNullOrderByOrdinal().firstOrNull { it.key == INTERVIEW }?.let { s ->
            if (a.stageId != s.id && a.status == ApplicationStatus.OPEN) {
                event(a.id, a.stageId, s.id, "interview scheduled")
                a.stageId = s.id
                applications.save(a)
            }
        }
        return i
    }

    /** Creates the student, links the guardian (de-duplicated by phone) and enrolls into the class. */
    fun enroll(id: UUID, classId: UUID, feeStructureId: UUID?, installmentPlanId: UUID?): Student {
        val a = load(id)
        if (a.status != ApplicationStatus.ACCEPTED) throw ConflictException("not-accepted", "Only accepted applications can be enrolled")
        val c = academic.classInfo(classId) ?: throw NotFoundException("ClassSection", classId)
        if (c.academicYearId != a.academicYearId || c.gradeNodeId != a.targetGradeNodeId) throw DomainException("class-mismatch", "The class is not in the applied grade and year")
        val applicant = json.readValue<ApplicantData>(enc.decrypt(a.applicantEnc)!!)
        val guardian = json.readValue<GuardianInput>(enc.decrypt(a.guardianEnc)!!)
        val student = studentService.newStudent(StudentInput(a.branchId, applicant.fullName, applicant.birthDate, applicant.gender, applicant.nationalId, applicant.nationality, applicant.religion, null, applicant.address))
        studentService.link(student.id, LinkInput(null, guardian, Relation.LEGAL_GUARDIAN, true, true, true, true))
        val year = academic.year(a.academicYearId)!!
        val today = LocalDate.now(clock)
        val on = if (today.isBefore(year.startsOn)) year.startsOn else today
        studentService.enroll(student.id, a.academicYearId, classId, on, feeStructureId, installmentPlanId)
        a.studentId = student.id
        a.status = ApplicationStatus.ENROLLED
        val enrolledStage = listStages().first { it.key == ENROLLED }
        event(a.id, a.stageId, enrolledStage.id, "enrolled")
        a.stageId = enrolledStage.id
        a.documentFileIds?.forEach { studentService.attachDocument(student.id, DocType.OTHER, it) }
        applications.save(a)
        audit.record("admissions.application.enroll", "Application", a.id, after = mapOf("studentId" to student.id))
        return student
    }

    private fun load(id: UUID): Application {
        val a = applications.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Application", id)
        DataScope.branches()?.let { if (a.branchId !in it) throw NotFoundException("Application", id) }
        return a
    }

    private fun detail(a: Application) = ApplicationDetail(
        a, json.readValue<ApplicantData>(enc.decrypt(a.applicantEnc)!!), json.readValue<GuardianInput>(enc.decrypt(a.guardianEnc)!!),
        interviews.findAllByApplicationIdAndDeletedAtIsNullOrderByAt(a.id),
    )

    private fun event(applicationId: UUID, from: UUID?, to: UUID, note: String?) {
        applications.flush() // the event row references the application, which JPA may not have written yet
        jdbc.update(
            "insert into people.application_event(id, tenant_id, application_id, from_stage, to_stage, note, actor_id, at) values (?, ?, ?, ?, ?, ?, ?, ?)",
            Ids.newId(), TaallamContext.require().requireTenant(), applicationId, from, to, note, TaallamContext.require().userId, Timestamp.from(Instant.now(clock)),
        )
    }

    companion object {
        const val APPLICATION = "application"
        const val INTERVIEW = "interview"
        const val ACCEPTED = "accepted"
        const val ENROLLED = "enrolled"
        const val REJECTED = "rejected"
    }
}
