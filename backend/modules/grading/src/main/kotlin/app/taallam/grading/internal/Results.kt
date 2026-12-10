package app.taallam.grading.internal

import app.taallam.academic.AcademicApi
import app.taallam.academic.GradingPeriodInfo
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.persistence.dbJson
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.module.kotlin.readValue
import java.math.BigDecimal
import java.sql.Date
import java.sql.Timestamp
import java.time.LocalDate
import java.util.UUID

// ───────────────────────── DTOs ─────────────────────────

data class SchemeDto(
    val id: UUID? = null,
    val academicYearId: UUID,
    val gradeNodeId: UUID? = null,
    val subjectId: UUID? = null,
    val track: String? = null,
    val schemeVersion: Int? = null,
    val scaleKind: ScaleKind = ScaleKind.PERCENT,
    val passThreshold: BigDecimal = BigDecimal(50),
    val rounding: Rounding = Rounding.HALF_UP,
    val decimals: Int = 2,
    val rankMethod: RankMethod = RankMethod.COMPETITION,
    val absentPolicy: AbsentPolicy = AbsentPolicy.ZERO,
    val excusedPolicy: ExcusedPolicy = ExcusedPolicy.EXCLUDE,
    val categories: List<SchemeCategory>,
    val bands: List<ScaleBand> = emptyList(),
    val version: Long? = null,
)

data class PeriodFilterDto(val periodKind: PeriodKind, val periodRef: UUID? = null, val from: LocalDate? = null, val to: LocalDate? = null, val classIds: List<UUID> = emptyList())

data class BreakdownDto(val key: CategoryKey, val percent: BigDecimal, val weight: BigDecimal)

data class ComputedResultDto(
    val studentId: UUID,
    val subjectId: UUID,
    val classId: UUID,
    val periodKind: PeriodKind,
    val periodRef: UUID?,
    val from: LocalDate? = null,
    val to: LocalDate? = null,
    val status: ResultStatus,
    val percent: BigDecimal?,
    val earned: BigDecimal,
    val possible: BigDecimal,
    val letter: String?,
    val gpa: BigDecimal?,
    val passed: Boolean?,
    val classRank: Int?,
    val classSize: Int,
    val classAverage: BigDecimal?,
    val categoryBreakdown: List<BreakdownDto>,
    val published: Boolean,
    val visibleFrom: LocalDate? = null,
    val schemeVersion: Int? = null,
)

// ───────────────────────── service ─────────────────────────

/**
 * Grading schemes (R16.1) and results (R16.3, A16.1). Results are materialized from PUBLISHED marks for each group
 * (a class or an elective group) and subject: one row per student for the exam itself and for every grading period
 * whose dates contain the assessment's period (a month inside a term inside the year). They are rebuilt for the group
 * whenever its marks are published or amended, and when a scheme changes. Learners see a row from its release date.
 */
@Service
class ResultService(
    private val schemes: GradingSchemeRepository,
    private val assessments: GradedAssessmentRepository,
    private val marks: MarkRepository,
    private val access: GradingAccess,
    private val academic: AcademicApi,
    private val curriculum: CurriculumApi,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
) {
    // ─────────────── schemes ───────────────

    @Transactional(readOnly = true)
    fun listSchemes(yearId: UUID, gradeNodeId: UUID?, subjectId: UUID?): List<SchemeDto> =
        schemes.findAllByAcademicYearIdAndDeletedAtIsNull(yearId)
            .filter { (gradeNodeId == null || it.gradeNodeId == gradeNodeId) && (subjectId == null || it.subjectId == subjectId) }
            .map { dto(it) }

    @Transactional
    fun createScheme(w: SchemeDto): SchemeDto {
        val year = academic.year(w.academicYearId) ?: throw NotFoundException("AcademicYear", w.academicYearId)
        checkOffice(year.branchId, w.subjectId)
        validate(w)
        // Flushed at once: Hibernate sets the tenant id on flush, and the version snapshot below copies it through JDBC.
        val s = schemes.saveAndFlush(
            GradingScheme(w.academicYearId, w.gradeNodeId, w.subjectId, w.track?.trim()?.ifEmpty { null }, w.scaleKind, w.passThreshold, w.rounding, w.decimals,
                w.rankMethod, w.absentPolicy, w.excusedPolicy, w.categories, w.bands),
        )
        snapshot(s)
        audit.record("grading.scheme.create", "GradingScheme", s.id, null, mapOf("academicYearId" to s.academicYearId, "subjectId" to s.subjectId, "gradeNodeId" to s.gradeNodeId))
        return dto(s)
    }

    /** Saves a new scheme version and rebuilds the results it governs. */
    @Transactional
    fun updateScheme(id: UUID, w: SchemeDto, ifMatch: String?): SchemeDto {
        val s = schemes.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("GradingScheme", id)
        val year = academic.year(s.academicYearId) ?: throw NotFoundException("AcademicYear", s.academicYearId)
        checkOffice(year.branchId, s.subjectId)
        Versioning.check(s, ifMatch)
        validate(w)
        s.scaleKind = w.scaleKind; s.passThreshold = w.passThreshold; s.rounding = w.rounding; s.decimals = w.decimals; s.rankMethod = w.rankMethod
        s.absentPolicy = w.absentPolicy; s.excusedPolicy = w.excusedPolicy; s.categories = w.categories; s.bands = w.bands
        s.schemeVersion += 1
        val saved = schemes.saveAndFlush(s)
        snapshot(saved)
        audit.record("grading.scheme.update", "GradingScheme", s.id, null, mapOf("schemeVersion" to saved.schemeVersion))
        // Rebuild every group whose published assessments this scheme governs.
        jdbc.queryForList(
            """select distinct coalesce(class_section_id, elective_group_id) as g, subject_id, grade_node_id from grading.assessment
               where academic_year_id = ? and batch_status = 'PUBLISHED' and deleted_at is null""",
            s.academicYearId,
        ).forEach { r ->
            val subject = r["subject_id"] as UUID
            val grade = r["grade_node_id"] as UUID?
            if (schemeFor(s.academicYearId, grade, subject)?.id == s.id) recomputeGroup(r["g"] as UUID, subject)
        }
        return dto(saved)
    }

    /** Results as this scheme would compute them for the chosen classes and period, from all entered marks. */
    @Transactional(readOnly = true)
    fun preview(id: UUID, f: PeriodFilterDto): List<ComputedResultDto> {
        val s = schemes.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("GradingScheme", id)
        if (f.classIds.isEmpty()) throw DomainException("classes-required", "Choose at least one class")
        val out = ArrayList<ComputedResultDto>()
        for (classId in f.classIds) {
            val info = academic.classInfo(classId) ?: throw NotFoundException("Class", classId)
            checkOffice(info.branchId, s.subjectId)
            val subjects = s.subjectId?.let { listOf(it) } ?: jdbc.queryForList(
                "select distinct subject_id from grading.assessment where class_section_id = ? and deleted_at is null", UUID::class.java, classId,
            ).filterNotNull()
            for (subject in subjects) {
                val all = groupAssessments(classId, subject, publishedOnly = false)
                val chosen = select(all, f) ?: continue
                out += compute(s.rules(), chosen, groupStudents(classId, chosen), published = false).map {
                    it.toDto(subject, classId, f.periodKind, f.periodRef, f.from, f.to, false, null, s.schemeVersion)
                }
            }
        }
        return out
    }

    // ─────────────── results ───────────────

    @Transactional(readOnly = true)
    fun results(studentId: UUID?, classId: UUID?, subjectId: UUID?, kind: PeriodKind?, ref: UUID?, from: LocalDate?, to: LocalDate?): List<ComputedResultDto> {
        if (studentId == null && classId == null) throw DomainException("student-or-class-required", "Give a student or a class")
        val learners = access.learnerStudents()
        if (learners != null && (studentId == null || studentId !in learners)) throw NotFoundException("Student", studentId ?: classId!!)
        if (kind == PeriodKind.RANGE) return rangeResults(studentId, classId, subjectId, from ?: throw DomainException("from-required", "Give the start date"), to ?: throw DomainException("to-required", "Give the end date"), learners != null)
        val where = StringBuilder("1 = 1")
        val args = ArrayList<Any>()
        studentId?.let { where.append(" and student_id = ?"); args += it }
        classId?.let { where.append(" and class_section_id = ?"); args += it }
        subjectId?.let { where.append(" and subject_id = ?"); args += it }
        kind?.let { where.append(" and period_kind = ?"); args += it.name }
        ref?.let { where.append(" and period_ref = ?"); args += it }
        if (learners != null) { where.append(" and visible_from <= ?"); args += Date.valueOf(access.today()) }
        val rows = jdbc.query(
            """select student_id, subject_id, class_section_id, period_kind, period_ref, status, percent, earned, possible, letter, gpa, passed, class_rank,
                      class_size, class_average, breakdown::text, visible_from, scheme_version
               from grading.result where $where order by period_kind, subject_id, class_rank nulls last limit 2000""",
            { rs, _ ->
                ComputedResultDto(
                    rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getObject(3, UUID::class.java), PeriodKind.valueOf(rs.getString(4)),
                    rs.getObject(5, UUID::class.java), null, null, ResultStatus.valueOf(rs.getString(6)), rs.getBigDecimal(7),
                    rs.getBigDecimal(8), rs.getBigDecimal(9), rs.getString(10), rs.getBigDecimal(11), rs.getObject(12) as Boolean?, rs.getObject(13) as Int?,
                    rs.getInt(14), rs.getBigDecimal(15), dbJson.readValue(rs.getString(16)), true, rs.getDate(17).toLocalDate(), rs.getObject(18) as Int?,
                )
            },
            *args.toTypedArray(),
        )
        return rows.filter { learners != null || staffSees(it.classId, it.subjectId) }
    }

    /** Rebuilds the results touched by [a]: its group and subject, for the exam and every period containing it. */
    @Transactional
    fun recomputeFor(a: GradedAssessment) = recomputeGroup(a.classSectionId ?: a.electiveGroupId!!, a.subjectId)

    /** Rebuilds all materialized results of one group and subject from its published assessments. */
    @Transactional
    fun recomputeGroup(groupId: UUID, subjectId: UUID) {
        val published = groupAssessments(groupId, subjectId, publishedOnly = true)
        jdbc.update("delete from grading.result where class_section_id = ? and subject_id = ?", groupId, subjectId)
        if (published.isEmpty()) return
        val sample = published.first()
        val scheme = schemeFor(sample.academicYearId, sample.gradeNodeId, subjectId)
        val rules = scheme?.rules() ?: DEFAULT_RULES
        val periods = academic.gradingPeriodsOfYear(sample.academicYearId).associateBy { it.id }
        val now = Timestamp.from(access.now())
        // Each published assessment on its own.
        for (a in published) {
            val examRules = rules.copy(categories = listOf(SchemeCategory(a.category, LocalizedText(a.category.name, a.category.name), BigDecimal(100), Aggregation.AVERAGE)))
            write(compute(examRules, listOf(a), groupStudents(groupId, listOf(a)), true), groupId, subjectId, PeriodKind.EXAM, a.id, listOf(a), scheme, now)
        }
        // Every grading period that contains at least one assessment's period.
        for (p in periods.values) {
            val inside = published.filter { a -> periods[a.gradingPeriodId]?.let { contains(p, it) } == true }
            if (inside.isEmpty()) continue
            val kind = when (p.kind) { "MONTH" -> PeriodKind.MONTH; "YEAR" -> PeriodKind.YEAR; else -> PeriodKind.TERM }
            write(compute(rules, inside, groupStudents(groupId, inside), true), groupId, subjectId, kind, p.id, inside, scheme, now)
        }
    }

    /** The most specific scheme for a year, grade and subject: (grade, subject) → (grade) → (subject) → (year). */
    fun schemeFor(yearId: UUID, gradeNodeId: UUID?, subjectId: UUID?): GradingScheme? {
        val all = schemes.findAllByAcademicYearIdAndDeletedAtIsNull(yearId).filter { it.track == null }
        return all.firstOrNull { it.gradeNodeId == gradeNodeId && it.subjectId == subjectId && gradeNodeId != null && subjectId != null }
            ?: all.firstOrNull { it.gradeNodeId == gradeNodeId && gradeNodeId != null && it.subjectId == null }
            ?: all.firstOrNull { it.gradeNodeId == null && it.subjectId == subjectId && subjectId != null }
            ?: all.firstOrNull { it.gradeNodeId == null && it.subjectId == null }
    }

    // ─────────────── internals ───────────────

    private data class Computed(val result: StudentResult, val classSize: Int, val classAverage: BigDecimal?)

    private fun compute(rules: SchemeRules, list: List<GradedAssessment>, students: List<UUID>, published: Boolean): List<Computed> {
        val ms = list.flatMap { a -> marks.findAllByAssessmentIdAndDeletedAtIsNull(a.id).filter { !published || it.published } }
        val g = GradeCalculator.compute(
            rules, list.map { CalcAssessment(it.id, it.category, it.maxMarks, it.heldOn) },
            ms.map { CalcMark(it.assessmentId, it.studentId, it.value, it.special) }, students,
        )
        return g.results.map { Computed(it, g.classSize, g.classAverage) }
    }

    private fun write(rows: List<Computed>, groupId: UUID, subjectId: UUID, kind: PeriodKind, ref: UUID, list: List<GradedAssessment>, scheme: GradingScheme?, now: Timestamp) {
        val visible = Date.valueOf(list.mapNotNull { it.releaseOn }.maxOrNull() ?: access.today())
        jdbc.batchUpdate(
            """insert into grading.result (id, tenant_id, student_id, subject_id, class_section_id, period_kind, period_ref, status, percent, earned, possible, letter, gpa,
                 passed, class_rank, class_size, class_average, breakdown, scheme_id, scheme_version, visible_from, computed_at)
               values (?, platform.current_tenant(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?)""",
            rows.map { c ->
                val r = c.result
                arrayOf<Any?>(
                    Ids.newId(), r.studentId, subjectId, groupId, kind.name, ref, r.status.name, r.percent, r.earned, r.possible, r.letter, r.gpa, r.passed, r.rank,
                    c.classSize, c.classAverage, dbJson.writeValueAsString(r.breakdown.map { BreakdownDto(it.key, it.percent, it.weight) }), scheme?.id, scheme?.schemeVersion,
                    visible, now,
                )
            },
        )
    }

    /** A RANGE period is computed on request from the published assessments held between the dates. */
    private fun rangeResults(studentId: UUID?, classId: UUID?, subjectId: UUID?, from: LocalDate, to: LocalDate, learner: Boolean): List<ComputedResultDto> {
        if (to.isBefore(from)) throw DomainException("invalid-range", "The end date is before the start")
        val groups = if (classId != null) listOf(classId) else jdbc.queryForList(
            "select distinct class_section_id from grading.result where student_id = ?", UUID::class.java, studentId,
        ).filterNotNull()
        val out = ArrayList<ComputedResultDto>()
        for (g in groups) {
            val subjects = subjectId?.let { listOf(it) } ?: jdbc.queryForList(
                "select distinct subject_id from grading.assessment where coalesce(class_section_id, elective_group_id) = ? and batch_status = 'PUBLISHED' and deleted_at is null",
                UUID::class.java, g,
            ).filterNotNull()
            for (subject in subjects) {
                if (!learner && !staffSees(g, subject)) continue
                val inRange = groupAssessments(g, subject, true).filter { a ->
                    a.heldOn != null && !a.heldOn!!.isBefore(from) && !a.heldOn!!.isAfter(to) && (!learner || (a.releaseOn ?: LocalDate.MAX) <= access.today())
                }
                if (inRange.isEmpty()) continue
                val sample = inRange.first()
                val scheme = schemeFor(sample.academicYearId, sample.gradeNodeId, subject)
                compute(scheme?.rules() ?: DEFAULT_RULES, inRange, groupStudents(g, inRange), true)
                    .filter { studentId == null || it.result.studentId == studentId }
                    .forEach { out += it.toDto(subject, g, PeriodKind.RANGE, null, from, to, true, null, scheme?.schemeVersion) }
            }
        }
        return out
    }

    private fun Computed.toDto(subject: UUID, group: UUID, kind: PeriodKind, ref: UUID?, from: LocalDate?, to: LocalDate?, published: Boolean, visible: LocalDate?, version: Int?) =
        ComputedResultDto(
            result.studentId, subject, group, kind, ref, from, to, result.status, result.percent, result.earned, result.possible, result.letter, result.gpa,
            result.passed, result.rank, classSize, classAverage, result.breakdown.map { BreakdownDto(it.key, it.percent, it.weight) }, published, visible, version,
        )

    private fun select(all: List<GradedAssessment>, f: PeriodFilterDto): List<GradedAssessment>? {
        val list = when (f.periodKind) {
            PeriodKind.EXAM -> all.filter { it.id == f.periodRef }
            PeriodKind.RANGE -> {
                val from = f.from ?: throw DomainException("from-required", "Give the start date")
                val to = f.to ?: throw DomainException("to-required", "Give the end date")
                all.filter { it.heldOn != null && !it.heldOn!!.isBefore(from) && !it.heldOn!!.isAfter(to) }
            }
            else -> {
                val p = f.periodRef?.let { academic.gradingPeriod(it) } ?: throw DomainException("period-required", "Choose the grading period")
                val byId = all.map { it.gradingPeriodId }.toSet().associateWith { academic.gradingPeriod(it) }
                all.filter { a -> byId[a.gradingPeriodId]?.let { contains(p, it) } == true }
            }
        }
        return list.ifEmpty { null }
    }

    private fun contains(outer: GradingPeriodInfo, inner: GradingPeriodInfo) =
        outer.academicYearId == inner.academicYearId && !inner.startsOn.isBefore(outer.startsOn) && !inner.endsOn.isAfter(outer.endsOn)

    private fun groupAssessments(groupId: UUID, subjectId: UUID, publishedOnly: Boolean): List<GradedAssessment> {
        val ids = jdbc.queryForList(
            """select id from grading.assessment where coalesce(class_section_id, elective_group_id) = ? and subject_id = ? and deleted_at is null
               ${if (publishedOnly) "and batch_status = 'PUBLISHED'" else ""} order by held_on nulls first, created_at""",
            UUID::class.java, groupId, subjectId,
        ).filterNotNull()
        val byId = assessments.findAllById(ids).associateBy { it.id }
        return ids.mapNotNull { byId[it] }
    }

    /** The group's students: the roster on the last assessment's date, plus anyone with a mark. */
    private fun groupStudents(groupId: UUID, list: List<GradedAssessment>): List<UUID> {
        val last = list.maxByOrNull { it.heldOn ?: LocalDate.MIN } ?: return emptyList()
        val roster = curriculum.roster(last.teachingAssignmentId, last.heldOn ?: access.today())
        val marked = if (list.isEmpty()) emptyList() else jdbc.queryForList(
            "select distinct student_id from grading.mark where deleted_at is null and assessment_id in (${list.joinToString(",") { "?" }})",
            UUID::class.java, *list.map { it.id }.toTypedArray(),
        ).filterNotNull()
        return (roster + marked).distinct()
    }

    private fun staffSees(groupId: UUID, subjectId: UUID): Boolean = when (access.scope()) {
        is AccessScope.Assignments -> (groupId to subjectId) in access.teacherGroups()
        else -> access.branchOfGroup(groupId)?.let { access.officeSees(it, subjectId) } == true
    }

    private fun checkOffice(branchId: UUID, subjectId: UUID?) {
        val ok = when (val s = access.scope()) {
            AccessScope.Tenant, AccessScope.Platform -> true
            is AccessScope.Branches -> branchId in s.branchIds
            is AccessScope.Department -> branchId in s.branchIds && (subjectId == null || subjectId in s.subjectIds)
            else -> false
        }
        if (!ok) throw NotFoundException("AcademicYear", branchId)
    }

    private fun validate(w: SchemeDto) {
        if (w.categories.isEmpty()) throw DomainException("categories-required", "Add at least one category")
        if (w.categories.map { it.key }.toSet().size != w.categories.size) throw DomainException("duplicate-category", "A category appears twice")
        if (w.categories.any { it.weight.signum() < 0 || it.weight > BigDecimal(100) }) throw DomainException("invalid-weight", "Weights are 0 to 100")
        if (w.categories.none { it.weight.signum() > 0 }) throw DomainException("invalid-weight", "At least one category needs a weight")
        if (w.categories.any { (it.aggregation == Aggregation.BEST_OF_N || it.aggregation == Aggregation.DROP_LOWEST_N) && (it.n == null || it.n < 1) })
            throw DomainException("n-required", "Best-of and drop-lowest need N of at least 1")
        if (w.decimals !in 0..4) throw DomainException("invalid-decimals", "Decimals are 0 to 4")
        if (w.passThreshold.signum() < 0 || w.passThreshold > BigDecimal(100)) throw DomainException("invalid-pass-threshold", "The pass mark is 0 to 100")
        if ((w.scaleKind == ScaleKind.LETTER || w.scaleKind == ScaleKind.GPA) && w.bands.isEmpty()) throw DomainException("bands-required", "Letter and GPA scales need bands")
        w.bands.forEach { b ->
            if (b.minPct > b.maxPct || b.minPct.signum() < 0 || b.maxPct > BigDecimal(100)) throw DomainException("invalid-band", "A band runs from a lower to a higher percentage within 0 to 100")
            if (w.scaleKind == ScaleKind.GPA && b.gpaPoints == null) throw DomainException("invalid-band", "GPA bands need points")
        }
        val sorted = w.bands.sortedBy { it.minPct }
        sorted.zipWithNext().forEach { (lo, hi) -> if (hi.minPct <= lo.maxPct) throw DomainException("overlapping-bands", "Bands overlap") }
    }

    private fun snapshot(s: GradingScheme) {
        jdbc.update(
            "insert into grading.scheme_version (id, tenant_id, scheme_id, number, snapshot, created_at, created_by) values (?, ?, ?, ?, ?::jsonb, ?, ?)",
            Ids.newId(), s.tenantId, s.id, s.schemeVersion, dbJson.writeValueAsString(dto(s)), Timestamp.from(access.now()), access.userId(),
        )
    }

    private fun dto(s: GradingScheme) = SchemeDto(
        s.id, s.academicYearId, s.gradeNodeId, s.subjectId, s.track, s.schemeVersion, s.scaleKind, s.passThreshold, s.rounding, s.decimals, s.rankMethod,
        s.absentPolicy, s.excusedPolicy, s.categories, s.bands, s.version,
    )

    companion object {
        /** Used when no scheme is set up: every category counts equally, percentages rounded to 2 decimals. */
        val DEFAULT_RULES = SchemeRules(
            categories = CategoryKey.entries.map { SchemeCategory(it, LocalizedText(it.name, it.name), BigDecimal.ONE, Aggregation.AVERAGE) },
        )
    }
}
