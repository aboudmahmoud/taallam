package app.taallam.finance.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.Money
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class FeeItemDto(
    val id: UUID? = null, val code: String, val name: LocalizedText, val kind: FeeKind, val optional: Boolean? = null, val taxable: Boolean? = null,
)

data class StructureLineDto(val feeItemId: UUID, val amount: MoneyDto)
data class InstallmentDto(val dueOn: LocalDate, val sharePct: BigDecimal)
data class PlanDto(val id: UUID? = null, val name: LocalizedText, val isDefault: Boolean? = null, val installments: List<InstallmentDto>)

/** Contract schema FeeStructure. */
data class FeeStructureDto(
    val id: UUID? = null,
    val academicYearId: UUID,
    val gradeNodeId: UUID,
    val name: LocalizedText,
    val currency: String,
    val status: StructureStatus? = null,
    val lines: List<StructureLineDto>,
    val installmentPlans: List<PlanDto>,
    val total: MoneyDto? = null,
)

data class AssignBody(
    val installmentPlanId: UUID,
    val studentIds: List<UUID>? = null,
    val classIds: List<UUID>? = null,
    val optionalFeeItemIds: List<UUID>? = null,
)

data class DiscountRuleDto(
    val id: UUID? = null, val kind: DiscountKind, val name: LocalizedText, val valueType: ValueType, val value: BigDecimal,
    val conditions: Map<String, Any?>? = null, val feeItemIds: List<UUID>? = null, val requiresApproval: Boolean? = null,
)

data class DiscountGrantDto(
    val id: UUID? = null, val studentId: UUID, val ruleId: UUID, val amount: MoneyDto? = null, val justification: String? = null, val status: GrantStatus? = null,
)

data class ReviewDecision(val decision: String, val comment: String? = null)

/** Fee catalogue, structures, assignment and discounts (M19, R19.1–R19.3). */
@Service
@Transactional
class FeeService(
    private val items: FeeItemRepository,
    private val structures: FeeStructureRepository,
    private val structureLines: FeeStructureLineRepository,
    private val plans: InstallmentPlanRepository,
    private val installments: InstallmentRepository,
    private val assignments: FeeAssignmentRepository,
    private val rules: DiscountRuleRepository,
    private val grants: DiscountGrantRepository,
    private val billing: Billing,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val access: FinanceAccess,
    private val calendar: FinanceCalendar,
    private val jobs: JobService,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
) {
    // ---- fee items ----

    @Transactional(readOnly = true)
    fun listItems(): List<FeeItemDto> = items.findAllByDeletedAtIsNullOrderByCode().map { it.dto() }

    fun createItem(b: FeeItemDto): FeeItemDto {
        val code = b.code.trim()
        if (code.isEmpty() || code.length > 32) throw DomainException("invalid-code", "Code must be 1–32 characters")
        if (items.findByCodeAndDeletedAtIsNull(code) != null) throw ConflictException("duplicate-code", "Fee item $code already exists", mapOf("code" to code))
        val item = items.save(FeeItem(code, b.name, b.kind, b.optional ?: false, b.taxable ?: false))
        audit.record("finance.fee-item.create", "FeeItem", item.id, after = mapOf("code" to code, "kind" to b.kind.name))
        return item.dto()
    }

    // ---- structures ----

    @Transactional(readOnly = true)
    fun listStructures(yearId: UUID?): List<FeeStructureDto> {
        val list = (if (yearId != null) structures.findAllByAcademicYearIdAndDeletedAtIsNullOrderByCreatedAt(yearId) else structures.findAllByDeletedAtIsNullOrderByCreatedAt())
            .filter { s -> access.branches()?.contains(s.branchId) ?: true }
        return dtos(list)
    }

    fun createStructure(b: FeeStructureDto): FeeStructureDto {
        val year = academic.year(b.academicYearId) ?: throw NotFoundException("AcademicYear", b.academicYearId)
        access.requireBranch(year.branchId)
        val grade = academic.gradeNode(b.gradeNodeId)?.takeIf { it.branchId == year.branchId } ?: throw NotFoundException("GradeNode", b.gradeNodeId)
        val currency = runCatching { CurrencyCode(b.currency) }.getOrElse { throw DomainException("invalid-currency", "Unknown currency ${b.currency}") }
        if (b.lines.isEmpty()) throw DomainException("structure-empty", "A fee structure needs at least one line")
        if (b.lines.map { it.feeItemId }.toSet().size != b.lines.size) throw DomainException("duplicate-fee-item", "Each fee item may appear once")
        if (b.lines.any { it.amount.currency != currency.code || it.amount.amountMinor < 0 }) throw DomainException("invalid-amount", "Line amounts must be non-negative in ${currency.code}")
        val known = items.findAllById(b.lines.map { it.feeItemId }).filter { !it.isDeleted }.map { it.id }.toSet()
        b.lines.firstOrNull { it.feeItemId !in known }?.let { throw NotFoundException("FeeItem", it.feeItemId) }
        if (b.installmentPlans.isEmpty()) throw DomainException("plan-required", "At least one installment plan is required")
        b.installmentPlans.forEachIndexed { i, p ->
            if (p.installments.isEmpty()) throw DomainException("plan-empty", "Plan ${i + 1} has no installments")
            val sum = p.installments.fold(BigDecimal.ZERO) { a, x -> a + x.sharePct }
            if (sum.compareTo(BigDecimal(100)) != 0) {
                throw DomainException("shares-must-total-100", "Installment shares of plan ${i + 1} total $sum, not 100", mapOf("plan" to i, "total" to sum))
            }
            if (p.installments.any { it.sharePct <= BigDecimal.ZERO }) throw DomainException("invalid-share", "Shares must be positive")
            if (p.installments.zipWithNext().any { (a, c) -> !c.dueOn.isAfter(a.dueOn) }) throw DomainException("due-dates-order", "Installment due dates must increase")
        }
        val defaults = b.installmentPlans.count { it.isDefault == true }
        if (defaults > 1) throw DomainException("multiple-default-plans", "Only one plan may be the default")
        val total = b.lines.sumOf { it.amount.amountMinor }
        val s = structures.save(FeeStructure(year.branchId, year.id, grade.id, b.name, currency.code, b.status ?: StructureStatus.ACTIVE, total))
        structureLines.saveAll(b.lines.map { FeeStructureLine(s.id, it.feeItemId, it.amount.amountMinor) })
        b.installmentPlans.forEachIndexed { i, p ->
            val plan = plans.save(InstallmentPlan(s.id, p.name, p.isDefault ?: (defaults == 0 && i == 0)))
            installments.saveAll(p.installments.mapIndexed { n, x -> Installment(plan.id, n + 1, x.dueOn, x.sharePct) })
        }
        audit.record("finance.fee-structure.create", "FeeStructure", s.id, after = mapOf("total" to total, "currency" to currency.code))
        return dtos(listOf(s)).single()
    }

    /** Assigns a structure to students and classes in a background job; per student, so one failure does not undo others. */
    fun assign(structureId: UUID, b: AssignBody): JobView {
        val s = structures.findById(structureId).filter { !it.isDeleted }.orElseThrow { NotFoundException("FeeStructure", structureId) }
        access.requireBranch(s.branchId)
        if (s.status != StructureStatus.ACTIVE) throw DomainException("structure-not-active", "Only an active structure can be assigned")
        val plan = plans.findById(b.installmentPlanId).filter { it.structureId == s.id && !it.isDeleted }
            .orElseThrow { NotFoundException("InstallmentPlan", b.installmentPlanId) }
        val optional = b.optionalFeeItemIds.orEmpty().toSet()
        if (b.studentIds.isNullOrEmpty() && b.classIds.isNullOrEmpty()) throw DomainException("no-targets", "Give studentIds or classIds")
        val today = calendar.today()
        val classStudents = if (b.classIds.isNullOrEmpty()) emptyList() else {
            val classes = academic.classes(b.classIds)
            b.classIds.firstOrNull { classes[it]?.academicYearId != s.academicYearId }?.let { throw NotFoundException("ClassSection", it) }
            people.rosters(b.classIds, today).values.flatten()
        }
        val targets = (b.studentIds.orEmpty() + classStudents).distinct()
        val branches = people.studentBranches(targets)
        targets.firstOrNull { branches[it] != s.branchId }?.let { throw DomainException("student-not-in-branch", "Student $it is not in the structure's branch", mapOf("studentId" to it)) }
        return jobs.start("finance.assign-fees") { progress ->
            var assigned = 0
            var skipped = 0
            var invoiceCount = 0
            targets.forEachIndexed { i, studentId ->
                val n = tx.newTransaction { assignOne(s.id, plan.id, studentId, optional) }
                if (n == null) skipped++ else { assigned++; invoiceCount += n }
                progress.update((i + 1) * 100 / targets.size)
            }
            JobOutcome(result = mapOf("assigned" to assigned, "skipped" to skipped, "invoices" to invoiceCount))
        }
    }

    /** Creates the assignment and one invoice per installment; returns the invoice count, or null when already assigned. */
    fun assignOne(structureId: UUID, planId: UUID, studentId: UUID, optionalItems: Set<UUID>): Int? {
        if (assignments.findByStudentIdAndStructureIdAndStatusAndDeletedAtIsNull(studentId, structureId, "ACTIVE") != null) return null
        val s = structures.findById(structureId).get()
        val itemById = items.findAllById(structureLines.findAllByStructureIdAndDeletedAtIsNull(s.id).map { it.feeItemId }).associateBy { it.id }
        val lines = structureLines.findAllByStructureIdAndDeletedAtIsNull(s.id)
            .filter { val item = itemById.getValue(it.feeItemId); !item.optional || item.id in optionalItems }
            .filter { it.amountMinor > 0 }
        val parts = installments.findAllByPlanIdInAndDeletedAtIsNullOrderByOrdinal(listOf(planId))
        val assignment = assignments.save(FeeAssignment(studentId, s.id, planId, optionalItems.toList()))
        val currency = CurrencyCode(s.currency)
        val perLine = lines.associateWith { Money(it.amountMinor, currency).allocate(parts.map { p -> p.sharePct }) }
        var created = 0
        parts.forEachIndexed { idx, inst ->
            val newLines = lines.mapNotNull { l ->
                val amount = perLine.getValue(l)[idx].amountMinor
                if (amount == 0L) null else NewLine(l.feeItemId, itemById.getValue(l.feeItemId).name, amount)
            }
            if (newLines.isEmpty()) return@forEachIndexed
            val inv = billing.createInvoice(studentId, s.branchId, inst.dueOn, newLines, s.currency, InvoiceSource.ASSIGNMENT, "assign:${assignment.id}:${inst.ordinal}")
            inv.assignmentId = assignment.id
            inv.installmentId = inst.id
            created++
        }
        autoGrants(studentId)
        billing.applyApprovedGrants(studentId)
        return created
    }

    /** Requests sibling and staff-child discounts the student qualifies for (R19.3); auto-approved rules apply at once. */
    private fun autoGrants(studentId: UUID) {
        val auto = rules.findAllByDeletedAtIsNullOrderByCreatedAt().filter { it.kind == DiscountKind.SIBLING || it.kind == DiscountKind.STAFF_CHILD }
        if (auto.isEmpty()) return
        val order by lazy { people.siblingOrder(listOf(studentId))[studentId] ?: 1 }
        val staffChild by lazy { studentId in people.staffChildren(listOf(studentId)) }
        auto.forEach { rule ->
            val eligible = when (rule.kind) {
                DiscountKind.SIBLING -> order >= siblingFrom(rule)
                else -> staffChild
            }
            if (!eligible || grants.existsByStudentIdAndRuleIdAndStatusInAndDeletedAtIsNull(studentId, rule.id, OPEN_GRANT)) return@forEach
            newGrant(studentId, rule, null, null)
        }
    }

    // ---- discount rules and grants ----

    @Transactional(readOnly = true)
    fun listRules(): List<DiscountRuleDto> = rules.findAllByDeletedAtIsNullOrderByCreatedAt().map { it.dto() }

    fun createRule(b: DiscountRuleDto): DiscountRuleDto {
        if (b.value <= BigDecimal.ZERO) throw DomainException("invalid-value", "Value must be positive")
        if (b.valueType == ValueType.PERCENT && b.value > BigDecimal(100)) throw DomainException("invalid-value", "A percent cannot exceed 100")
        val feeItems = b.feeItemIds.orEmpty()
        val known = items.findAllById(feeItems).filter { !it.isDeleted }.map { it.id }.toSet()
        feeItems.firstOrNull { it !in known }?.let { throw NotFoundException("FeeItem", it) }
        if (b.kind == DiscountKind.SIBLING) {
            val from = (b.conditions?.get("siblingOrderFrom") as? Number)?.toInt() ?: 2
            if (from < 2) throw DomainException("invalid-condition", "siblingOrderFrom must be at least 2")
        }
        val currency = if (b.valueType == ValueType.FIXED) calendar.currency() else null
        val r = rules.save(DiscountRule(b.kind, b.name, b.valueType, b.value, b.conditions.orEmpty(), feeItems, b.requiresApproval ?: true, currency))
        audit.record("finance.discount-rule.create", "DiscountRule", r.id, after = mapOf("kind" to b.kind.name, "valueType" to b.valueType.name, "value" to b.value))
        return r.dto()
    }

    @Transactional(readOnly = true)
    fun listGrants(status: GrantStatus?): List<DiscountGrantDto> {
        val list = if (status == null) grants.findAllByDeletedAtIsNullOrderByCreatedAtDesc() else grants.findAllByStatusAndDeletedAtIsNullOrderByCreatedAtDesc(status)
        val branches = people.studentBranches(list.map { it.studentId }.distinct())
        return list.filter { g -> branches[g.studentId]?.let { access.visible(g.studentId, it) } ?: false }.map { it.dto() }
    }

    fun requestGrant(b: DiscountGrantDto): DiscountGrantDto {
        access.requireStudent(b.studentId)
        val rule = rules.findById(b.ruleId).filter { !it.isDeleted }.orElseThrow { NotFoundException("DiscountRule", b.ruleId) }
        when (rule.kind) {
            DiscountKind.SIBLING -> {
                val order = people.siblingOrder(listOf(b.studentId))[b.studentId] ?: 1
                if (order < siblingFrom(rule)) throw DomainException("not-eligible", "The student is sibling number $order", mapOf("siblingOrder" to order))
            }
            DiscountKind.STAFF_CHILD -> if (b.studentId !in people.staffChildren(listOf(b.studentId))) throw DomainException("not-eligible", "No guardian of the student is a staff member")
            DiscountKind.MANUAL, DiscountKind.MERIT -> if (b.justification.isNullOrBlank()) throw DomainException("justification-required", "A justification is required")
            DiscountKind.EARLY_PAYMENT -> Unit
        }
        if (grants.existsByStudentIdAndRuleIdAndStatusInAndDeletedAtIsNull(b.studentId, rule.id, OPEN_GRANT)) {
            throw ConflictException("grant-exists", "The student already has this discount", mapOf("ruleId" to rule.id))
        }
        val override = b.amount?.takeIf { rule.kind == DiscountKind.MANUAL }
        return newGrant(b.studentId, rule, b.justification, override).dto()
    }

    private fun newGrant(studentId: UUID, rule: DiscountRule, justification: String?, override: MoneyDto?): DiscountGrant {
        val amount = override?.toMoney() ?: billing.grantAmount(rule, studentId)
        if (amount.amountMinor <= 0 && override != null) throw DomainException("invalid-amount", "The amount must be positive")
        val user = TaallamContext.require().userId
        val g = grants.save(
            DiscountGrant(studentId, rule.id, amount.amountMinor, amount.currency.code, justification, if (rule.requiresApproval) GrantStatus.PENDING else GrantStatus.APPROVED, user),
        )
        audit.record("finance.discount-grant.request", "DiscountGrant", g.id, after = mapOf("studentId" to studentId, "amount" to amount.amountMinor, "status" to g.status.name))
        if (g.status == GrantStatus.APPROVED) billing.apply(g, rule)
        return g
    }

    /** Approval by someone other than the requester (four-eyes, R19.3); approval applies the discount to unpaid invoices. */
    fun reviewGrant(id: UUID, b: ReviewDecision): DiscountGrantDto {
        val g = grants.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("DiscountGrant", id) }
        access.requireStudent(g.studentId)
        if (g.status != GrantStatus.PENDING) throw ConflictException("already-reviewed", "The grant was already ${g.status}", mapOf("status" to g.status.name))
        val user = TaallamContext.require().requireUser()
        if (g.requestedBy == user) throw DomainException("self-approval", "The requester cannot review their own discount")
        g.status = when (b.decision) {
            "APPROVE" -> GrantStatus.APPROVED
            "REJECT", "RETURN" -> GrantStatus.REJECTED
            else -> throw DomainException("invalid-decision", "Unknown decision ${b.decision}")
        }
        g.reviewedBy = user
        g.reviewedAt = Instant.now()
        g.reviewComment = b.comment
        grants.save(g)
        audit.record("finance.discount-grant.review", "DiscountGrant", g.id, after = mapOf("status" to g.status.name))
        if (g.status == GrantStatus.APPROVED) {
            val rule = rules.findById(g.ruleId).get()
            if (rule.valueType == ValueType.PERCENT) {
                // Invoices may have changed since the request: recompute, never beyond what was requested.
                g.amountMinor = minOf(g.amountMinor, billing.grantAmount(rule, g.studentId).amountMinor).coerceAtLeast(0)
            }
            billing.apply(g, rule)
        }
        return g.dto()
    }

    private fun siblingFrom(rule: DiscountRule) = (rule.conditions["siblingOrderFrom"] as? Number)?.toInt() ?: 2

    private fun dtos(list: List<FeeStructure>): List<FeeStructureDto> {
        if (list.isEmpty()) return emptyList()
        val ids = list.map { it.id }
        val linesBy = structureLines.findAllByStructureIdInAndDeletedAtIsNull(ids).groupBy { it.structureId }
        val plansBy = plans.findAllByStructureIdInAndDeletedAtIsNull(ids).groupBy { it.structureId }
        val instBy = installments.findAllByPlanIdInAndDeletedAtIsNullOrderByOrdinal(plansBy.values.flatten().map { it.id }).groupBy { it.planId }
        return list.map { s ->
            FeeStructureDto(
                s.id, s.academicYearId, s.gradeNodeId, s.name, s.currency, s.status,
                linesBy[s.id].orEmpty().map { StructureLineDto(it.feeItemId, MoneyDto.of(it.amountMinor, s.currency)) },
                plansBy[s.id].orEmpty().map { p -> PlanDto(p.id, p.name, p.isDefault, instBy[p.id].orEmpty().map { InstallmentDto(it.dueOn, it.sharePct.stripTrailingZeros()) }) },
                MoneyDto.of(s.totalMinor, s.currency),
            )
        }
    }

    companion object {
        val OPEN_GRANT = listOf(GrantStatus.PENDING, GrantStatus.APPROVED)
    }
}

private fun FeeItem.dto() = FeeItemDto(id, code, name, kind, optional, taxable)

private fun DiscountRule.dto() = DiscountRuleDto(id, kind, name, valueType, value.stripTrailingZeros(), conditions, feeItemIds, requiresApproval)

private fun DiscountGrant.dto() = DiscountGrantDto(id, studentId, ruleId, MoneyDto.of(amountMinor, currency), justification, status)
