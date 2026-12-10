package app.taallam.curriculum.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.platform.imports.ImportChecks
import app.taallam.platform.imports.ImportColumn
import app.taallam.platform.imports.ImportCommitted
import app.taallam.platform.imports.ImportError
import app.taallam.platform.imports.ImportHandler
import app.taallam.platform.imports.ImportRow
import app.taallam.platform.imports.ImportRowOutcome
import app.taallam.platform.imports.ImportSession
import app.taallam.platform.security.RequiresPermission
import app.taallam.platform.sync.SyncOpCommand
import app.taallam.platform.sync.SyncOpHandler
import app.taallam.platform.sync.SyncOutcome
import org.springframework.http.HttpStatus
import org.springframework.stereotype.Component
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
import tools.jackson.databind.json.JsonMapper
import java.time.LocalDate
import java.util.UUID

@RestController
@RequestMapping("/api/v1")
class TeachingController(private val syllabi: SyllabusService, private val plans: PlanService) {

    @GetMapping("/syllabi")
    @RequiresPermission("curriculum:syllabus:view")
    fun syllabi(
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) gradeNodeId: UUID?,
        @RequestParam(required = false) academicYearId: UUID?,
    ) = syllabi.list(subjectId, gradeNodeId, academicYearId)

    @PostMapping("/syllabi")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("curriculum:syllabus:create")
    fun createSyllabus(@RequestBody b: SyllabusDto) = syllabi.create(b)

    @GetMapping("/syllabi/{id}")
    @RequiresPermission("curriculum:syllabus:view")
    fun syllabus(@PathVariable id: UUID) = syllabi.get(id)

    @PutMapping("/syllabi/{id}")
    @RequiresPermission("curriculum:syllabus:update")
    fun replaceSyllabus(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: SyllabusDto) =
        syllabi.replace(id, b, ifMatch)

    @GetMapping("/teaching-plans")
    @RequiresPermission("curriculum:plan:view")
    fun plans(
        @RequestParam(required = false) classId: UUID?,
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) termId: UUID?,
    ) = plans.list(classId, subjectId, termId)

    @PostMapping("/teaching-plans")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("curriculum:plan:create")
    fun createPlan(@RequestBody b: TeachingPlanDto) = plans.create(b)

    @GetMapping("/teaching-plans/{id}")
    @RequiresPermission("curriculum:plan:view")
    fun plan(@PathVariable id: UUID) = plans.get(id)

    @PutMapping("/teaching-plans/{id}")
    @RequiresPermission("curriculum:plan:create")
    fun replacePlan(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: TeachingPlanDto) =
        plans.replace(id, b, ifMatch)

    @GetMapping("/teaching-plans/{id}/deliveries")
    @RequiresPermission("curriculum:plan:view")
    fun deliveries(@PathVariable id: UUID) = plans.deliveriesOf(id)

    @PostMapping("/teaching-plans/{id}/deliveries")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("curriculum:plan:mark-taught")
    fun markTaught(@PathVariable id: UUID, @RequestBody b: DeliveryDto) = plans.markTaught(id, b)

    @GetMapping("/coverage")
    @RequiresPermission("curriculum:plan:view")
    fun coverage(
        @RequestParam(required = false) classId: UUID?,
        @RequestParam(required = false) teacherId: UUID?,
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) asOf: LocalDate?,
    ) = plans.coverage(classId, teacherId, subjectId, asOf)

    @GetMapping("/curriculum/settings")
    @RequiresPermission("curriculum:plan:view")
    fun settings() = plans.settings()

    @PutMapping("/curriculum/settings")
    @RequiresPermission("curriculum:syllabus:update")
    fun updateSettings(@RequestBody b: CurriculumSettingsDto) = plans.updateSettings(b)
}

data class MarkTaughtOp(val planId: UUID, val lessonId: UUID, val taughtOn: LocalDate, val periodNo: Int? = null, val notes: String? = null)

/** Offline `curriculum.mark-taught` (R5.3): the op id is kept with the delivery, so a replay never records the lesson twice. */
@Component
class MarkTaughtSyncOp(private val plans: PlanService, private val json: JsonMapper) : SyncOpHandler {
    override val type = "curriculum.mark-taught"
    override val permission = "curriculum:plan:mark-taught"

    override fun apply(op: SyncOpCommand): SyncOutcome {
        val b = json.treeToValue(op.payload, MarkTaughtOp::class.java)
        return SyncOutcome.Applied(plans.markTaught(b.planId, DeliveryDto(lessonId = b.lessonId, taughtOn = b.taughtOn, periodNo = b.periodNo, notes = b.notes), op.opId.toString()))
    }
}

private fun col(key: String, ar: String, en: String, required: Boolean = false, example: String = "") = ImportColumn(key, LocalizedText(ar, en), required, example)

/**
 * SYLLABUS import (R5.1): one row per learning objective (or per lesson without objectives). Units, lessons and objectives
 * are matched by code within the syllabus of the row's subject and grade, so a file can be imported again to update titles.
 */
@Component
class SyllabusImportHandler(
    private val syllabi: SyllabusRepository,
    private val units: SyllabusUnitRepository,
    private val lessons: SyllabusLessonRepository,
    private val objectives: LearningObjectiveRepository,
    private val academic: AcademicApi,
) : ImportHandler {
    override val entity = "SYLLABUS"
    override val columns = listOf(
        col("subjectCode", "رمز المادة", "Subject code", true, "MATH"),
        col("gradeCode", "رمز الصف", "Grade code", true, "G1"),
        col("unitCode", "رمز الوحدة", "Unit code", true, "U1"),
        col("unitTitleAr", "عنوان الوحدة", "Unit title (Arabic)", true, "الأعداد"),
        col("unitTitleEn", "عنوان الوحدة بالإنجليزية", "Unit title (English)", example = "Numbers"),
        col("lessonCode", "رمز الدرس", "Lesson code", true, "U1-L1"),
        col("lessonTitleAr", "عنوان الدرس", "Lesson title (Arabic)", true, "العد حتى ١٠"),
        col("lessonTitleEn", "عنوان الدرس بالإنجليزية", "Lesson title (English)", example = "Counting to 10"),
        col("plannedPeriods", "عدد الحصص", "Planned periods", example = "2"),
        col("objectiveCode", "رمز الهدف", "Objective code", example = "U1-L1-O1"),
        col("objectiveAr", "نص الهدف", "Objective (Arabic)", example = "يعد التلميذ حتى ١٠"),
        col("objectiveEn", "نص الهدف بالإنجليزية", "Objective (English)", example = "Counts to 10"),
        col("bloomLevel", "مستوى بلوم", "Bloom level", example = "REMEMBER"),
    )

    override fun open(options: Map<String, Any?>): ImportSession {
        val yearId = options["academicYearId"]?.toString()?.let { runCatching { UUID.fromString(it) }.getOrNull() }
            ?: throw DomainException("academic-year-required", "Choose the academic year to import the syllabus into")
        val year = academic.year(yearId) ?: throw DomainException("academic-year-required", "Unknown academic year")
        return object : ImportSession {
            override fun validate(row: ImportRow): List<ImportError> {
                val errors = ImportChecks.required(row, listOf("subjectCode", "gradeCode", "unitCode", "unitTitleAr", "lessonCode", "lessonTitleAr")).toMutableList()
                row["subjectCode"]?.let { if (academic.subjectByCode(it.trim().uppercase()) == null) errors += ImportError("subjectCode", "unknown-subject", "No subject $it") }
                row["gradeCode"]?.let { if (academic.gradeByCode(year.branchId, it.trim()) == null) errors += ImportError("gradeCode", "unknown-grade", "No grade $it in this branch") }
                row["plannedPeriods"]?.let { if (ImportChecks.parseInt(it)?.takeIf { n -> n in 1..100 } == null) errors += ImportError("plannedPeriods", "invalid-number", "Use a whole number 1–100") }
                row["bloomLevel"]?.let { if (runCatching { BloomLevel.valueOf(it.trim().uppercase()) }.isFailure) errors += ImportError("bloomLevel", "invalid-bloom", "Use REMEMBER … CREATE") }
                if (row["objectiveCode"] != null && row["objectiveAr"].isNullOrBlank()) errors += ImportError("objectiveAr", "required", "The objective needs a text")
                return errors
            }

            override fun commit(row: ImportRow): ImportCommitted {
                val subject = academic.subjectByCode(row["subjectCode"]!!.trim().uppercase())!!
                val grade = academic.gradeByCode(year.branchId, row["gradeCode"]!!.trim())!!
                var created = false
                val s = syllabi.findBySubjectIdAndGradeNodeIdAndAcademicYearIdAndDeletedAtIsNull(subject.id, grade.id, yearId)
                    ?: syllabi.save(Syllabus(subject.id, grade.id, yearId)).also { created = true }
                val unitList = units.findAllBySyllabusIdAndDeletedAtIsNull(s.id)
                val unitCode = row["unitCode"]!!.trim()
                val unitTitle = LocalizedText(row["unitTitleAr"]!!, row["unitTitleEn"])
                val unit = unitList.firstOrNull { it.code.equals(unitCode, true) }?.apply { title = unitTitle }
                    ?: units.save(SyllabusUnit(app.taallam.kernel.Ids.newId(), s.id, unitCode, unitTitle, unitList.size + 1)).also { created = true }
                val lessonList = lessons.findAllBySyllabusIdAndDeletedAtIsNull(s.id)
                val lessonCode = row["lessonCode"]!!.trim()
                val lessonTitle = LocalizedText(row["lessonTitleAr"]!!, row["lessonTitleEn"])
                val periods = row["plannedPeriods"]?.let { ImportChecks.parseInt(it) } ?: 1
                val lesson = lessonList.firstOrNull { it.code.equals(lessonCode, true) }?.apply { unitId = unit.id; title = lessonTitle; plannedPeriods = periods }
                    ?: lessons.save(SyllabusLesson(app.taallam.kernel.Ids.newId(), s.id, unit.id, lessonCode, lessonTitle, lessonList.count { it.unitId == unit.id } + 1, periods)).also { created = true }
                row["objectiveCode"]?.trim()?.let { code ->
                    val text = LocalizedText(row["objectiveAr"]!!, row["objectiveEn"])
                    val bloom = row["bloomLevel"]?.let { BloomLevel.valueOf(it.trim().uppercase()) }
                    objectives.findAllByLessonIdInAndDeletedAtIsNull(listOf(lesson.id)).firstOrNull { it.code.equals(code, true) }
                        ?.apply { this.text = text; bloomLevel = bloom }
                        ?: objectives.save(LearningObjective(app.taallam.kernel.Ids.newId(), lesson.id, code, text, bloom)).also { created = true }
                }
                return ImportCommitted(if (created) ImportRowOutcome.CREATED else ImportRowOutcome.UPDATED, s.id)
            }
        }
    }
}
