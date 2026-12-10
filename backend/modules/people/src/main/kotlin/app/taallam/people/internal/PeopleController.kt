package app.taallam.people.internal

import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.people.PeopleApi
import app.taallam.people.StudentSummary
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.ContentDisposition
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class StudentWriteDto(
    val branchId: UUID, val fullName: LocalizedText, val birthDate: LocalDate, val gender: Gender, val nationalId: String? = null,
    val nationality: String? = null, val religion: String? = null, val photoFileId: UUID? = null, val address: String? = null,
) {
    fun input() = StudentInput(branchId, fullName, birthDate, gender, nationalId, nationality, religion, photoFileId, address)
}

data class EnrollmentDto(
    val id: UUID, val academicYearId: UUID, val classSectionId: UUID, val status: EnrollmentStatus, val enrolledOn: LocalDate, val leftOn: LocalDate?, val reason: String?,
)

data class GuardianDto(
    val id: UUID? = null, val fullName: LocalizedText, val phone: String, val email: String? = null, val nationalId: String? = null,
    val occupation: String? = null, val userId: UUID? = null,
)

data class GuardianLinkDto(
    val guardianId: UUID?, val guardian: GuardianDto?, val relation: Relation, val isPrimary: Boolean? = null, val financiallyResponsible: Boolean? = null,
    val canPickup: Boolean? = null, val canView: Boolean? = null,
)

data class StudentView(
    val id: UUID, val branchId: UUID, val studentCode: String, val fullName: LocalizedText, val birthDate: LocalDate, val gender: Gender,
    val nationality: String?, val religion: String?, val photoFileId: UUID?, val address: String?, val status: StudentStatus, val nationalIdMasked: String?,
    val currentEnrollment: EnrollmentDto?, val guardians: List<GuardianLinkDto>, val siblings: List<StudentSummary>, val userId: UUID?, val version: Long,
)

data class DocumentDto(val id: UUID? = null, val docType: DocType, val fileId: UUID, val expiresOn: LocalDate? = null, val verification: Verification? = null)

data class EmergencyContact(val name: String? = null, val phone: String? = null, val relation: String? = null)

data class MedicalDto(
    val bloodType: String? = null, val allergies: String? = null, val conditions: String? = null, val medications: String? = null,
    val alertSummary: String? = null, val emergencyContacts: List<EmergencyContact>? = null,
)

data class EnrollmentWriteDto(val academicYearId: UUID, val classSectionId: UUID, val enrolledOn: LocalDate)

data class LifecycleDto(
    val action: LifecycleAction, val effectiveOn: LocalDate, val targetClassId: UUID? = null, val targetBranchId: UUID? = null, val reason: String? = null,
)

data class VerifyDto(val payload: String)

@RestController
@RequestMapping("/api/v1")
class StudentsController(
    private val service: StudentService,
    private val cards: IdCardService,
    private val people: PeopleApi,
    private val clock: Clock,
) {
    @GetMapping("/students")
    @RequiresPermission("people:student:view")
    fun list(
        @RequestParam(required = false) q: String?,
        @RequestParam(required = false) classId: UUID?,
        @RequestParam(required = false) status: StudentStatus?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(defaultValue = "50") limit: Int,
    ) = service.list(q, classId, status, cursor, limit)

    @PostMapping("/students")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("people:student:create")
    fun create(@RequestBody b: StudentWriteDto) = view(service.create(b.input()).id)

    @GetMapping("/students/{id}")
    @RequiresPermission("people:student:view")
    fun get(@PathVariable id: UUID) = view(id)

    @PutMapping("/students/{id}")
    @RequiresPermission("people:student:update")
    fun update(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: StudentWriteDto) =
        view(service.update(id, b.input(), ifMatch).id)

    @GetMapping("/students/{id}/guardians")
    @RequiresPermission("people:student:view")
    fun guardians(@PathVariable id: UUID) = service.guardiansOf(id).map { (l, g) -> l.dto(g) }

    @PostMapping("/students/{id}/guardians")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("people:student:update")
    fun link(@PathVariable id: UUID, @RequestBody b: GuardianLinkDto) =
        service.link(id, LinkInput(b.guardianId, b.guardian?.input(), b.relation, b.isPrimary, b.financiallyResponsible, b.canPickup, b.canView))
            .let { (l, g) -> l.dto(g) }

    @GetMapping("/students/{id}/documents")
    @RequiresPermission("people:document:view")
    fun documents(@PathVariable id: UUID) = service.documentsOf(id).map { it.dto() }

    @PostMapping("/students/{id}/documents")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("people:document:create")
    fun addDocument(@PathVariable id: UUID, @RequestBody b: DocumentDto) = service.addDocument(id, b.docType, b.fileId, b.expiresOn).dto()

    @GetMapping("/students/{id}/medical")
    @RequiresPermission("people:medical:view")
    fun medical(@PathVariable id: UUID) = service.medicalOf(id).dto()

    @PutMapping("/students/{id}/medical")
    @RequiresPermission("people:medical:update")
    fun updateMedical(@PathVariable id: UUID, @RequestBody b: MedicalDto) = service.updateMedical(
        id,
        MedicalData(
            b.bloodType, b.allergies, b.conditions, b.medications, b.alertSummary,
            b.emergencyContacts?.map { mapOf("name" to it.name, "phone" to it.phone, "relation" to it.relation) },
        ),
    ).dto()

    @GetMapping("/students/{id}/enrollments")
    @RequiresPermission("people:student:view")
    fun enrollments(@PathVariable id: UUID) = service.enrollmentsOf(id).map { it.dto() }

    @PostMapping("/students/{id}/enrollments")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("people:enrollment:create")
    fun enroll(@PathVariable id: UUID, @RequestBody b: EnrollmentWriteDto) = service.enroll(id, b.academicYearId, b.classSectionId, b.enrolledOn).dto()

    @PostMapping("/students/{id}/lifecycle")
    @RequiresPermission("people:enrollment:update")
    fun lifecycle(@PathVariable id: UUID, @RequestBody b: LifecycleDto) =
        view(service.lifecycle(id, b.action, b.effectiveOn, b.targetClassId, b.targetBranchId, b.reason).id)

    /** format=JSON (default) returns the card data incl. the signed QR payload; format=PDF the printable CR80 card. */
    @GetMapping("/students/{id}/id-card")
    @RequiresPermission("people:student:view")
    fun idCard(@PathVariable id: UUID, @RequestParam(defaultValue = "JSON") format: String): ResponseEntity<Any> = when (format.uppercase()) {
        "JSON" -> ResponseEntity.ok(cards.data(id))
        "PDF" -> ResponseEntity.ok()
            .contentType(MediaType.APPLICATION_PDF)
            .header(HttpHeaders.CONTENT_DISPOSITION, ContentDisposition.inline().filename("id-card-$id.pdf").build().toString())
            .header(HttpHeaders.CACHE_CONTROL, "private, no-store")
            .body(cards.pdf(id, TaallamContext.require().locale.language))
        "PNG" -> ResponseEntity.ok()
            .contentType(MediaType.IMAGE_PNG)
            .header(HttpHeaders.CACHE_CONTROL, "private, no-store")
            .body(cards.png(id, TaallamContext.require().locale.language))
        else -> throw DomainException("unsupported-format", "The ID card is available as JSON, PDF or PNG")
    }

    @PostMapping("/id-cards/verify")
    @RequiresPermission("people:student:scan")
    fun verify(@RequestBody b: VerifyDto) = cards.verify(b.payload)

    /** Class roster as of a date (defaults to today), from enrollment history. */
    @GetMapping("/classes/{id}/students")
    @RequiresPermission("people:student:view")
    fun classStudents(@PathVariable id: UUID, @RequestParam(required = false) asOf: LocalDate?): List<StudentSummary> {
        val ids = people.rosters(listOf(id), asOf ?: LocalDate.now(clock))[id].orEmpty()
        val visible = ids.filter { runCatching { service.visible(it) }.isSuccess }
        return service.summaries(visible).sortedBy { it.fullName.ar }
    }

    /** Parents: their viewable children; students: themselves. */
    @GetMapping("/me/children")
    @RequiresPermission("people:student:view")
    fun myChildren(): List<StudentSummary> = when (val s = TaallamContext.require().scope) {
        is AccessScope.Children -> service.summaries(s.studentIds.sorted())
        is AccessScope.Self -> s.personId?.let { pid -> service.summaries(listOf(pid)) }.orEmpty()
        else -> emptyList()
    }

    @GetMapping("/guardians")
    @RequiresPermission("people:guardian:view")
    fun listGuardians(@RequestParam(required = false) q: String?, @RequestParam(required = false) cursor: String?, @RequestParam(defaultValue = "50") limit: Int) =
        service.listGuardians(q, cursor, limit).let { p -> Page(p.items.map { it.dto() }, p.nextCursor) }

    @PostMapping("/guardians")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("people:guardian:create")
    fun createGuardian(@RequestBody b: GuardianDto) = service.createGuardian(b.input()).dto()

    private fun view(id: UUID): StudentView {
        val d = service.detail(id)
        val s = d.student
        return StudentView(
            s.id, s.branchId, s.studentCode, s.fullName, s.birthDate, s.gender, s.nationality, s.religion, s.photoFileId, s.address, s.status,
            service.nationalIdMasked(s), d.current?.dto(), d.guardians.map { (l, g) -> l.dto(g) }, d.siblings, s.userId, s.version,
        )
    }

    private fun Enrollment.dto() = EnrollmentDto(id, academicYearId, classSectionId, status, enrolledOn, leftOn, reason)
    private fun Guardian.dto() = GuardianDto(id, fullName, phone, email, null, occupation, userId)
    private fun GuardianDto.input() = GuardianInput(fullName, phone, email, nationalId, occupation)
    private fun StudentGuardian.dto(g: Guardian) = GuardianLinkDto(guardianId, g.dto(), relation, isPrimary, financiallyResponsible, canPickup, canView)
    private fun PersonDocument.dto() = DocumentDto(id, docType, fileId, expiresOn, verification)
    private fun MedicalData.dto() = MedicalDto(
        bloodType, allergies, conditions, medications, alertSummary,
        emergencyContacts?.map { EmergencyContact(it["name"], it["phone"], it["relation"]) },
    )
}

data class MoneyDto(val amountMinor: Long, val currency: String)
data class TeachableDto(val subjectId: UUID, val gradeNodeId: UUID? = null)
data class QualificationDto(val title: String, val institution: String? = null, val year: Int? = null)
data class ContractDto(
    val id: UUID? = null, val kind: ContractKind, val startsOn: LocalDate, val endsOn: LocalDate? = null, val payBasis: PayBasis,
    val monthlySalary: MoneyDto? = null, val perSessionRate: MoneyDto? = null,
)
data class StaffDto(
    val id: UUID? = null, val branchId: UUID, val staffCode: String? = null, val fullName: LocalizedText, val phone: String? = null, val email: String? = null,
    val jobTitle: String, val maxWeeklyPeriods: Int? = null, val teachables: List<TeachableDto>? = null, val qualifications: List<QualificationDto>? = null,
    val contracts: List<ContractDto>? = null, val currentWeeklyPeriods: Int? = null, val userId: UUID? = null, val version: Long? = null,
)

@RestController
@RequestMapping("/api/v1/staff")
class StaffController(private val service: StaffService) {
    @GetMapping
    @RequiresPermission("people:staff:view")
    fun list(
        @RequestParam(required = false) q: String?,
        @RequestParam(required = false) branchId: UUID?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(defaultValue = "50") limit: Int,
    ) = service.list(q, branchId, cursor, limit).let { p -> Page(p.items.map { it.dto() }, p.nextCursor) }

    @PostMapping
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("people:staff:create")
    fun create(@RequestBody b: StaffDto) = service.create(b.input()).dto()

    @GetMapping("/{id}")
    @RequiresPermission("people:staff:view")
    fun get(@PathVariable id: UUID) = service.get(id).dto()

    @PutMapping("/{id}")
    @RequiresPermission("people:staff:update")
    fun update(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: StaffDto) = service.update(id, b.input(), ifMatch).dto()

    @PostMapping("/{id}/contracts")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("people:staff:update")
    fun addContract(@PathVariable id: UUID, @RequestBody b: ContractDto) = service.addContract(
        id,
        ContractInput(b.kind, b.startsOn, b.endsOn, b.payBasis, b.monthlySalary?.let { it.amountMinor to it.currency }, b.perSessionRate?.let { it.amountMinor to it.currency }),
    ).dto()

    private fun StaffDto.input() = StaffInput(
        branchId, fullName, phone, email, jobTitle, maxWeeklyPeriods, teachables?.map { it.subjectId to it.gradeNodeId },
        qualifications?.map { Triple(it.title, it.institution, it.year) },
    )

    private fun StaffContract.dto() = ContractDto(
        id, kind, startsOn, endsOn, payBasis, monthlyMinor?.let { MoneyDto(it, currency) }, perSessionMinor?.let { MoneyDto(it, currency) },
    )

    private fun StaffDetail.dto() = StaffDto(
        staff.id, staff.branchId, staff.staffCode, staff.fullName, staff.phone, staff.email, staff.jobTitle, staff.maxWeeklyPeriods,
        teachables.map { TeachableDto(it.subjectId, it.gradeNodeId) }, qualifications.map { QualificationDto(it.title, it.institution, it.year) },
        contracts.map { it.dto() }, currentWeeklyPeriods, staff.userId, staff.version,
    )
}

data class ApplicationWriteDto(
    val branchId: UUID, val academicYearId: UUID, val targetGradeNodeId: UUID, val applicant: StudentWriteDto, val guardian: GuardianDto,
    val previousSchool: String? = null, val documentFileIds: List<UUID>? = null,
)
data class InterviewDto(val id: UUID? = null, val at: Instant, val interviewerId: UUID, val result: InterviewResult? = null, val notes: String? = null)
data class ApplicationView(
    val id: UUID, val number: String, val branchId: UUID, val academicYearId: UUID, val targetGradeNodeId: UUID, val applicant: StudentWriteDto,
    val guardian: GuardianDto, val previousSchool: String?, val documentFileIds: List<UUID>?, val stageId: UUID, val status: ApplicationStatus,
    val studentId: UUID?, val interviews: List<InterviewDto>, val submittedAt: Instant,
)
data class StageView(val id: UUID, val key: String, val name: LocalizedText, val ordinal: Int, val terminal: Boolean)
data class TransitionDto(val toStageId: UUID, val note: String? = null)
data class AdmissionEnrollDto(val classSectionId: UUID, val feeStructureId: UUID? = null, val installmentPlanId: UUID? = null)

@RestController
@RequestMapping("/api/v1/admissions")
class AdmissionsController(private val service: AdmissionsService, private val students: StudentsController) {
    @GetMapping("/stages")
    @RequiresPermission("admissions:application:view")
    fun stages() = service.listStages().map { StageView(it.id, it.key, it.name, it.ordinal, it.terminal) }

    @GetMapping("/applications")
    @RequiresPermission("admissions:application:view")
    fun list(@RequestParam(required = false) stageId: UUID?, @RequestParam(required = false) cursor: String?, @RequestParam(defaultValue = "50") limit: Int) =
        service.list(stageId, cursor, limit).let { p -> Page(p.items.map { it.view() }, p.nextCursor) }

    @PostMapping("/applications")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("admissions:application:create")
    fun submit(@RequestBody b: ApplicationWriteDto): ApplicationView {
        if (b.applicant.branchId != b.branchId) throw DomainException("branch-mismatch", "applicant.branchId must equal branchId")
        val a = b.applicant
        return service.submit(
            ApplicantData(b.branchId, a.fullName, a.birthDate, a.gender, a.nationalId, a.nationality, a.religion, a.address),
            GuardianInput(b.guardian.fullName, b.guardian.phone, b.guardian.email, b.guardian.nationalId, b.guardian.occupation),
            b.academicYearId, b.targetGradeNodeId, b.previousSchool, b.documentFileIds,
        ).view()
    }

    @PostMapping("/applications/{id}/transition")
    @RequiresPermission("admissions:application:update")
    fun transition(@PathVariable id: UUID, @RequestBody b: TransitionDto) = service.transition(id, b.toStageId, b.note).view()

    @PostMapping("/applications/{id}/interviews")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("admissions:application:update")
    fun interview(@PathVariable id: UUID, @RequestBody b: InterviewDto) =
        service.scheduleInterview(id, b.at, b.interviewerId, b.notes).let { InterviewDto(it.id, it.at, it.interviewerId, it.result, it.notes) }

    @PostMapping("/applications/{id}/enroll")
    @RequiresPermission("admissions:application:approve")
    fun enroll(@PathVariable id: UUID, @RequestBody b: AdmissionEnrollDto) = students.get(service.enroll(id, b.classSectionId, b.feeStructureId, b.installmentPlanId).id)

    private fun ApplicationDetail.view(): ApplicationView {
        val a = application
        val ap = applicant
        return ApplicationView(
            a.id, a.number, a.branchId, a.academicYearId, a.targetGradeNodeId,
            StudentWriteDto(ap.branchId, ap.fullName, ap.birthDate, ap.gender, null, ap.nationality, ap.religion, null, ap.address),
            GuardianDto(null, guardian.fullName, guardian.phone, guardian.email, null, guardian.occupation), a.previousSchool, a.documentFileIds,
            a.stageId, a.status, a.studentId, interviews.map { InterviewDto(it.id, it.at, it.interviewerId, it.result, it.notes) }, a.submittedAt,
        )
    }
}
