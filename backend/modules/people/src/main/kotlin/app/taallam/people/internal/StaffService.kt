package app.taallam.people.internal

import app.taallam.academic.AcademicApi
import app.taallam.identity.EnsureUser
import app.taallam.identity.IdentityApi
import app.taallam.identity.domain.PersonType
import app.taallam.kernel.ConflictException
import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.TeachingScopeProvider
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import org.springframework.beans.factory.ObjectProvider
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.time.Clock
import java.time.LocalDate
import java.util.UUID

data class StaffInput(
    val branchId: UUID, val fullName: LocalizedText, val phone: String?, val email: String?, val jobTitle: String, val maxWeeklyPeriods: Int?,
    val teachables: List<Pair<UUID, UUID?>>?, val qualifications: List<Triple<String, String?, Int?>>?,
)

data class ContractInput(
    val kind: ContractKind, val startsOn: LocalDate, val endsOn: LocalDate?, val payBasis: PayBasis,
    val monthly: Pair<Long, String>?, val perSession: Pair<Long, String>?,
)

data class StaffDetail(
    val staff: Staff, val teachables: List<StaffTeachable>, val qualifications: List<StaffQualification>, val contracts: List<StaffContract>,
    val currentWeeklyPeriods: Int,
)

@Service
@Transactional
class StaffService(
    private val staff: StaffRepository,
    private val contracts: StaffContractRepository,
    private val qualifications: StaffQualificationRepository,
    private val teachables: StaffTeachableRepository,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val identity: IdentityApi,
    private val sequences: CodeSequences,
    private val teaching: ObjectProvider<TeachingScopeProvider>,
    private val audit: AuditTrail,
    private val clock: Clock,
) {
    @Transactional(readOnly = true)
    fun list(q: String?, branchId: UUID?, cursor: String?, limit: Int): Page<StaffDetail> {
        val visible = DataScope.branches()
        val needle = q?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }
        val all = staff.findAllByDeletedAtIsNullOrderByStaffCode().filter { s ->
            (branchId == null || s.branchId == branchId) && (visible == null || s.branchId in visible) &&
                (needle == null || s.fullName.ar.lowercase().contains(needle) || s.fullName.en?.lowercase()?.contains(needle) == true ||
                    s.staffCode.lowercase().contains(needle) || s.phone?.contains(needle) == true)
        }
        val start = cursor?.let { c -> all.indexOfFirst { it.staffCode > c }.let { if (it < 0) all.size else it } } ?: 0
        val n = limit.coerceIn(1, 200)
        val page = all.drop(start).take(n)
        return Page(page.map(::detailOf), if (start + page.size < all.size) page.last().staffCode else null)
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): StaffDetail = detailOf(visible(id))

    fun create(input: StaffInput, explicitCode: String? = null): StaffDetail {
        validate(input, null)
        val code = explicitCode?.trim()?.also {
            if (!Regex("^[A-Za-z0-9-]{2,32}$").matches(it)) throw DomainException("invalid-code", "Staff code must be 2-32 letters, digits or dashes")
            if (staff.findByStaffCode(it) != null) throw ConflictException("duplicate-code", "Staff code $it exists")
        } ?: sequences.generate("staff", "ST{SEQ:4}", "", LocalDate.now(clock))
        val s = Staff(input.branchId, code, input.fullName, input.jobTitle.trim())
        s.phone = Phones.optional(input.phone, "phone")
        s.email = input.email?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }
        s.maxWeeklyPeriods = input.maxWeeklyPeriods
        staff.save(s)
        replaceChildren(s.id, input)
        if (s.phone != null || s.email != null) {
            s.userId = identity.ensureUser(EnsureUser(displayName = s.fullName.ar, phone = s.phone, email = s.email, personType = PersonType.STAFF, personId = s.id))
            staff.save(s)
        }
        audit.record("people.staff.create", "Staff", s.id, after = mapOf("staffCode" to code, "jobTitle" to s.jobTitle))
        return detailOf(s)
    }

    fun update(id: UUID, input: StaffInput, ifMatch: String?): StaffDetail {
        val s = visible(id)
        Versioning.check(s, ifMatch)
        validate(input, s)
        s.branchId = input.branchId; s.fullName = input.fullName; s.jobTitle = input.jobTitle.trim()
        s.phone = Phones.optional(input.phone, "phone")
        s.email = input.email?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }
        s.maxWeeklyPeriods = input.maxWeeklyPeriods
        staff.save(s)
        replaceChildren(s.id, input)
        audit.record("people.staff.update", "Staff", s.id)
        return detailOf(s)
    }

    private fun validate(input: StaffInput, self: Staff?) {
        if (input.branchId !in tenancy.branchIds()) throw NotFoundException("Branch", input.branchId)
        DataScope.requireBranch(input.branchId)
        if (input.fullName.ar.isBlank()) throw DomainException("name-required", "The Arabic name is required")
        if (input.jobTitle.isBlank()) throw DomainException("job-title-required", "jobTitle is required")
        if (input.maxWeeklyPeriods != null && input.maxWeeklyPeriods !in 0..60) throw DomainException("invalid-periods", "maxWeeklyPeriods must be 0..60")
        Phones.optional(input.phone, "phone")?.let { p -> staff.findByPhoneAndDeletedAtIsNull(p)?.let { if (it.id != self?.id) throw ConflictException("duplicate-phone", "Another staff member has this phone") } }
        input.teachables?.forEach { (subjectId, gradeId) ->
            academic.subject(subjectId) ?: throw NotFoundException("Subject", subjectId)
            gradeId?.let { academic.gradeNode(it) ?: throw NotFoundException("StructureNode", it) }
        }
        input.qualifications?.forEach { (title, _, year) ->
            if (title.isBlank()) throw DomainException("title-required", "Qualification title is required")
            if (year != null && year !in 1950..LocalDate.now(clock).year) throw DomainException("invalid-year", "Qualification year $year is not plausible")
        }
    }

    private fun replaceChildren(staffId: UUID, input: StaffInput) {
        input.teachables?.let { list ->
            teachables.deleteAll(teachables.findAllByStaffId(staffId))
            teachables.flush()
            teachables.saveAll(list.distinct().map { (s, g) -> StaffTeachable(staffId, s, g) })
        }
        input.qualifications?.let { list ->
            qualifications.deleteAll(qualifications.findAllByStaffId(staffId))
            qualifications.flush()
            qualifications.saveAll(list.map { (t, i, y) -> StaffQualification(staffId, t.trim(), i?.trim(), y) })
        }
    }

    /** R3.1. Salary amounts are in minor units of the contract currency. */
    fun addContract(staffId: UUID, input: ContractInput): StaffContract {
        visible(staffId)
        if (input.endsOn != null && input.endsOn.isBefore(input.startsOn)) throw DomainException("invalid-dates", "endsOn must not be before startsOn")
        val needMonthly = input.payBasis != PayBasis.PER_SESSION
        val needSession = input.payBasis != PayBasis.MONTHLY
        if (needMonthly && input.monthly == null) throw DomainException("monthly-required", "monthlySalary is required for ${input.payBasis}")
        if (needSession && input.perSession == null) throw DomainException("rate-required", "perSessionRate is required for ${input.payBasis}")
        val currencies = listOfNotNull(input.monthly?.second, input.perSession?.second).toSet()
        if (currencies.size > 1) throw DomainException("currency-mismatch", "Both amounts must use the same currency")
        listOfNotNull(input.monthly?.first, input.perSession?.first).forEach { if (it < 0) throw DomainException("invalid-amount", "Amounts must not be negative") }
        val currency = CurrencyCode(currencies.single()).code
        val overlapping = contracts.findAllByStaffIdAndDeletedAtIsNullOrderByStartsOnDesc(staffId).any { c ->
            !c.startsOn.isAfter(input.endsOn ?: LocalDate.MAX) && !(c.endsOn ?: LocalDate.MAX).isBefore(input.startsOn)
        }
        if (overlapping) throw ConflictException("contract-overlap", "The contract overlaps an existing contract; end that one first")
        val c = contracts.save(
            StaffContract(staffId, input.kind, input.startsOn, input.endsOn, input.payBasis, input.monthly?.first.takeIf { needMonthly }, input.perSession?.first.takeIf { needSession }, currency),
        )
        audit.record("people.staff.contract.add", "Staff", staffId, after = mapOf("kind" to c.kind, "payBasis" to c.payBasis, "startsOn" to c.startsOn))
        return c
    }

    @Transactional(readOnly = true)
    fun visible(id: UUID): Staff {
        val s = staff.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Staff", id)
        when (val scope = TaallamContext.require().scope) {
            is AccessScope.Self -> if (scope.personId != s.id) throw NotFoundException("Staff", id)
            is AccessScope.Assignments -> if (scope.teacherId != s.id) throw NotFoundException("Staff", id)
            else -> DataScope.branches()?.let { if (s.branchId !in it) throw NotFoundException("Staff", id) }
        }
        return s
    }

    private fun detailOf(s: Staff): StaffDetail = StaffDetail(
        s, teachables.findAllByStaffId(s.id), qualifications.findAllByStaffId(s.id),
        contracts.findAllByStaffIdAndDeletedAtIsNullOrderByStartsOnDesc(s.id),
        teaching.ifAvailable?.weeklyPeriodsOf(s.id, LocalDate.now(clock)) ?: 0,
    )
}
