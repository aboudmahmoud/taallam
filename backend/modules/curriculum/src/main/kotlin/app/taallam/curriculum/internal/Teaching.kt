package app.taallam.curriculum.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainEvent
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.DataScope
import app.taallam.tenancy.TenancyApi
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.math.RoundingMode
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

// ───────────────────────── model ─────────────────────────

enum class SyllabusStatus { DRAFT, APPROVED }
enum class PlanStatus { DRAFT, SUBMITTED, APPROVED }
enum class BloomLevel { REMEMBER, UNDERSTAND, APPLY, ANALYZE, EVALUATE, CREATE }
enum class CoverageStatus { AHEAD, ON_TRACK, BEHIND }

@Entity
@Table(name = "syllabus", schema = "curriculum")
class Syllabus(
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Column(name = "grade_node_id", nullable = false, updatable = false) val gradeNodeId: UUID,
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: SyllabusStatus = SyllabusStatus.DRAFT,
) : TenantEntity()

@Entity
@Table(name = "syllabus_unit", schema = "curriculum")
class SyllabusUnit(
    id: UUID,
    @Column(name = "syllabus_id", nullable = false, updatable = false) val syllabusId: UUID,
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Column(nullable = false) var ordinal: Int,
) : TenantEntity(id)

@Entity
@Table(name = "syllabus_lesson", schema = "curriculum")
class SyllabusLesson(
    id: UUID,
    @Column(name = "syllabus_id", nullable = false, updatable = false) val syllabusId: UUID,
    @Column(name = "unit_id", nullable = false) var unitId: UUID,
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Column(nullable = false) var ordinal: Int,
    @Column(name = "planned_periods", nullable = false) var plannedPeriods: Int,
) : TenantEntity(id)

@Entity
@Table(name = "learning_objective", schema = "curriculum")
class LearningObjective(
    id: UUID,
    @Column(name = "lesson_id", nullable = false) var lessonId: UUID,
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var text: LocalizedText,
    @Enumerated(EnumType.STRING) @Column(name = "bloom_level") var bloomLevel: BloomLevel?,
) : TenantEntity(id)

@Entity
@Table(name = "teaching_plan", schema = "curriculum")
class TeachingPlan(
    @Column(name = "syllabus_id", nullable = false, updatable = false) val syllabusId: UUID,
    @Column(name = "class_section_id", nullable = false, updatable = false) val classSectionId: UUID,
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Column(name = "term_id", nullable = false, updatable = false) val termId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: PlanStatus = PlanStatus.DRAFT,
) : TenantEntity()

@Entity
@Table(name = "plan_item", schema = "curriculum")
class PlanItem(
    @Column(name = "plan_id", nullable = false, updatable = false) val planId: UUID,
    @Column(name = "lesson_id", nullable = false, updatable = false) val lessonId: UUID,
    @Column(name = "week_start", nullable = false) var weekStart: LocalDate,
    @Column(nullable = false) var ordinal: Int,
) : TenantEntity()

@Entity
@Table(name = "lesson_delivery", schema = "curriculum")
class LessonDelivery(
    @Column(name = "plan_id", nullable = false, updatable = false) val planId: UUID,
    @Column(name = "lesson_id", nullable = false, updatable = false) val lessonId: UUID,
    @Column(name = "teacher_id", nullable = false, updatable = false) val teacherId: UUID,
    @Column(name = "taught_on", nullable = false) var taughtOn: LocalDate,
    @Column(name = "period_no") var periodNo: Int?,
    @Column var notes: String?,
    @Column(name = "client_op_id", updatable = false) val clientOpId: String?,
) : TenantEntity()

interface SyllabusRepository : JpaRepository<Syllabus, UUID> {
    fun findAllByDeletedAtIsNull(): List<Syllabus>
    fun findBySubjectIdAndGradeNodeIdAndAcademicYearIdAndDeletedAtIsNull(subjectId: UUID, gradeNodeId: UUID, yearId: UUID): Syllabus?
}

interface SyllabusUnitRepository : JpaRepository<SyllabusUnit, UUID> {
    fun findAllBySyllabusIdAndDeletedAtIsNull(syllabusId: UUID): List<SyllabusUnit>
}

interface SyllabusLessonRepository : JpaRepository<SyllabusLesson, UUID> {
    fun findAllBySyllabusIdAndDeletedAtIsNull(syllabusId: UUID): List<SyllabusLesson>
}

interface LearningObjectiveRepository : JpaRepository<LearningObjective, UUID> {
    fun findAllByLessonIdInAndDeletedAtIsNull(lessonIds: Collection<UUID>): List<LearningObjective>
}

interface TeachingPlanRepository : JpaRepository<TeachingPlan, UUID> {
    fun findAllByDeletedAtIsNull(): List<TeachingPlan>
    fun findAllByClassSectionIdInAndDeletedAtIsNull(classIds: Collection<UUID>): List<TeachingPlan>
    fun findByClassSectionIdAndSyllabusIdAndTermIdAndDeletedAtIsNull(classId: UUID, syllabusId: UUID, termId: UUID): TeachingPlan?
}

interface PlanItemRepository : JpaRepository<PlanItem, UUID> {
    fun findAllByPlanIdAndDeletedAtIsNull(planId: UUID): List<PlanItem>
    fun findAllByPlanIdInAndDeletedAtIsNull(planIds: Collection<UUID>): List<PlanItem>
    fun existsByLessonIdInAndDeletedAtIsNull(lessonIds: Collection<UUID>): Boolean
}

interface LessonDeliveryRepository : JpaRepository<LessonDelivery, UUID> {
    fun findAllByPlanIdAndDeletedAtIsNullOrderByTaughtOnAsc(planId: UUID): List<LessonDelivery>
    fun findAllByPlanIdInAndDeletedAtIsNull(planIds: Collection<UUID>): List<LessonDelivery>
    fun findByClientOpIdAndDeletedAtIsNull(clientOpId: String): LessonDelivery?
    fun existsByLessonIdInAndDeletedAtIsNull(lessonIds: Collection<UUID>): Boolean
}

// ───────────────────────── DTOs (contract schemas) ─────────────────────────

data class ObjectiveDto(val id: UUID? = null, val code: String, val text: LocalizedText, val bloomLevel: BloomLevel? = null)
data class LessonDto(val id: UUID? = null, val code: String, val title: LocalizedText, val ordinal: Int? = null, val plannedPeriods: Int? = null, val objectives: List<ObjectiveDto> = emptyList())
data class UnitDto(val id: UUID? = null, val code: String, val title: LocalizedText, val ordinal: Int? = null, val lessons: List<LessonDto> = emptyList())
data class SyllabusDto(
    val id: UUID? = null, val subjectId: UUID, val gradeNodeId: UUID, val academicYearId: UUID,
    val status: SyllabusStatus? = null, val units: List<UnitDto>? = null, val version: Long? = null,
)

data class PlanItemDto(val lessonId: UUID, val weekStart: LocalDate, val ordinal: Int? = null)
data class TeachingPlanDto(
    val id: UUID? = null, val syllabusId: UUID, val classSectionId: UUID, val termId: UUID, val subjectId: UUID? = null,
    val status: PlanStatus? = null, val items: List<PlanItemDto> = emptyList(), val version: Long? = null,
)

data class DeliveryDto(
    val id: UUID? = null, val lessonId: UUID, val taughtOn: LocalDate, val periodNo: Int? = null, val notes: String? = null,
    val teacherId: UUID? = null, val planId: UUID? = null,
)

data class CoverageRowDto(
    val planId: UUID, val classSectionId: UUID, val subjectId: UUID, val teacherId: UUID?, val plannedToDate: Int, val taughtToDate: Int,
    val totalLessons: Int, val weeksDelta: BigDecimal, val status: CoverageStatus,
)

data class CurriculumSettingsDto(val coverageToleranceWeeks: BigDecimal)

/** Published when a teacher records a lesson as taught; analytics and the parent app use it. */
data class LessonTaught(
    override val tenantId: UUID,
    val planId: UUID,
    val lessonId: UUID,
    val classSectionId: UUID,
    val subjectId: UUID,
    val teacherId: UUID,
    val taughtOn: LocalDate,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "TeachingPlan"
    override val aggregateId = planId
    override val eventType = "curriculum.lesson-taught"
}

// ───────────────────────── syllabus ─────────────────────────

/** R5.1: a syllabus per subject, grade and year; the tree is saved whole and keeps the ids of lessons already in use. */
@Service
@Transactional
class SyllabusService(
    private val syllabi: SyllabusRepository,
    private val units: SyllabusUnitRepository,
    private val lessons: SyllabusLessonRepository,
    private val objectives: LearningObjectiveRepository,
    private val planItems: PlanItemRepository,
    private val deliveries: LessonDeliveryRepository,
    private val academic: AcademicApi,
    private val audit: AuditTrail,
) {
    @Transactional(readOnly = true)
    fun list(subjectId: UUID?, gradeNodeId: UUID?, yearId: UUID?): List<SyllabusDto> {
        val branches = DataScope.branches()
        return syllabi.findAllByDeletedAtIsNull()
            .filter { (subjectId == null || it.subjectId == subjectId) && (gradeNodeId == null || it.gradeNodeId == gradeNodeId) && (yearId == null || it.academicYearId == yearId) }
            .filter { s -> branches == null || academic.gradeNode(s.gradeNodeId)?.branchId in branches }
            .map { it.dto(null) }
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): SyllabusDto = load(id).let { it.dto(tree(it.id)) }

    fun create(b: SyllabusDto): SyllabusDto {
        val grade = academic.gradeNode(b.gradeNodeId) ?: throw NotFoundException("StructureNode", b.gradeNodeId)
        DataScope.requireBranch(grade.branchId)
        academic.subject(b.subjectId) ?: throw NotFoundException("Subject", b.subjectId)
        val year = academic.year(b.academicYearId) ?: throw NotFoundException("AcademicYear", b.academicYearId)
        if (year.branchId != grade.branchId) throw DomainException("year-branch-mismatch", "The year and the grade belong to different branches")
        if (syllabi.findBySubjectIdAndGradeNodeIdAndAcademicYearIdAndDeletedAtIsNull(b.subjectId, b.gradeNodeId, b.academicYearId) != null) {
            throw ConflictException("syllabus-exists", "A syllabus for this subject, grade and year exists")
        }
        val s = syllabi.save(Syllabus(b.subjectId, b.gradeNodeId, b.academicYearId, b.status ?: SyllabusStatus.DRAFT))
        b.units?.let { saveTree(s, it) }
        audit.record("curriculum.syllabus.create", "Syllabus", s.id)
        return s.dto(tree(s.id))
    }

    /** Replaces the tree. Units, lessons and objectives sent with an id are updated; missing ones are removed unless a plan uses them. */
    fun replace(id: UUID, b: SyllabusDto, ifMatch: String?): SyllabusDto {
        val s = load(id)
        DataScope.requireBranch(academic.gradeNode(s.gradeNodeId)?.branchId ?: throw NotFoundException("Syllabus", id))
        Versioning.check(s, ifMatch)
        b.status?.let { s.status = it }
        saveTree(s, b.units ?: emptyList())
        // Bump the syllabus version so the next If-Match sees the tree change.
        s.onUpdate()
        syllabi.saveAndFlush(s)
        audit.record("curriculum.syllabus.update", "Syllabus", s.id)
        return s.dto(tree(s.id))
    }

    private fun saveTree(s: Syllabus, input: List<UnitDto>) {
        validate(input)
        val existingUnits = units.findAllBySyllabusIdAndDeletedAtIsNull(s.id).associateBy { it.id }
        val existingLessons = lessons.findAllBySyllabusIdAndDeletedAtIsNull(s.id).associateBy { it.id }
        val existingObjectives = objectives.findAllByLessonIdInAndDeletedAtIsNull(existingLessons.keys).associateBy { it.id }
        val keptUnits = HashSet<UUID>()
        val keptLessons = HashSet<UUID>()
        val keptObjectives = HashSet<UUID>()
        input.forEachIndexed { ui, u ->
            val unit = u.id?.let { existingUnits[it] ?: throw NotFoundException("Unit", it) }?.apply {
                code = u.code.trim(); title = u.title; ordinal = u.ordinal ?: (ui + 1)
            } ?: SyllabusUnit(u.id ?: Ids.newId(), s.id, u.code.trim(), u.title, u.ordinal ?: (ui + 1))
            units.save(unit)
            keptUnits += unit.id
            u.lessons.forEachIndexed { li, l ->
                val lesson = l.id?.let { existingLessons[it] ?: throw NotFoundException("Lesson", it) }?.apply {
                    unitId = unit.id; code = l.code.trim(); title = l.title; ordinal = l.ordinal ?: (li + 1); plannedPeriods = l.plannedPeriods ?: 1
                } ?: SyllabusLesson(Ids.newId(), s.id, unit.id, l.code.trim(), l.title, l.ordinal ?: (li + 1), l.plannedPeriods ?: 1)
                lessons.save(lesson)
                keptLessons += lesson.id
                l.objectives.forEach { o ->
                    val objective = o.id?.let { existingObjectives[it] ?: throw NotFoundException("LearningObjective", it) }?.apply {
                        lessonId = lesson.id; code = o.code.trim(); text = o.text; bloomLevel = o.bloomLevel
                    } ?: LearningObjective(Ids.newId(), lesson.id, o.code.trim(), o.text, o.bloomLevel)
                    objectives.save(objective)
                    keptObjectives += objective.id
                }
            }
        }
        val removedLessons = existingLessons.keys - keptLessons
        if (removedLessons.isNotEmpty() && (planItems.existsByLessonIdInAndDeletedAtIsNull(removedLessons) || deliveries.existsByLessonIdInAndDeletedAtIsNull(removedLessons))) {
            throw ConflictException("lesson-in-use", "A lesson that is planned or taught cannot be removed", mapOf("lessonIds" to removedLessons.filter { planItems.existsByLessonIdInAndDeletedAtIsNull(listOf(it)) || deliveries.existsByLessonIdInAndDeletedAtIsNull(listOf(it)) }))
        }
        (existingObjectives.keys - keptObjectives).forEach { existingObjectives[it]!!.softDelete() }
        removedLessons.forEach { existingLessons[it]!!.softDelete() }
        (existingUnits.keys - keptUnits).forEach { existingUnits[it]!!.softDelete() }
    }

    private fun validate(input: List<UnitDto>) {
        val code = Regex("^[\\p{L}\\p{N}][\\p{L}\\p{N}._-]{0,31}$")
        val unitCodes = HashSet<String>()
        val lessonCodes = HashSet<String>()
        for (u in input) {
            if (!code.matches(u.code.trim())) throw DomainException("invalid-code", "Unit code '${u.code}' is not valid")
            if (!unitCodes.add(u.code.trim().uppercase())) throw DomainException("duplicate-code", "Unit code ${u.code} appears twice", mapOf("code" to u.code))
            if (u.title.ar.isBlank()) throw DomainException("title-required", "Unit ${u.code} needs an Arabic title")
            for (l in u.lessons) {
                if (!code.matches(l.code.trim())) throw DomainException("invalid-code", "Lesson code '${l.code}' is not valid")
                if (!lessonCodes.add(l.code.trim().uppercase())) throw DomainException("duplicate-code", "Lesson code ${l.code} appears twice", mapOf("code" to l.code))
                if (l.title.ar.isBlank()) throw DomainException("title-required", "Lesson ${l.code} needs an Arabic title")
                if (l.plannedPeriods != null && l.plannedPeriods !in 1..100) throw DomainException("invalid-periods", "Planned periods must be 1–100")
                val objectiveCodes = HashSet<String>()
                for (o in l.objectives) {
                    if (o.code.isBlank() || !objectiveCodes.add(o.code.trim().uppercase())) throw DomainException("duplicate-code", "Objective code ${o.code} is empty or repeated in lesson ${l.code}")
                }
            }
        }
    }

    fun load(id: UUID): Syllabus = syllabi.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Syllabus", id)

    @Transactional(readOnly = true)
    fun tree(syllabusId: UUID): List<UnitDto> {
        val lessonList = lessons.findAllBySyllabusIdAndDeletedAtIsNull(syllabusId)
        val objectivesByLesson = objectives.findAllByLessonIdInAndDeletedAtIsNull(lessonList.map { it.id }).groupBy { it.lessonId }
        val lessonsByUnit = lessonList.groupBy { it.unitId }
        return units.findAllBySyllabusIdAndDeletedAtIsNull(syllabusId).sortedBy { it.ordinal }.map { u ->
            UnitDto(u.id, u.code, u.title, u.ordinal, (lessonsByUnit[u.id] ?: emptyList()).sortedBy { it.ordinal }.map { l ->
                LessonDto(l.id, l.code, l.title, l.ordinal, l.plannedPeriods, (objectivesByLesson[l.id] ?: emptyList()).sortedBy { it.code }.map { ObjectiveDto(it.id, it.code, it.text, it.bloomLevel) })
            })
        }
    }

    @Transactional(readOnly = true)
    fun lessonsOf(syllabusId: UUID): Map<UUID, SyllabusLesson> = lessons.findAllBySyllabusIdAndDeletedAtIsNull(syllabusId).associateBy { it.id }

    private fun Syllabus.dto(units: List<UnitDto>?) = SyllabusDto(id, subjectId, gradeNodeId, academicYearId, status, units, version)
}

// ───────────────────────── plans, deliveries, coverage ─────────────────────────

/** R5.2–R5.4: term plans per class and subject, lessons marked taught (online or offline) and coverage against the plan. */
@Service
@Transactional
class PlanService(
    private val plans: TeachingPlanRepository,
    private val items: PlanItemRepository,
    private val deliveries: LessonDeliveryRepository,
    private val syllabus: SyllabusService,
    private val assignments: TeachingAssignmentRepository,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val outbox: OutboxWriter,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
    private val tenancy: TenancyApi,
    private val clock: Clock,
) : app.taallam.curriculum.CurriculumCoverage {
    /** "Today" in the school's time zone, not the server's. */
    private fun today(): LocalDate {
        val zone = TaallamContext.tenantIdOrNull()?.let { tenancy.tenantInfo(it)?.settings?.timeZone } ?: "Africa/Cairo"
        return LocalDate.now(clock.withZone(runCatching { ZoneId.of(zone) }.getOrDefault(ZoneId.of("Africa/Cairo"))))
    }

    /** Classes the caller may see plans of: all (null), a branch's, a teacher's, or the classes of their children / themself. */
    private fun visibleClasses(): ((UUID) -> Boolean) {
        return when (val s = TaallamContext.require().scope) {
            AccessScope.Tenant, AccessScope.Platform -> { _ -> true }
            is AccessScope.Branches, is AccessScope.Department -> {
                val branches = DataScope.branches()!!
                val cache = HashMap<UUID, Boolean>();
                { c -> cache.getOrPut(c) { academic.classInfo(c)?.branchId in branches } }
            }
            is AccessScope.Assignments -> {
                val mine = assignments.findAllByTeacherIdAndDeletedAtIsNull(s.teacherId).mapNotNull { it.classSectionId }.toSet();
                { c -> c in mine }
            }
            is AccessScope.Children -> people.currentClasses(s.studentIds).values.toSet().let { mine -> { c: UUID -> c in mine } }
            is AccessScope.Self -> people.currentClasses(listOfNotNull(s.personId)).values.toSet().let { mine -> { c: UUID -> c in mine } }
            AccessScope.None -> { _ -> false }
        }
    }

    /** A teacher may plan and record only for a class and subject they are assigned to; office roles within their branches. */
    private fun requireTeaches(classId: UUID, subjectId: UUID, day: LocalDate) {
        when (val s = TaallamContext.require().scope) {
            is AccessScope.Assignments -> {
                val ok = assignments.findAllBySubjectIdAndClassSectionIdAndDeletedAtIsNull(subjectId, classId).any { it.teacherId == s.teacherId && it.activeOn(day) }
                if (!ok) throw NotFoundException("ClassSection", classId)
            }
            AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches, is AccessScope.Department -> {
                DataScope.requireBranch((academic.classInfo(classId) ?: throw NotFoundException("ClassSection", classId)).branchId)
            }
            else -> throw NotFoundException("ClassSection", classId)
        }
    }

    @Transactional(readOnly = true)
    fun list(classId: UUID?, subjectId: UUID?, termId: UUID?): List<TeachingPlanDto> {
        val visible = visibleClasses()
        val base = classId?.let { plans.findAllByClassSectionIdInAndDeletedAtIsNull(listOf(it)) } ?: plans.findAllByDeletedAtIsNull()
        val list = base.filter { (subjectId == null || it.subjectId == subjectId) && (termId == null || it.termId == termId) && visible(it.classSectionId) }
        val itemsByPlan = items.findAllByPlanIdInAndDeletedAtIsNull(list.map { it.id }).groupBy { it.planId }
        return list.map { it.dto(itemsByPlan[it.id] ?: emptyList()) }
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): TeachingPlanDto = loadVisible(id).let { it.dto(items.findAllByPlanIdAndDeletedAtIsNull(it.id)) }

    fun create(b: TeachingPlanDto): TeachingPlanDto {
        val s = syllabus.load(b.syllabusId)
        val c = academic.classInfo(b.classSectionId) ?: throw NotFoundException("ClassSection", b.classSectionId)
        val term = academic.term(b.termId) ?: throw NotFoundException("Term", b.termId)
        if (c.academicYearId != s.academicYearId || term.academicYearId != s.academicYearId) throw DomainException("year-mismatch", "Syllabus, class and term must be in the same year")
        if (c.gradeNodeId != s.gradeNodeId) throw DomainException("grade-mismatch", "The syllabus is for another grade")
        requireTeaches(c.id, s.subjectId, today().coerceIn(term.startsOn, term.endsOn))
        if (plans.findByClassSectionIdAndSyllabusIdAndTermIdAndDeletedAtIsNull(c.id, s.id, term.id) != null) {
            throw ConflictException("plan-exists", "This class already has a plan for the syllabus and term")
        }
        val plan = plans.save(TeachingPlan(s.id, c.id, s.subjectId, term.id))
        saveItems(plan, b.items)
        audit.record("curriculum.plan.create", "TeachingPlan", plan.id)
        return plan.dto(items.findAllByPlanIdAndDeletedAtIsNull(plan.id))
    }

    /** Replaces the plan's weeks (the weekly plan is edited by moving lessons between weeks) and optionally its status. */
    fun replace(id: UUID, b: TeachingPlanDto, ifMatch: String?): TeachingPlanDto {
        val plan = loadVisible(id)
        val term = academic.term(plan.termId) ?: throw NotFoundException("Term", plan.termId)
        requireTeaches(plan.classSectionId, plan.subjectId, today().coerceIn(term.startsOn, term.endsOn))
        Versioning.check(plan, ifMatch)
        b.status?.let { next ->
            if (next == PlanStatus.APPROVED && TaallamContext.require().scope is AccessScope.Assignments) throw DomainException("approval-required", "A coordinator approves plans")
            plan.status = next
        }
        items.findAllByPlanIdAndDeletedAtIsNull(plan.id).forEach { it.softDelete() }
        items.flush()
        saveItems(plan, b.items)
        plan.onUpdate()
        plans.saveAndFlush(plan)
        return plan.dto(items.findAllByPlanIdAndDeletedAtIsNull(plan.id))
    }

    private fun saveItems(plan: TeachingPlan, input: List<PlanItemDto>) {
        val lessons = syllabus.lessonsOf(plan.syllabusId)
        val term = academic.term(plan.termId) ?: throw NotFoundException("Term", plan.termId)
        val seen = HashSet<UUID>()
        input.forEachIndexed { i, it ->
            if (it.lessonId !in lessons) throw DomainException("lesson-not-in-syllabus", "Lesson ${it.lessonId} is not in the syllabus", mapOf("lessonId" to it.lessonId))
            if (!seen.add(it.lessonId)) throw DomainException("duplicate-lesson", "A lesson is planned twice", mapOf("lessonId" to it.lessonId))
            if (it.weekStart.isBefore(term.startsOn.minusDays(6)) || it.weekStart.isAfter(term.endsOn)) {
                throw DomainException("week-outside-term", "Week ${it.weekStart} is outside the term", mapOf("weekStart" to it.weekStart))
            }
            items.save(PlanItem(plan.id, it.lessonId, it.weekStart, it.ordinal ?: (i + 1)))
        }
    }

    fun markTaught(planId: UUID, b: DeliveryDto, clientOpId: String? = null): DeliveryDto {
        clientOpId?.let { op -> deliveries.findByClientOpIdAndDeletedAtIsNull(op)?.let { return it.dto() } }
        val plan = loadVisible(planId)
        if (b.lessonId !in syllabus.lessonsOf(plan.syllabusId)) throw DomainException("lesson-not-in-syllabus", "The lesson is not in this plan's syllabus")
        if (b.taughtOn.isAfter(today())) throw DomainException("taught-in-future", "A lesson cannot be marked taught in the future")
        if (b.periodNo != null && b.periodNo !in 1..20) throw DomainException("invalid-period", "Period must be 1–20")
        requireTeaches(plan.classSectionId, plan.subjectId, b.taughtOn)
        val teacher = when (val s = TaallamContext.require().scope) {
            is AccessScope.Assignments -> s.teacherId
            else -> assignments.findAllBySubjectIdAndClassSectionIdAndDeletedAtIsNull(plan.subjectId, plan.classSectionId)
                .filter { it.activeOn(b.taughtOn) }.minByOrNull { it.role.ordinal }?.teacherId
                ?: throw DomainException("no-teacher", "No teacher is assigned to this class and subject on ${b.taughtOn}")
        }
        val d = deliveries.save(LessonDelivery(plan.id, b.lessonId, teacher, b.taughtOn, b.periodNo, b.notes?.trim()?.take(2000)?.ifBlank { null }, clientOpId))
        outbox.append(LessonTaught(TaallamContext.require().requireTenant(), plan.id, b.lessonId, plan.classSectionId, plan.subjectId, teacher, b.taughtOn))
        return d.dto()
    }

    @Transactional(readOnly = true)
    fun deliveriesOf(planId: UUID): List<DeliveryDto> = loadVisible(planId).let { p -> deliveries.findAllByPlanIdAndDeletedAtIsNullOrderByTaughtOnAsc(p.id).map { it.dto() } }

    /**
     * R5.4 coverage: lessons planned up to [asOf] (items whose week has started) against distinct planned lessons taught by
     * then. The gap is expressed in weeks of this plan's pace; beyond the tenant's tolerance the class is AHEAD or BEHIND.
     */
    @Transactional(readOnly = true)
    fun coverage(classId: UUID?, teacherId: UUID?, subjectId: UUID?, asOf: LocalDate?): List<CoverageRowDto> {
        val day = asOf ?: today()
        val tolerance = settings().coverageToleranceWeeks
        val visible = visibleClasses()
        val list = (classId?.let { plans.findAllByClassSectionIdInAndDeletedAtIsNull(listOf(it)) } ?: plans.findAllByDeletedAtIsNull())
            .filter { (subjectId == null || it.subjectId == subjectId) && visible(it.classSectionId) }
        val itemsByPlan = items.findAllByPlanIdInAndDeletedAtIsNull(list.map { it.id }).groupBy { it.planId }
        val deliveredByPlan = deliveries.findAllByPlanIdInAndDeletedAtIsNull(list.map { it.id }).groupBy { it.planId }
        return list.mapNotNull { plan ->
            val planItems = itemsByPlan[plan.id] ?: emptyList()
            if (planItems.isEmpty()) return@mapNotNull null
            val teacher = assignments.findAllBySubjectIdAndClassSectionIdAndDeletedAtIsNull(plan.subjectId, plan.classSectionId)
                .filter { it.activeOn(day) }.minByOrNull { it.role.ordinal }?.teacherId
            if (teacherId != null && teacher != teacherId) return@mapNotNull null
            val plannedLessons = planItems.map { it.lessonId }.toSet()
            val planned = planItems.count { !it.weekStart.isAfter(day) }
            val taught = (deliveredByPlan[plan.id] ?: emptyList()).filter { !it.taughtOn.isAfter(day) && it.lessonId in plannedLessons }.map { it.lessonId }.toSet().size
            val weeks = planItems.map { it.weekStart }.toSet().size
            val perWeek = BigDecimal(planItems.size).divide(BigDecimal(weeks), 4, RoundingMode.HALF_EVEN)
            val delta = BigDecimal(taught - planned).divide(perWeek, 1, RoundingMode.HALF_EVEN)
            val status = when {
                delta <= tolerance.negate() -> CoverageStatus.BEHIND
                delta >= tolerance -> CoverageStatus.AHEAD
                else -> CoverageStatus.ON_TRACK
            }
            CoverageRowDto(plan.id, plan.classSectionId, plan.subjectId, teacher, planned, taught, planItems.size, delta, status)
        }
    }

    @Transactional(readOnly = true)
    override fun coverageOf(teacherId: UUID, asOf: LocalDate): List<app.taallam.curriculum.CoverageInfo> =
        coverage(null, teacherId, null, asOf).map { app.taallam.curriculum.CoverageInfo(it.classSectionId, it.subjectId, it.teacherId, it.plannedToDate, it.taughtToDate, it.totalLessons, it.status.name) }

    @Transactional(readOnly = true)
    fun settings(): CurriculumSettingsDto = CurriculumSettingsDto(
        jdbc.query("select coverage_tolerance_weeks from curriculum.setting", { rs, _ -> rs.getBigDecimal(1) }).firstOrNull() ?: BigDecimal.ONE.setScale(1),
    )

    fun updateSettings(b: CurriculumSettingsDto): CurriculumSettingsDto {
        if (b.coverageToleranceWeeks <= BigDecimal.ZERO || b.coverageToleranceWeeks > BigDecimal(10)) throw DomainException("invalid-tolerance", "Tolerance must be between 0 and 10 weeks")
        val tenant = TaallamContext.require().requireTenant()
        jdbc.update(
            """insert into curriculum.setting (tenant_id, coverage_tolerance_weeks, updated_at, updated_by) values (?, ?, now(), ?)
               on conflict (tenant_id) do update set coverage_tolerance_weeks = excluded.coverage_tolerance_weeks, updated_at = now(), updated_by = excluded.updated_by""",
            tenant, b.coverageToleranceWeeks.setScale(1, RoundingMode.HALF_EVEN), TaallamContext.require().userId,
        )
        audit.record("curriculum.settings.update", "CurriculumSettings", tenant, after = mapOf("coverageToleranceWeeks" to b.coverageToleranceWeeks))
        return settings()
    }

    private fun loadVisible(id: UUID): TeachingPlan {
        val p = plans.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("TeachingPlan", id)
        if (!visibleClasses()(p.classSectionId)) throw NotFoundException("TeachingPlan", id)
        return p
    }

    private fun TeachingPlan.dto(list: List<PlanItem>) =
        TeachingPlanDto(id, syllabusId, classSectionId, termId, subjectId, status, list.sortedWith(compareBy({ it.weekStart }, { it.ordinal })).map { PlanItemDto(it.lessonId, it.weekStart, it.ordinal) }, version)

    private fun LessonDelivery.dto() = DeliveryDto(id, lessonId, taughtOn, periodNo, notes, teacherId, planId)
}
