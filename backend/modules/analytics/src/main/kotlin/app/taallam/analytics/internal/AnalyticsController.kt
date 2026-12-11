package app.taallam.analytics.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.json.JsonMapper
import java.time.LocalDate
import java.util.UUID

/** M27–M30 analytics endpoints (api/openapi/taallam.yaml, tag analytics). */
@RestController
@RequestMapping("/api/v1")
class AnalyticsController(
    private val periods: Periods,
    private val students: StudentAnalytics,
    private val teachers: TeacherEvaluations,
    private val subjects: SubjectAnalyticsService,
    private val dashboards: Dashboards,
    private val surveys: Surveys,
    private val export: AnalyticsExport,
    private val rebuild: AnalyticsRebuild,
    private val json: JsonMapper,
    private val cache: ResultCache,
) {
    private fun english() = TaallamContext.require().locale.language == "en"
    private fun t(ar: String, en: String) = if (english()) en else ar

    @GetMapping("/analytics/students/{id}/subjects")
    @RequiresPermission("analytics:student:view")
    fun studentSubjects(
        @PathVariable id: UUID, @RequestParam(required = false) periodKind: String?, @RequestParam(required = false) periodRef: UUID?,
        @RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?, @RequestParam(required = false) format: String?,
    ): ResponseEntity<*> {
        val r = students.subjects(id, periods.resolve(periodKind, periodRef, from, to))
        return render(format, "student-subjects", r) {
            Sheet(
                t("مستوى الطالب في المواد", "Student level by subject"),
                listOf(t("المادة", "Subject"), t("المستوى %", "Level %"), t("متوسط الفصل %", "Class average %"), t("الاتجاه", "Direction")),
                r.subjects.map { listOf(if (english()) it.subjectName?.en ?: it.subjectName?.ar else it.subjectName?.ar, it.percent, it.classAverage, it.direction) },
            )
        }
    }

    @GetMapping("/analytics/students/{id}/mastery")
    @RequiresPermission("analytics:student:view")
    fun mastery(
        @PathVariable id: UUID, @RequestParam(required = false) subjectId: UUID?, @RequestParam(required = false) periodKind: String?,
        @RequestParam(required = false) periodRef: UUID?, @RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?,
    ) = students.mastery(id, subjectId, periods.resolve(periodKind, periodRef, from, to))

    @GetMapping("/analytics/students/{id}/engagement")
    @RequiresPermission("analytics:student:view")
    fun engagement(
        @PathVariable id: UUID, @RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?,
        @RequestParam(required = false) bucket: String?,
    ) = students.engagement(id, from, to, bucket)

    @GetMapping("/analytics/early-warnings")
    @RequiresPermission("analytics:student:view")
    fun warnings(@RequestParam(required = false) classId: UUID?, @RequestParam(required = false) studentId: UUID?, @RequestParam(defaultValue = "true") open: Boolean) =
        students.warnings(classId, studentId, open)

    @GetMapping("/analytics/teachers/{id}/evaluation")
    @RequiresPermission("analytics:teacher:view")
    fun evaluation(
        @PathVariable id: UUID, @RequestParam(required = false) periodKind: String?, @RequestParam(required = false) periodRef: UUID?,
        @RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?, @RequestParam(required = false) format: String?,
    ): ResponseEntity<*> {
        val r = teachers.evaluate(id, periods.resolve(periodKind, periodRef, from, to))
        return render(format, "teacher-evaluation", r) {
            val weights = r.weights.asMap()
            Sheet(
                t("تقييم المعلم", "Teacher evaluation") + (r.teacherName?.let { " — " + (if (english()) it.en ?: it.ar else it.ar) } ?: ""),
                listOf(t("المكوّن", "Component"), t("الدرجة", "Score"), t("القيمة", "Value"), t("الوحدة", "Unit"), t("الوزن", "Weight")),
                r.components.map { listOf(it.key, it.score, it.raw, it.unit, weights[it.key]) } + listOf(listOf(t("المجموع المرجّح", "Composite"), r.composite, null, null, 100.0)),
            )
        }
    }

    @GetMapping("/analytics/teacher-evaluation/weights")
    @RequiresPermission("analytics:teacher:configure")
    fun weights() = teachers.weights()

    @PutMapping("/analytics/teacher-evaluation/weights")
    @RequiresPermission("analytics:teacher:configure")
    fun putWeights(@RequestBody w: TeacherWeights) = teachers.putWeights(w)

    @PostMapping("/observations")
    @RequiresPermission("analytics:teacher:observe")
    fun observe(@RequestBody b: ObservationBody): ResponseEntity<Map<String, UUID>> = ResponseEntity.status(HttpStatus.CREATED).body(mapOf("id" to teachers.observe(b)))

    @GetMapping("/surveys")
    @RequiresPermission("analytics:survey:respond")
    fun surveys() = surveys.list()

    @PostMapping("/surveys")
    @RequiresPermission("analytics:teacher:configure")
    fun createSurvey(@RequestBody b: SurveyBody): ResponseEntity<SurveyDto> = ResponseEntity.status(HttpStatus.CREATED).body(surveys.create(b))

    @GetMapping("/surveys/{id}/teachers")
    @RequiresPermission("analytics:survey:respond")
    fun surveyTeachers(@PathVariable id: UUID) = surveys.teachers(id)

    @PostMapping("/surveys/{id}/responses")
    @RequiresPermission("analytics:survey:respond")
    fun respond(@PathVariable id: UUID, @RequestBody b: SurveyResponseBody): ResponseEntity<Map<String, UUID>> =
        ResponseEntity.status(HttpStatus.CREATED).body(mapOf("id" to surveys.respond(id, b)))

    @GetMapping("/analytics/subjects")
    @RequiresPermission("analytics:subject:view")
    fun subject(
        @RequestParam(required = false) subjectId: UUID?, @RequestParam(required = false) classId: UUID?, @RequestParam(required = false) teacherId: UUID?,
        @RequestParam(required = false) periodKind: String?, @RequestParam(required = false) periodRef: UUID?,
        @RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?, @RequestParam(required = false) format: String?,
    ): ResponseEntity<*> {
        val r = subjects.subject(subjectId ?: throw DomainException("subject-required", "Choose the subject"), classId, teacherId, periods.resolve(periodKind, periodRef, from, to))
        return render(format, "subject-analytics", r) {
            Sheet(
                t("تحليل المادة", "Subject analytics"),
                listOf(t("الفصل", "Class"), t("المعلم", "Teacher"), t("الطلاب", "Students"), t("المتوسط %", "Average %"), t("نسبة النجاح %", "Pass rate %")),
                r.byClass.map { listOf(it.classCode, it.teacherName?.let { n -> if (english()) n.en ?: n.ar else n.ar }, it.students, it.average, it.passRate) } +
                    listOf(listOf(t("الإجمالي", "Total"), null, r.students, r.average, r.passRate)),
            )
        }
    }

    @GetMapping("/analytics/exams/{id}/item-analysis")
    @RequiresPermission("analytics:subject:view")
    fun itemAnalysis(@PathVariable id: UUID) = subjects.itemAnalysis(id, json)

    @GetMapping("/dashboards/{kind}")
    @RequiresPermission("analytics:dashboard:view")
    fun dashboard(
        @PathVariable kind: String, @RequestParam(required = false) scopeId: UUID?, @RequestParam(required = false) periodKind: String?,
        @RequestParam(required = false) periodRef: UUID?, @RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?,
    ): Dashboard {
        val period = periods.resolve(periodKind, periodRef, from, to)
        // The platform console counts institutions with a few small queries and must show a new one at once.
        return if (kind == "platform") dashboards.build(kind, scopeId, period) else cache.get("dashboard", kind, scopeId, period) { dashboards.build(kind, scopeId, period) }
    }

    @PostMapping("/analytics/rebuild")
    @RequiresPermission("analytics:model:rebuild")
    fun rebuild(): ResponseEntity<JobView> = ResponseEntity.accepted().body(rebuild.start())

    private fun render(format: String?, name: String, data: Any, sheet: () -> Sheet): ResponseEntity<*> = when ((format ?: "JSON").uppercase()) {
        "JSON" -> ResponseEntity.ok(data)
        "XLSX" -> file(export.xlsx(sheet(), english()), "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "$name.xlsx")
        "PDF" -> file(export.pdf(sheet(), english()), MediaType.APPLICATION_PDF_VALUE, "$name.pdf")
        else -> throw DomainException("unsupported-format", "Format $format is not available here")
    }

    private fun file(bytes: ByteArray, type: String, name: String): ResponseEntity<ByteArray> = ResponseEntity.ok()
        .contentType(MediaType.parseMediaType(type)).header(HttpHeaders.CONTENT_DISPOSITION, "attachment; filename=\"$name\"")
        .header(HttpHeaders.CACHE_CONTROL, "no-store").body(bytes)
}
