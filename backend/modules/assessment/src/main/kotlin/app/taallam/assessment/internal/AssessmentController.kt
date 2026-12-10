package app.taallam.assessment.internal

import app.taallam.files.FileAccessResolver
import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresPermission
import app.taallam.platform.web.Page
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.web.bind.annotation.DeleteMapping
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
import java.util.UUID

@RestController
@RequestMapping("/api/v1")
class AssessmentController(
    private val questions: QuestionService,
    private val exams: ExamService,
    private val printing: ExamPrinting,
    private val wordImport: WordQuestionImport,
    private val pools: QuestionPoolService,
) {
    // ─────────────── M11 question bank ───────────────

    @GetMapping("/questions")
    @RequiresPermission("questions:question:view")
    fun listQuestions(
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) unitId: UUID?,
        @RequestParam(required = false) lessonId: UUID?,
        @RequestParam(required = false) type: QuestionType?,
        @RequestParam(required = false) difficulty: Int?,
        @RequestParam(required = false) status: QuestionStatus?,
        @RequestParam(required = false) q: String?,
        @RequestParam(required = false, defaultValue = "false") mine: Boolean,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(required = false) limit: Int?,
    ): Page<QuestionDto> = questions.list(subjectId, unitId, lessonId, type, difficulty, status, q, mine, cursor, limit)

    @PostMapping("/questions")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("questions:question:create")
    fun createQuestion(@RequestBody w: QuestionWriteDto): QuestionDto = questions.create(w)

    @GetMapping("/questions/{id}")
    @RequiresPermission("questions:question:view")
    fun getQuestion(@PathVariable id: UUID): QuestionDto = questions.get(id)

    @GetMapping("/questions/{id}/versions")
    @RequiresPermission("questions:question:view")
    fun questionVersions(@PathVariable id: UUID): List<QuestionDto> = questions.history(id)

    @PutMapping("/questions/{id}")
    @RequiresPermission("questions:question:update")
    fun updateQuestion(@PathVariable id: UUID, @RequestBody w: QuestionWriteDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): QuestionDto =
        questions.update(id, w, ifMatch)

    @PostMapping("/questions/{id}/review")
    @RequiresPermission("questions:question:view")
    fun reviewQuestion(@PathVariable id: UUID, @RequestBody r: QuestionReviewDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): QuestionDto =
        questions.review(id, r, ifMatch)

    @DeleteMapping("/questions/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("questions:question:delete")
    fun deleteQuestion(@PathVariable id: UUID) = questions.delete(id)

    @GetMapping("/question-pools")
    @RequiresPermission("questions:question:view")
    fun listPools(@RequestParam(required = false) subjectId: UUID?): List<QuestionPoolDto> = pools.list(subjectId)

    @PostMapping("/question-pools")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("questions:question:create")
    fun createPool(@RequestBody b: QuestionPoolDto): QuestionPoolDto = pools.create(b)

    @GetMapping("/question-pools/{id}")
    @RequiresPermission("questions:question:view")
    fun getPool(@PathVariable id: UUID): QuestionPoolDto = pools.get(id)

    @PutMapping("/question-pools/{id}")
    @RequiresPermission("questions:question:create")
    fun updatePool(@PathVariable id: UUID, @RequestBody b: QuestionPoolDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): QuestionPoolDto =
        pools.update(id, b, ifMatch)

    @DeleteMapping("/question-pools/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("questions:question:create")
    fun deletePool(@PathVariable id: UUID) = pools.delete(id)

    @PostMapping("/questions/import/word")
    @RequiresPermission("questions:question:import")
    fun importWord(@RequestBody r: WordImportRequest): WordImportReport = wordImport.run(r)

    @GetMapping("/questions/import/word-template")
    @RequiresPermission("questions:question:import")
    fun wordTemplate(): ResponseEntity<ByteArray> = ResponseEntity.ok()
        .contentType(MediaType.parseMediaType("application/vnd.openxmlformats-officedocument.wordprocessingml.document"))
        .header(HttpHeaders.CONTENT_DISPOSITION, "attachment; filename=\"taallam-questions-template.docx\"")
        .body(wordImport.template())

    // ─────────────── M12 exam builder ───────────────

    @GetMapping("/exams")
    @RequiresPermission("exams:exam:view")
    fun listExams(
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) status: ExamStatus?,
        @RequestParam(required = false) templates: Boolean?,
        @RequestParam(required = false) q: String?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(required = false) limit: Int?,
    ): Page<ExamDto> = exams.list(subjectId, status, templates, q, cursor, limit)

    @PostMapping("/exams")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("exams:exam:create")
    fun createExam(@RequestBody w: ExamWriteDto): ExamDto = exams.create(w)

    @GetMapping("/exams/{id}")
    @RequiresPermission("exams:exam:view")
    fun getExam(@PathVariable id: UUID): ExamDto = exams.get(id)

    @PutMapping("/exams/{id}")
    @RequiresPermission("exams:exam:update")
    fun updateExam(@PathVariable id: UUID, @RequestBody w: ExamWriteDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ExamDto =
        exams.update(id, w, ifMatch)

    @DeleteMapping("/exams/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("exams:exam:delete")
    fun deleteExam(@PathVariable id: UUID) = exams.delete(id)

    @PutMapping("/exams/{id}/structure")
    @RequiresPermission("exams:exam:update")
    fun saveStructure(@PathVariable id: UUID, @RequestBody s: ExamStructureDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ExamDto =
        exams.saveStructure(id, s, ifMatch)

    @PostMapping("/exams/{id}/blueprint")
    @RequiresPermission("exams:exam:update")
    fun blueprint(@PathVariable id: UUID, @RequestBody b: BlueprintDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ExamDto =
        exams.generateFromBlueprint(id, b, ifMatch)

    @PostMapping("/exams/{id}/review")
    @RequiresPermission("exams:exam:view")
    fun reviewExam(@PathVariable id: UUID, @RequestBody r: ExamReviewDto, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ExamDto =
        exams.review(id, r, ifMatch)

    @PostMapping("/exams/{id}/copy")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("exams:exam:create")
    fun copyExam(@PathVariable id: UUID, @RequestBody c: ExamCopyDto): ExamDto = exams.copy(id, c)

    @GetMapping("/exams/{id}/variants")
    @RequiresPermission("exams:exam:view")
    fun variants(@PathVariable id: UUID): List<VariantDto> = exams.variants(id)

    // ─────────────── M13 printing ───────────────

    @PostMapping("/exams/{id}/print")
    @ResponseStatus(HttpStatus.ACCEPTED)
    @RequiresPermission("exams:exam:print")
    fun print(@PathVariable id: UUID, @RequestBody r: PrintRequest): JobView = printing.start(id, r)

    @PostMapping("/exams/{id}/seating")
    @RequiresPermission("exams:exam:print")
    fun seating(@PathVariable id: UUID, @RequestBody r: PrintRequest): SeatingPlan = printing.seating(id, r)
}

/** Images in questions (stems and options) may be opened by whoever may see a question that uses them. */
@Component
class QuestionFileAccess(private val jdbc: JdbcTemplate, private val questions: QuestionService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? {
        val pattern = "%$fileId%"
        val ids = jdbc.queryForList(
            "select distinct question_id from assessment.question_version where stem::text like ? or options::text like ? limit 20",
            UUID::class.java, pattern, pattern,
        ).filterNotNull()
        if (ids.isEmpty()) return null
        return ids.any { id -> runCatching { questions.loadVisible(id) }.isSuccess }
    }
}
