package app.taallam.people.internal

import app.taallam.academic.AcademicApi
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.identity.EnsureUser
import app.taallam.identity.IdentityApi
import app.taallam.identity.domain.PersonType
import app.taallam.identity.domain.ScopeType
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.StudentEnrolled
import app.taallam.people.StudentLeft
import app.taallam.people.StudentSummary
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.namedparam.MapSqlParameterSource
import org.springframework.jdbc.core.namedparam.NamedParameterJdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.time.Clock
import java.time.LocalDate
import java.util.UUID

data class StudentInput(
    val branchId: UUID, val fullName: LocalizedText, val birthDate: LocalDate, val gender: Gender, val nationalId: String?,
    val nationality: String?, val religion: String?, val photoFileId: UUID?, val address: String?,
)

data class GuardianInput(val fullName: LocalizedText, val phone: String, val email: String?, val nationalId: String?, val occupation: String?)

data class LinkInput(
    val guardianId: UUID?, val guardian: GuardianInput?, val relation: Relation, val isPrimary: Boolean?, val financiallyResponsible: Boolean?,
    val canPickup: Boolean?, val canView: Boolean?,
)

data class MedicalData(
    val bloodType: String?, val allergies: String?, val conditions: String?, val medications: String?, val alertSummary: String?,
    val emergencyContacts: List<Map<String, String?>>?,
)

enum class LifecycleAction { TRANSFER_CLASS, TRANSFER_BRANCH, TRANSFER_OUT, WITHDRAW, GRADUATE, REACTIVATE }

data class StudentDetail(
    val student: Student,
    val current: Enrollment?,
    val guardians: List<Pair<StudentGuardian, Guardian>>,
    val siblings: List<StudentSummary>,
)

data class Page<T>(val items: List<T>, val nextCursor: String?)

@Service
@Transactional
class StudentService(
    private val students: StudentRepository,
    private val guardians: GuardianRepository,
    private val links: StudentGuardianRepository,
    private val enrollments: EnrollmentRepository,
    private val documents: PersonDocumentRepository,
    private val medical: MedicalProfileRepository,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val identity: IdentityApi,
    private val files: FilesApi,
    private val sequences: CodeSequences,
    private val nids: NationalIds,
    private val enc: FieldEncryptor,
    private val scopes: StudentScopes,
    private val outbox: OutboxWriter,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val clock: Clock,
) {
    private val named = NamedParameterJdbcTemplate(jdbc)

    // ---- students ----

    @Transactional(readOnly = true)
    fun list(q: String?, classId: UUID?, status: StudentStatus?, cursor: String?, limit: Int): Page<StudentSummary> {
        val scope = scopes.current()
        if (scope == StudentScope.Nothing) return Page(emptyList(), null)
        val p = MapSqlParameterSource()
        val where = mutableListOf("s.deleted_at is null")
        status?.let { where += "s.status = :status"; p.addValue("status", it.name) }
        classId?.let { where += "e.class_section_id = :classId"; p.addValue("classId", it) }
        q?.trim()?.takeIf { it.isNotEmpty() }?.let {
            where += "(s.full_name->>'ar' ilike :q or s.full_name->>'en' ilike :q or s.student_code ilike :q)"
            p.addValue("q", "%" + it.replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_") + "%")
        }
        when (scope) {
            is StudentScope.Branches -> { if (scope.ids.isEmpty()) return Page(emptyList(), null); where += "s.branch_id in (:scopeBranches)"; p.addValue("scopeBranches", scope.ids) }
            is StudentScope.Students -> { if (scope.ids.isEmpty()) return Page(emptyList(), null); where += "s.id in (:scopeStudents)"; p.addValue("scopeStudents", scope.ids) }
            is StudentScope.Teaching -> {
                if (scope.classIds.isEmpty() && scope.studentIds.isEmpty()) return Page(emptyList(), null)
                where += "(e.class_section_id in (:scopeClasses) or s.id in (:scopeStudents))"
                p.addValue("scopeClasses", scope.classIds.ifEmpty { setOf(UUID(0, 0)) })
                p.addValue("scopeStudents", scope.studentIds.ifEmpty { setOf(UUID(0, 0)) })
            }
            else -> Unit
        }
        cursor?.let { where += "s.id > :cursor"; p.addValue("cursor", runCatching { UUID.fromString(it) }.getOrElse { throw IllegalArgumentException("Invalid cursor") }) }
        val n = limit.coerceIn(1, 200)
        p.addValue("limit", n + 1)
        val ids = named.queryForList(
            """select s.id from people.student s
               left join people.enrollment e on e.student_id = s.id and e.left_on is null and e.deleted_at is null
               where ${where.joinToString(" and ")} order by s.id limit :limit""",
            p, UUID::class.java,
        )
        val page = ids.filterNotNull().take(n)
        return Page(summaries(page), if (ids.size > n) page.last().toString() else null)
    }

    fun create(input: StudentInput): Student {
        requireBranch(input.branchId)
        val s = newStudent(input)
        audit.record("people.student.create", "Student", s.id, after = mapOf("studentCode" to s.studentCode, "branchId" to s.branchId))
        return s
    }

    /** Creates the student with a generated code and a (not yet activated) student login. Used by the API, admissions and imports. */
    fun newStudent(input: StudentInput, explicitCode: String? = null): Student {
        validate(input)
        val nid = nids.normalize(input.nationalId)
        nid?.let { if (students.findByNationalIdHashAndDeletedAtIsNull(nids.hash(it)) != null) throw ConflictException("duplicate-national-id", "A student with this national ID exists") }
        val code = explicitCode?.trim()?.also {
            if (!Regex("^[A-Za-z0-9-]{3,32}$").matches(it)) throw DomainException("invalid-code", "Student code must be 3-32 letters, digits or dashes")
            if (students.findByStudentCode(it) != null) throw ConflictException("duplicate-code", "Student code $it exists")
        } ?: generateCode(input.branchId)
        val s = Student(input.branchId, code, input.fullName, input.birthDate, input.gender)
        apply(s, input, nid)
        students.save(s)
        s.userId = identity.ensureUser(EnsureUser(displayName = input.fullName.ar, loginCode = code, personType = PersonType.STUDENT, personId = s.id))
        identity.grantSystemRole(s.userId!!, "student", ScopeType.SELF, s.id)
        return students.save(s)
    }

    fun update(id: UUID, input: StudentInput, ifMatch: String?): Student {
        val s = visible(id)
        Versioning.check(s, ifMatch)
        if (input.branchId != s.branchId) throw DomainException("branch-immutable", "Use a branch transfer to move a student between branches")
        validate(input)
        val nid = nids.normalize(input.nationalId)
        nid?.let { students.findByNationalIdHashAndDeletedAtIsNull(nids.hash(it))?.let { other -> if (other.id != s.id) throw ConflictException("duplicate-national-id", "A student with this national ID exists") } }
        val before = mapOf("fullName" to s.fullName.toMap(), "birthDate" to s.birthDate, "gender" to s.gender)
        apply(s, input, nid)
        audit.record("people.student.update", "Student", s.id, before, mapOf("fullName" to s.fullName.toMap(), "birthDate" to s.birthDate, "gender" to s.gender))
        return students.save(s)
    }

    private fun validate(input: StudentInput) {
        if (input.fullName.ar.isBlank()) throw DomainException("name-required", "The Arabic name is required")
        val today = LocalDate.now(clock)
        if (input.birthDate.isAfter(today) || input.birthDate.isBefore(today.minusYears(80))) throw DomainException("invalid-birth-date", "Birth date is not plausible")
        input.photoFileId?.let { files.requireOwnReadyFile(it, FilePurpose.AVATAR) }
    }

    private fun apply(s: Student, input: StudentInput, nid: String?) {
        s.fullName = input.fullName; s.birthDate = input.birthDate; s.gender = input.gender
        s.nationality = input.nationality?.trim()?.takeIf { it.isNotEmpty() }
        s.religion = input.religion?.trim()?.takeIf { it.isNotEmpty() }
        s.address = input.address?.trim()?.takeIf { it.isNotEmpty() }
        input.photoFileId?.let { s.photoFileId = it }
        if (nid != null) {
            s.nationalIdEnc = nids.encrypt(nid); s.nationalIdHash = nids.hash(nid); s.nationalIdLast4 = nid.takeLast(4)
        }
    }

    private fun generateCode(branchId: UUID): String {
        val tenant = tenancy.tenantInfo(TaallamContext.require().requireTenant()) ?: throw IllegalStateException("Tenant not found")
        val branch = tenancy.branches().firstOrNull { it.id == branchId } ?: throw NotFoundException("Branch", branchId)
        return sequences.generate("student", tenant.settings.studentCodePattern, branch.code, LocalDate.now(clock))
    }

    @Transactional(readOnly = true)
    fun detail(id: UUID): StudentDetail {
        val s = visible(id)
        val current = enrollments.findByStudentIdAndLeftOnIsNullAndDeletedAtIsNull(id)
        val myLinks = links.findAllByStudentIdAndDeletedAtIsNull(id)
        val gs = guardians.findAllById(myLinks.map { it.guardianId }).associateBy { it.id }
        val siblingIds = links.findAllByGuardianIdInAndDeletedAtIsNull(myLinks.map { it.guardianId }).map { it.studentId }.filter { it != id }.distinct()
        val scope = scopes.current()
        val currentClasses = currentClasses(siblingIds)
        val visibleSiblings = students.findAllById(siblingIds).filter { !it.isDeleted && scope.allows(it, currentClasses[it.id]) }.map { it.id }
        return StudentDetail(s, current, myLinks.mapNotNull { l -> gs[l.guardianId]?.let { l to it } }, summaries(visibleSiblings))
    }

    fun nationalIdMasked(s: Student) = nids.mask(s.nationalIdLast4)

    // ---- guardians ----

    @Transactional(readOnly = true)
    fun guardiansOf(studentId: UUID): List<Pair<StudentGuardian, Guardian>> {
        visible(studentId)
        val l = links.findAllByStudentIdAndDeletedAtIsNull(studentId)
        val gs = guardians.findAllById(l.map { it.guardianId }).associateBy { it.id }
        return l.mapNotNull { link -> gs[link.guardianId]?.let { link to it } }
    }

    fun link(studentId: UUID, input: LinkInput): Pair<StudentGuardian, Guardian> {
        val s = visible(studentId)
        val g = when {
            input.guardianId != null -> guardians.findById(input.guardianId).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Guardian", input.guardianId)
            input.guardian != null -> findOrCreateGuardian(input.guardian)
            else -> throw DomainException("guardian-required", "Give guardianId or guardian")
        }
        val link = links.findByStudentIdAndGuardianIdAndDeletedAtIsNull(s.id, g.id) ?: StudentGuardian(s.id, g.id, input.relation)
        link.relation = input.relation
        input.isPrimary?.let { link.isPrimary = it }
        input.financiallyResponsible?.let { link.financiallyResponsible = it }
        input.canPickup?.let { link.canPickup = it }
        input.canView?.let { link.canView = it }
        val existing = links.findAllByStudentIdAndDeletedAtIsNull(s.id)
        if (existing.none { it.id != link.id && it.isPrimary }) link.isPrimary = true
        if (link.isPrimary) existing.filter { it.id != link.id && it.isPrimary }.forEach { it.isPrimary = false; links.save(it) }
        links.save(link)
        if (link.canView) grantParentAccess(g)
        audit.record("people.guardian.link", "Student", s.id, after = mapOf("guardianId" to g.id, "relation" to link.relation, "canView" to link.canView))
        return link to g
    }

    /** Guardians are de-duplicated by phone (R2.1 / AT-2.2): the same parent of several children is one record. */
    fun findOrCreateGuardian(input: GuardianInput): Guardian {
        val phone = Phones.require(input.phone, "phone")
        guardians.findByPhoneAndDeletedAtIsNull(phone)?.let { return it }
        if (input.fullName.ar.isBlank()) throw DomainException("name-required", "The guardian's Arabic name is required")
        input.email?.let { if (!Regex("^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$").matches(it)) throw DomainException("invalid-email", "Invalid email") }
        val g = Guardian(input.fullName, phone).apply {
            email = input.email?.trim()?.lowercase()
            occupation = input.occupation?.trim()
            nationalIdEnc = nids.normalize(input.nationalId)?.let(nids::encrypt)
        }
        guardians.save(g)
        audit.record("people.guardian.create", "Guardian", g.id)
        return g
    }

    private fun grantParentAccess(g: Guardian) {
        val userId = g.userId ?: identity.ensureUser(EnsureUser(displayName = g.fullName.ar, phone = g.phone, email = g.email, personType = PersonType.GUARDIAN, personId = g.id))
            .also { g.userId = it; guardians.save(g) }
        identity.grantSystemRole(userId, "parent", ScopeType.CHILDREN, g.id)
    }

    @Transactional(readOnly = true)
    fun listGuardians(q: String?, cursor: String?, limit: Int): Page<Guardian> {
        val p = MapSqlParameterSource()
        val where = mutableListOf("g.deleted_at is null")
        q?.trim()?.takeIf { it.isNotEmpty() }?.let {
            where += "(g.full_name->>'ar' ilike :q or g.full_name->>'en' ilike :q or g.phone_e164 like :q)"
            p.addValue("q", "%" + it.replace("%", "\\%").replace("_", "\\_") + "%")
        }
        DataScope.branches()?.let { b ->
            if (b.isEmpty()) return Page(emptyList(), null)
            where += "exists (select 1 from people.student_guardian sg join people.student s on s.id = sg.student_id where sg.guardian_id = g.id and sg.deleted_at is null and s.branch_id in (:branches))"
            p.addValue("branches", b)
        }
        cursor?.let { where += "g.id > :cursor"; p.addValue("cursor", UUID.fromString(it)) }
        val n = limit.coerceIn(1, 200)
        p.addValue("limit", n + 1)
        val ids = named.queryForList("select g.id from people.guardian g where ${where.joinToString(" and ")} order by g.id limit :limit", p, UUID::class.java)
        val page = ids.filterNotNull().take(n)
        val byId = guardians.findAllById(page).associateBy { it.id }
        return Page(page.mapNotNull { byId[it] }, if (ids.size > n) page.last().toString() else null)
    }

    fun createGuardian(input: GuardianInput): Guardian {
        val phone = Phones.require(input.phone, "phone")
        if (guardians.findByPhoneAndDeletedAtIsNull(phone) != null) throw ConflictException("duplicate-phone", "A guardian with this phone exists")
        return findOrCreateGuardian(input)
    }

    // ---- enrollments ----

    @Transactional(readOnly = true)
    fun enrollmentsOf(studentId: UUID): List<Enrollment> = visible(studentId).let { enrollments.findAllByStudentIdAndDeletedAtIsNullOrderByEnrolledOnDesc(studentId) }

    fun enroll(studentId: UUID, yearId: UUID, classId: UUID, on: LocalDate, feeStructureId: UUID? = null, installmentPlanId: UUID? = null): Enrollment {
        val s = visible(studentId)
        if (s.status !in setOf(StudentStatus.ACTIVE, StudentStatus.APPLICANT)) throw ConflictException("student-inactive", "Only active students can be enrolled")
        enrollments.findByStudentIdAndLeftOnIsNullAndDeletedAtIsNull(studentId)?.let {
            throw ConflictException("already-enrolled", "The student is already enrolled; use a class transfer")
        }
        val e = open(s, yearId, classId, on, feeStructureId, installmentPlanId)
        s.status = StudentStatus.ACTIVE
        students.save(s)
        return e
    }

    private fun open(s: Student, yearId: UUID, classId: UUID, on: LocalDate, feeStructureId: UUID? = null, installmentPlanId: UUID? = null): Enrollment {
        val c = academic.classInfo(classId) ?: throw NotFoundException("ClassSection", classId)
        if (c.academicYearId != yearId) throw DomainException("year-mismatch", "The class belongs to another academic year")
        if (c.branchId != s.branchId) throw DomainException("branch-mismatch", "The class belongs to another branch")
        val year = academic.year(yearId) ?: throw NotFoundException("AcademicYear", yearId)
        if (year.status == "CLOSED") throw ConflictException("year-closed", "The academic year is closed")
        if (on.isBefore(year.startsOn) || on.isAfter(year.endsOn)) throw DomainException("outside-year", "The enrollment date is outside the academic year")
        c.capacity?.let { cap ->
            val count = enrollments.findAllByClassSectionIdInAndLeftOnIsNullAndDeletedAtIsNull(listOf(classId)).size
            if (count >= cap) throw ConflictException("class-full", "The class has reached its capacity of $cap")
        }
        val e = enrollments.save(Enrollment(s.id, yearId, classId, on))
        outbox.append(StudentEnrolled(TaallamContext.require().requireTenant(), s.id, e.id, yearId, classId, s.branchId, on, feeStructureId, installmentPlanId))
        audit.record("people.enrollment.create", "Student", s.id, after = mapOf("classId" to classId, "on" to on))
        return e
    }

    /** R2.7: class/branch transfers, transfer out, withdrawal, graduation and reactivation, effective on a date. */
    fun lifecycle(studentId: UUID, action: LifecycleAction, on: LocalDate, targetClassId: UUID?, targetBranchId: UUID?, reason: String?): Student {
        val s = visible(studentId)
        val current = enrollments.findByStudentIdAndLeftOnIsNullAndDeletedAtIsNull(studentId)
        val tenant = TaallamContext.require().requireTenant()
        fun requireCurrent() = current ?: throw ConflictException("not-enrolled", "The student has no current enrollment")
        when (action) {
            LifecycleAction.TRANSFER_CLASS -> {
                val e = requireCurrent()
                val target = targetClassId ?: throw DomainException("target-required", "targetClassId is required")
                if (target == e.classSectionId) throw DomainException("same-class", "The student is already in this class")
                e.close(on.minusDays(1), EnrollmentStatus.ENROLLED, reason ?: "TRANSFER_CLASS")
                enrollments.saveAndFlush(e)
                open(s, e.academicYearId, target, on)
            }
            LifecycleAction.TRANSFER_BRANCH -> {
                val branch = targetBranchId ?: throw DomainException("target-required", "targetBranchId is required")
                requireBranch(branch)
                if (branch == s.branchId) throw DomainException("same-branch", "The student is already in this branch")
                current?.let { it.close(on.minusDays(1), EnrollmentStatus.TRANSFERRED_OUT, reason ?: "TRANSFER_BRANCH"); enrollments.saveAndFlush(it) }
                s.branchId = branch
                students.save(s)
                targetClassId?.let { cid ->
                    val c = academic.classInfo(cid) ?: throw NotFoundException("ClassSection", cid)
                    open(s, c.academicYearId, cid, on)
                }
            }
            LifecycleAction.TRANSFER_OUT, LifecycleAction.WITHDRAW, LifecycleAction.GRADUATE -> {
                if (s.status != StudentStatus.ACTIVE) throw ConflictException("student-inactive", "The student is not active")
                val (es, ss) = when (action) {
                    LifecycleAction.TRANSFER_OUT -> EnrollmentStatus.TRANSFERRED_OUT to StudentStatus.TRANSFERRED
                    LifecycleAction.WITHDRAW -> EnrollmentStatus.WITHDRAWN to StudentStatus.WITHDRAWN
                    else -> EnrollmentStatus.GRADUATED to StudentStatus.GRADUATED
                }
                current?.let { it.close(on, es, reason ?: action.name); enrollments.save(it) }
                s.status = ss
                students.save(s)
                outbox.append(StudentLeft(tenant, s.id, action.name, on))
            }
            LifecycleAction.REACTIVATE -> {
                if (s.status == StudentStatus.ACTIVE) throw ConflictException("student-active", "The student is already active")
                s.status = StudentStatus.ACTIVE
                students.save(s)
                targetClassId?.let { cid ->
                    val c = academic.classInfo(cid) ?: throw NotFoundException("ClassSection", cid)
                    open(s, c.academicYearId, cid, on)
                }
            }
        }
        audit.record("people.student.lifecycle", "Student", s.id, after = mapOf("action" to action.name, "on" to on, "reason" to reason))
        return s
    }

    // ---- documents ----

    @Transactional(readOnly = true)
    fun documentsOf(studentId: UUID): List<PersonDocument> = visible(studentId).let { documents.findAllByOwnerIdAndDeletedAtIsNullOrderByCreatedAt(studentId) }

    fun addDocument(studentId: UUID, type: DocType, fileId: UUID, expiresOn: LocalDate?): PersonDocument {
        visible(studentId)
        files.requireOwnReadyFile(fileId, FilePurpose.DOCUMENT)
        val d = documents.save(PersonDocument(studentId, "STUDENT", type, fileId, expiresOn))
        audit.record("people.document.add", "Student", studentId, after = mapOf("docType" to type, "fileId" to fileId))
        return d
    }

    /** Attaches a file already validated elsewhere (admission documents uploaded by the applicant's registrar). */
    fun attachDocument(studentId: UUID, type: DocType, fileId: UUID): PersonDocument =
        documents.save(PersonDocument(studentId, "STUDENT", type, fileId, null))

    /** Used by the files module to authorize downloads of documents and photos attached to students. */
    @Transactional(readOnly = true)
    fun canReadFile(fileId: UUID): Boolean? {
        val docs = documents.findAllByFileIdAndDeletedAtIsNull(fileId)
        if (docs.isEmpty()) return null
        val ctx = TaallamContext.require()
        if (!app.taallam.platform.security.PermissionMatcher.anyMatches(ctx.permissions, "people:document:view")) return false
        val scope = scopes.current()
        return docs.any { d -> students.findById(d.ownerId).orElse(null)?.let { s -> scope.allows(s, currentClasses(listOf(s.id))[s.id]) } == true }
    }

    // ---- medical (encrypted) ----

    @Transactional // viewing medical data is audited
    fun medicalOf(studentId: UUID): MedicalData {
        visible(studentId)
        val m = medical.findByStudentId(studentId) ?: return MedicalData(null, null, null, null, null, emptyList())
        audit.record("people.medical.view", "Student", studentId)
        return MedicalData(
            m.bloodType, enc.decrypt(m.allergiesEnc), enc.decrypt(m.conditionsEnc), enc.decrypt(m.medicationsEnc), m.alertSummary,
            enc.decrypt(m.emergencyContactsEnc)?.let { json.readValue<List<Map<String, String?>>>(it) } ?: emptyList(),
        )
    }

    fun updateMedical(studentId: UUID, data: MedicalData): MedicalData {
        visible(studentId)
        data.bloodType?.let { if (it.isNotBlank() && it !in setOf("A+", "A-", "B+", "B-", "AB+", "AB-", "O+", "O-")) throw DomainException("invalid-blood-type", "Unknown blood type $it") }
        if ((data.alertSummary?.length ?: 0) > 200) throw DomainException("alert-too-long", "alertSummary must be at most 200 characters")
        val contacts = data.emergencyContacts.orEmpty().map { c ->
            mapOf("name" to c["name"]?.trim(), "phone" to Phones.require(c["phone"], "emergency contact phone"), "relation" to c["relation"]?.trim())
        }
        val m = medical.findByStudentId(studentId) ?: MedicalProfile(studentId)
        m.bloodType = data.bloodType?.takeIf { it.isNotBlank() }
        m.allergiesEnc = enc.encrypt(data.allergies?.takeIf { it.isNotBlank() })
        m.conditionsEnc = enc.encrypt(data.conditions?.takeIf { it.isNotBlank() })
        m.medicationsEnc = enc.encrypt(data.medications?.takeIf { it.isNotBlank() })
        m.alertSummary = data.alertSummary?.trim()?.takeIf { it.isNotEmpty() }
        m.emergencyContactsEnc = enc.encrypt(json.writeValueAsString(contacts))
        medical.save(m)
        audit.record("people.medical.update", "Student", studentId)
        return MedicalData(m.bloodType, data.allergies, data.conditions, data.medications, m.alertSummary, contacts)
    }

    // ---- read helpers shared with other services ----

    @Transactional(readOnly = true)
    fun summaries(ids: List<UUID>): List<StudentSummary> {
        if (ids.isEmpty()) return emptyList()
        val byId = students.findAllById(ids).filter { !it.isDeleted }.associateBy { it.id }
        val current = currentClasses(byId.keys)
        val classes = academic.classes(current.values.toSet())
        val alerts = medical.findAllByStudentIdIn(byId.keys).filter { !it.alertSummary.isNullOrBlank() }.map { it.studentId }.toSet()
        return ids.mapNotNull { id ->
            byId[id]?.let { s ->
                val cid = current[id]
                StudentSummary(s.id, s.studentCode, s.fullName, s.photoFileId?.let(files::signedUrl), cid, cid?.let { classes[it]?.name }, s.status.name, id in alerts)
            }
        }
    }

    @Transactional(readOnly = true)
    fun currentClasses(studentIds: Collection<UUID>): Map<UUID, UUID> =
        if (studentIds.isEmpty()) emptyMap() else enrollments.findAllByStudentIdInAndLeftOnIsNullAndDeletedAtIsNull(studentIds).associate { it.studentId to it.classSectionId }

    /** Loads a student the caller may see, or 404 (never reveals that an out-of-scope record exists). */
    fun visible(id: UUID): Student {
        val s = students.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Student", id)
        val scope = scopes.current()
        val currentClass = if (scope is StudentScope.Teaching) currentClasses(listOf(id))[id] else null
        if (!scope.allows(s, currentClass)) throw NotFoundException("Student", id)
        return s
    }

    private fun requireBranch(branchId: UUID) {
        if (branchId !in tenancy.branchIds()) throw NotFoundException("Branch", branchId)
        DataScope.requireBranch(branchId)
    }
}
