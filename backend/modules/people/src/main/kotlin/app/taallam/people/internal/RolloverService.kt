package app.taallam.people.internal

import app.taallam.academic.AcademicApi
import app.taallam.academic.RolloverCommand
import app.taallam.academic.RolloverRunner
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PromotionDecisions
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.persistence.TenantTransactions
import org.springframework.beans.factory.ObjectProvider
import org.springframework.stereotype.Service
import java.util.UUID

enum class RolloverAction { PROMOTE, RETAIN, GRADUATE, WITHDRAW, MOVE, SKIP }

data class RolloverItem(
    val studentId: UUID,
    val studentCode: String,
    val fullName: LocalizedText,
    val action: RolloverAction,
    val fromClassId: UUID,
    val toClassId: UUID?,
    val toClassCode: String?,
    val problem: String?,
)

data class RolloverReport(
    val dryRun: Boolean,
    val fromAcademicYearId: UUID,
    val toAcademicYearId: UUID,
    val total: Int,
    val counts: Map<RolloverAction, Int>,
    val problems: Int,
    val items: List<RolloverItem>,
)

/**
 * Year-end rollover saga (C13, R1.7): promotes, retains, graduates or withdraws every student enrolled at the end of a
 * year into the next one. A dry run reports the plan without writing; a run applies it in ONE transaction, so the
 * user sees all of it or nothing. Students whose plan has a problem are skipped and listed.
 */
@Service
class RolloverService(
    private val tx: TenantTransactions,
    private val jobs: JobService,
    private val academic: AcademicApi,
    private val students: StudentRepository,
    private val enrollments: EnrollmentRepository,
    private val studentService: StudentService,
    private val decisions: ObjectProvider<PromotionDecisions>,
    private val audit: AuditTrail,
) : RolloverRunner {

    override fun start(fromYearId: UUID, request: RolloverCommand): UUID {
        val (from, to) = tx.newTransaction { validate(fromYearId, request) }
        if (request.promotionRule == "PASSED_ONLY" && decisions.ifAvailable == null) {
            throw DomainException("results-unavailable", "PASSED_ONLY needs published results; use ALL or MANUAL")
        }
        return jobs.start("rollover") { progress ->
            val report = tx.newTransaction {
                if (!request.dryRun && request.copyClasses) academic.copyClasses(from, to)
                val plan = plan(from, to, request)
                progress.update(50)
                if (!request.dryRun) apply(from, to, plan)
                plan
            }
            JobOutcome(result = report)
        }.id
    }

    private fun validate(fromYearId: UUID, request: RolloverCommand): Pair<UUID, UUID> {
        val from = academic.year(fromYearId) ?: throw NotFoundException("AcademicYear", fromYearId)
        val to = academic.year(request.targetAcademicYearId) ?: throw NotFoundException("AcademicYear", request.targetAcademicYearId)
        if (from.id == to.id) throw DomainException("same-year", "The target year must differ from the source year")
        if (from.branchId != to.branchId) throw DomainException("branch-mismatch", "Both years must belong to the same branch")
        if (to.status != "PLANNED") throw ConflictException("target-not-planned", "The target year must be PLANNED")
        if (!to.startsOn.isAfter(from.startsOn)) throw DomainException("target-before-source", "The target year must start after the source year")
        request.exceptions.forEach { e ->
            runCatching { RolloverAction.valueOf(e.action) }.getOrNull()?.takeIf { it in setOf(RolloverAction.RETAIN, RolloverAction.GRADUATE, RolloverAction.WITHDRAW, RolloverAction.MOVE) }
                ?: throw DomainException("invalid-action", "Unknown exception action ${e.action}")
            if (e.action == "MOVE" && e.targetClassId == null) throw DomainException("target-required", "MOVE needs targetClassId")
        }
        return from.id to to.id
    }

    private data class ClassRef(val id: UUID?, val code: String, val gradeId: UUID)

    private fun plan(fromId: UUID, toId: UUID, request: RolloverCommand): RolloverReport {
        val fromClasses = academic.classesOfYear(fromId)
        val target = academic.classesOfYear(toId).map { ClassRef(it.id, it.code, it.gradeNodeId) }.toMutableList()
        if (request.copyClasses) {
            val codes = target.map { it.code }.toSet()
            // Dry run: classes that the run would copy appear without an id.
            fromClasses.filter { it.code !in codes }.forEach { target += ClassRef(null, it.code, it.gradeNodeId) }
        }
        val targetByGrade = target.groupBy { it.gradeId }.mapValues { (_, l) -> l.sortedBy { it.code } }
        val fromByGrade = fromClasses.groupBy { it.gradeNodeId }.mapValues { (_, l) -> l.sortedBy { it.code } }
        val targetIds = academic.classesOfYear(toId).associateBy { it.id }

        val open = enrollments.findAllByClassSectionIdInAndLeftOnIsNullAndDeletedAtIsNull(fromClasses.map { it.id })
        val studentsById = students.findAllById(open.map { it.studentId }).associateBy { it.id }
        val exceptions = request.exceptions.associateBy { it.studentId }
        val passed = if (request.promotionRule == "PASSED_ONLY") decisions.ifAvailable!!.passed(open.map { it.studentId }, fromId) else emptyMap()
        val load = mutableMapOf<UUID, Int>()
        val fromById = fromClasses.associateBy { it.id }

        val items = open.sortedBy { studentsById[it.studentId]?.studentCode }.mapNotNull { e ->
            val s = studentsById[e.studentId] ?: return@mapNotNull null
            val cls = fromById.getValue(e.classSectionId)
            val ex = exceptions[s.id]
            val action = when {
                ex != null -> RolloverAction.valueOf(ex.action)
                request.promotionRule == "MANUAL" -> RolloverAction.SKIP
                request.promotionRule == "PASSED_ONLY" && passed[s.id] != true -> RolloverAction.RETAIN
                else -> if (academic.nextGrade(cls.gradeNodeId) == null) RolloverAction.GRADUATE else RolloverAction.PROMOTE
            }
            var problem: String? = null
            val dest: ClassRef? = when (action) {
                RolloverAction.PROMOTE, RolloverAction.RETAIN -> {
                    val grade = if (action == RolloverAction.PROMOTE) academic.nextGrade(cls.gradeNodeId)?.id else cls.gradeNodeId
                    val index = fromByGrade[cls.gradeNodeId]?.indexOfFirst { it.id == cls.id } ?: 0
                    val options = grade?.let { targetByGrade[it] }.orEmpty()
                    if (options.isEmpty()) { problem = "no class in the target grade"; null } else options[index.coerceAtMost(options.lastIndex).coerceAtLeast(0)]
                }
                RolloverAction.MOVE -> targetIds[ex!!.targetClassId]?.let { ClassRef(it.id, it.code, it.gradeNodeId) }
                    ?: run { problem = "target class is not in the target year"; null }
                else -> null
            }
            if (dest?.id != null) {
                val cap = targetIds[dest.id]?.capacity
                val n = (load[dest.id] ?: 0) + 1
                load[dest.id] = n
                if (cap != null && n > cap) problem = "class ${dest.code} would exceed its capacity of $cap"
            }
            RolloverItem(s.id, s.studentCode, s.fullName, if (problem != null) RolloverAction.SKIP else action, cls.id, dest?.id, dest?.code, problem)
        }
        return RolloverReport(
            request.dryRun, fromId, toId, items.size,
            RolloverAction.entries.associateWith { a -> items.count { it.action == a } }, items.count { it.problem != null }, items,
        )
    }

    private fun apply(fromId: UUID, toId: UUID, report: RolloverReport) {
        val from = academic.year(fromId)!!
        val to = academic.year(toId)!!
        for (item in report.items) {
            val e = enrollments.findByStudentIdAndLeftOnIsNullAndDeletedAtIsNull(item.studentId) ?: continue
            when (item.action) {
                RolloverAction.PROMOTE, RolloverAction.RETAIN, RolloverAction.MOVE -> {
                    val status = if (item.action == RolloverAction.RETAIN) EnrollmentStatus.RETAINED else EnrollmentStatus.PROMOTED
                    e.close(from.endsOn, status, "ROLLOVER")
                    enrollments.saveAndFlush(e)
                    studentService.enroll(item.studentId, toId, item.toClassId!!, to.startsOn)
                }
                RolloverAction.GRADUATE -> studentService.lifecycle(item.studentId, LifecycleAction.GRADUATE, from.endsOn, null, null, "ROLLOVER")
                RolloverAction.WITHDRAW -> studentService.lifecycle(item.studentId, LifecycleAction.WITHDRAW, from.endsOn, null, null, "ROLLOVER")
                RolloverAction.SKIP -> Unit
            }
        }
        if (from.status == "ACTIVE") academic.switchActiveYear(fromId, toId)
        audit.record("academic.rollover.run", "AcademicYear", toId, after = mapOf("from" to fromId, "counts" to report.counts))
    }
}
