package app.taallam.assessment.internal

import app.taallam.academic.AcademicApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainEvent
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.kernel.RichDocs
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.Authz
import app.taallam.platform.web.Page
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.security.SecureRandom
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

// ───────────────────────── DTOs ─────────────────────────

data class ExamWriteDto(
    val title: LocalizedText,
    val subjectId: UUID,
    val gradeNodeId: UUID,
    val branchId: UUID? = null,
    val academicYearId: UUID? = null,
    val instructions: Map<String, Any?>? = null,
    val durationMin: Int = 60,
    val mode: ExamMode = ExamMode.PAPER,
    val lang: String = "ar",
    val heldOn: LocalDate? = null,
    val termLabel: LocalizedText? = null,
    val shuffleQuestions: Boolean = true,
    val shuffleOptions: Boolean = true,
    val variantCount: Int = 1,
    val isTemplate: Boolean = false,
)

data class ExamQuestionWriteDto(val questionId: UUID, val questionVersionId: UUID? = null, val marks: BigDecimal? = null, val answerLines: Int? = null)

data class SectionWriteDto(val title: LocalizedText, val instructions: Map<String, Any?>? = null, val questions: List<ExamQuestionWriteDto> = emptyList())

data class ExamStructureDto(val sections: List<SectionWriteDto>)

/** One blueprint row: how many approved questions to draw for a unit/lesson × difficulty × type cell (R12.1), or from a question pool. */
data class BlueprintRule(
    val unitId: UUID? = null,
    val lessonId: UUID? = null,
    val difficulty: Int? = null,
    val type: QuestionType? = null,
    val count: Int,
    val marks: BigDecimal? = null,
    val poolId: UUID? = null,
)

data class BlueprintDto(val rules: List<BlueprintRule>, val seed: Long? = null)

data class ExamReviewDto(val action: String, val note: String? = null)

data class ExamCopyDto(val title: LocalizedText? = null, val asTemplate: Boolean = false, val heldOn: LocalDate? = null)

data class ExamQuestionDto(
    val id: UUID,
    val questionId: UUID,
    val questionVersionId: UUID,
    val versionNumber: Int,
    val latestVersionNumber: Int,
    val type: QuestionType,
    val marks: BigDecimal,
    val ordinal: Int,
    val answerLines: Int?,
    val difficulty: Int,
    val unitId: UUID?,
    val stem: Map<String, Any?>,
    val options: List<OptionDto>,
    val answerSpec: Map<String, Any?>?,
    val rubric: Map<String, Any?>?,
)

data class SectionDto(val id: UUID, val title: LocalizedText, val instructions: Map<String, Any?>?, val ordinal: Int, val questions: List<ExamQuestionDto>)

data class ExamDto(
    val id: UUID,
    val title: LocalizedText,
    val subjectId: UUID,
    val gradeNodeId: UUID,
    val branchId: UUID,
    val academicYearId: UUID?,
    val instructions: Map<String, Any?>?,
    val durationMin: Int,
    val totalMarks: BigDecimal,
    val questionCount: Int,
    val mode: ExamMode,
    val lang: String,
    val status: ExamStatus,
    val isTemplate: Boolean,
    val heldOn: LocalDate?,
    val termLabel: LocalizedText?,
    val shuffleQuestions: Boolean,
    val shuffleOptions: Boolean,
    val variantCount: Int,
    val blueprint: Map<String, Any?>?,
    val authorId: UUID?,
    val authorName: LocalizedText?,
    val submittedAt: Instant?,
    val approvedAt: Instant?,
    val reviewNote: String?,
    val sections: List<SectionDto>?,
    val canEdit: Boolean,
    val canApprove: Boolean,
    val canPrint: Boolean,
    val version: Long,
)

data class VariantDto(val label: String, val seed: Long, val questions: List<VariantQuestion>, val answerKey: List<KeyEntry>, val frozen: Boolean)

data class ExamApproved(
    override val tenantId: UUID,
    val examId: UUID,
    val subjectId: UUID,
    val title: LocalizedText,
    val authorId: UUID?,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Exam"
    override val aggregateId = examId
    override val eventType = "assessment.exam-approved"
}

/** A full exam with its question versions resolved, for printing and variant generation. */
data class ExamContent(
    val exam: Exam,
    val sections: List<ExamSection>,
    val questions: List<ExamQuestion>,
    val versions: Map<UUID, QuestionVersion>,
)

// ───────────────────────── service ─────────────────────────

@Service
class ExamService(
    private val exams: ExamRepository,
    private val sections: ExamSectionRepository,
    private val examQuestions: ExamQuestionRepository,
    private val variants: ExamVariantRepository,
    private val questions: QuestionRepository,
    private val questionVersions: QuestionVersionRepository,
    private val questionService: QuestionService,
    private val pools: QuestionPoolService,
    private val access: AssessmentAccess,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val tenancy: TenancyApi,
    private val audit: AuditTrail,
    private val outbox: OutboxWriter,
    private val jdbc: JdbcTemplate,
) {
    private val random = SecureRandom()

    @Transactional(readOnly = true)
    fun list(subjectId: UUID?, status: ExamStatus?, templates: Boolean?, q: String?, cursor: String?, limit: Int?): Page<ExamDto> {
        val size = (limit ?: 50).coerceIn(1, 200)
        val where = StringBuilder("deleted_at is null")
        val args = ArrayList<Any>()
        subjectId?.let { where.append(" and subject_id = ?"); args += it }
        status?.let { where.append(" and status = ?"); args += it.name }
        templates?.let { where.append(" and is_template = ?"); args += it }
        q?.trim()?.takeIf { it.isNotEmpty() }?.let { where.append(" and lower(title::text) like ?"); args += "%" + it.lowercase().replace("%", "") + "%" }
        cursor?.let { where.append(" and id > ?"); args += UUID.fromString(it) }
        val me = access.userId()
        when (val s = access.scope()) {
            AccessScope.Tenant, AccessScope.Platform -> Unit
            is AccessScope.Branches -> { where.append(" and (created_by = ? or branch_id in (${s.branchIds.joinToString(",") { "?" }}))"); args += me; args.addAll(s.branchIds) }
            is AccessScope.Department -> {
                if (s.subjectIds.isEmpty() || s.branchIds.isEmpty()) { where.append(" and created_by = ?"); args += me }
                else {
                    where.append(" and (created_by = ? or (branch_id in (${s.branchIds.joinToString(",") { "?" }}) and subject_id in (${s.subjectIds.joinToString(",") { "?" }})))")
                    args += me; args.addAll(s.branchIds); args.addAll(s.subjectIds)
                }
            }
            is AccessScope.Assignments -> {
                val subjects = access.teacherSubjects().orEmpty()
                val branch = access.staffBranch()
                if (subjects.isEmpty() || branch == null) { where.append(" and created_by = ?"); args += me }
                else {
                    where.append(" and (created_by = ? or (status = 'APPROVED' and branch_id = ? and subject_id in (${subjects.joinToString(",") { "?" }})))")
                    args += me; args += branch; args.addAll(subjects)
                }
            }
            else -> return Page(emptyList(), null)
        }
        args += size + 1
        val ids = jdbc.queryForList("select id from assessment.exam where $where order by id limit ?", UUID::class.java, *args.toTypedArray()).filterNotNull()
        val page = ids.take(size)
        val byId = exams.findAllById(page).associateBy { it.id }
        val list = page.mapNotNull { byId[it] }
        val counts = if (list.isEmpty()) emptyMap() else jdbc.queryForList(
            "select exam_id, count(*) as n from assessment.exam_question where deleted_at is null and exam_id in (${list.joinToString(",") { "?" }}) group by exam_id",
            *list.map { it.id }.toTypedArray(),
        ).associate { it["exam_id"] as UUID to (it["n"] as Number).toInt() }
        val authors = people.staff(list.mapNotNull { it.authorId }.toSet())
        return Page(list.map { dto(it, null, counts[it.id] ?: 0, authors[it.authorId]?.fullName) }, if (ids.size > size) page.last().toString() else null)
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): ExamDto {
        val e = loadVisible(id)
        val content = content(e)
        return dto(e, sectionDtos(content), content.questions.size, e.authorId?.let { people.staff(listOf(it))[it]?.fullName })
    }

    @Transactional
    fun create(w: ExamWriteDto): ExamDto {
        validate(w)
        val branch = resolveBranch(w)
        if (access.isTeacher() && !access.seesSubject(w.subjectId)) throw DomainException("subject-not-taught", "You can build exams only for subjects you teach")
        if (!access.isTeacher() && !access.officeSees(branch, w.subjectId)) throw DomainException("out-of-scope", "This subject or branch is outside your scope")
        val e = Exam(branch, w.subjectId, w.gradeNodeId, w.academicYearId, w.title, w.instructions, w.durationMin, w.mode, w.lang, access.staffId(), random.nextLong())
        apply(e, w)
        exams.save(e)
        audit.record("exam.create", "Exam", e.id)
        return get(e.id)
    }

    @Transactional
    fun update(id: UUID, w: ExamWriteDto, ifMatch: String?): ExamDto {
        val e = loadVisible(id)
        requireEditable(e)
        Versioning.check(e, ifMatch)
        validate(w)
        if (w.subjectId != e.subjectId && examQuestions.findAllByExamIdAndDeletedAtIsNullOrderByOrdinal(e.id).isNotEmpty()) {
            throw ConflictException("exam-has-questions", "Remove the questions before changing the subject")
        }
        e.subjectId = w.subjectId; e.gradeNodeId = w.gradeNodeId; e.academicYearId = w.academicYearId; e.title = w.title; e.instructions = w.instructions
        e.durationMin = w.durationMin; e.mode = w.mode; e.lang = w.lang
        apply(e, w)
        e.onUpdate()
        exams.save(e)
        audit.record("exam.update", "Exam", e.id)
        return get(e.id)
    }

    /** Replaces sections and questions in one step (the builder saves the whole structure). */
    @Transactional
    fun saveStructure(id: UUID, s: ExamStructureDto, ifMatch: String?): ExamDto {
        val e = loadVisible(id)
        requireEditable(e)
        Versioning.check(e, ifMatch)
        writeStructure(e, s)
        e.onUpdate()
        exams.save(e)
        audit.record("exam.structure", "Exam", e.id, after = mapOf("sections" to s.sections.size, "questions" to s.sections.sumOf { it.questions.size }))
        return get(e.id)
    }

    /**
     * Draws approved questions of the exam's subject per blueprint rule (R12.1), deterministically from the seed, one
     * section per question type in the order the rules name them. Replaces the current structure.
     */
    @Transactional
    fun generateFromBlueprint(id: UUID, b: BlueprintDto, ifMatch: String?): ExamDto {
        val e = loadVisible(id)
        requireEditable(e)
        Versioning.check(e, ifMatch)
        if (b.rules.isEmpty() || b.rules.size > 50) throw DomainException("invalid-blueprint", "A blueprint has 1 to 50 rules")
        b.rules.forEach { r ->
            if (r.count !in 1..100) throw DomainException("invalid-blueprint", "Each rule draws 1 to 100 questions")
            if (r.difficulty != null && r.difficulty !in 1..5) throw DomainException("invalid-blueprint", "Difficulty is 1 to 5")
        }
        val poolQuestions = pools.forBlueprint(b.rules.mapNotNull { it.poolId }.toSet(), e.subjectId)
        val seed = b.seed ?: random.nextLong()
        val rng = SplitMix64(seed)
        val pool = questions.findAllById(
            jdbc.queryForList(
                "select id from assessment.question where deleted_at is null and status = 'APPROVED' and subject_id = ? order by id",
                UUID::class.java, e.subjectId,
            ).filterNotNull(),
        ).filter { it.gradeNodeId == null || it.gradeNodeId == e.gradeNodeId }.sortedBy { it.id }
        val taken = HashSet<UUID>()
        val shortages = ArrayList<Map<String, Any?>>()
        val drawn = b.rules.mapIndexed { i, r ->
            val candidates = pool.filter { q ->
                q.id !in taken && (r.unitId == null || q.unitId == r.unitId) && (r.lessonId == null || q.lessonId == r.lessonId) &&
                    (r.difficulty == null || q.difficulty == r.difficulty) && (r.type == null || q.type == r.type) &&
                    (r.poolId == null || q.id in poolQuestions.getValue(r.poolId))
            }
            if (candidates.size < r.count) shortages += mapOf("rule" to i, "required" to r.count, "available" to candidates.size)
            val picked = rng.shuffled(candidates).take(r.count)
            taken += picked.map { it.id }
            r to picked
        }
        if (shortages.isNotEmpty()) throw DomainException("blueprint-short", "Not enough approved questions for some rules", mapOf("rules" to shortages))
        val byType = LinkedHashMap<QuestionType, MutableList<ExamQuestionWriteDto>>()
        drawn.forEach { (rule, picked) ->
            picked.forEach { q -> byType.getOrPut(q.type) { ArrayList() } += ExamQuestionWriteDto(q.id, marks = rule.marks) }
        }
        val structure = ExamStructureDto(byType.map { (type, qs) -> SectionWriteDto(sectionTitle(type), questions = qs) })
        writeStructure(e, structure)
        e.blueprint = mapOf("seed" to seed, "rules" to b.rules.map { r ->
            mapOf("unitId" to r.unitId?.toString(), "lessonId" to r.lessonId?.toString(), "difficulty" to r.difficulty, "type" to r.type?.name, "count" to r.count, "marks" to r.marks, "poolId" to r.poolId?.toString())
        })
        e.onUpdate()
        exams.save(e)
        audit.record("exam.blueprint", "Exam", e.id, after = mapOf("seed" to seed, "rules" to b.rules.size))
        return get(e.id)
    }

    /**
     * SUBMIT (author, DRAFT → SUBMITTED), APPROVE or RETURN (`exams:exam:approve`, someone other than the author,
     * SUBMITTED → APPROVED / DRAFT), ARCHIVE (APPROVED → ARCHIVED). Approval freezes the variants (R12.4).
     */
    @Transactional
    fun review(id: UUID, r: ExamReviewDto, ifMatch: String?): ExamDto {
        val e = loadVisible(id)
        Versioning.check(e, ifMatch)
        val me = access.userId()
        when (r.action) {
            "SUBMIT" -> {
                requireEditable(e)
                val content = content(e)
                if (content.questions.isEmpty()) throw DomainException("exam-empty", "Add questions before submitting")
                content.questions.forEach { eq ->
                    val q = questions.findById(content.versions.getValue(eq.questionVersionId).questionId).orElse(null)
                    if (q?.unapprovedAi == true) throw ConflictException("ai-question-not-approved", "A question written by AI is still waiting for approval", mapOf("examQuestionId" to eq.id))
                    if (q == null || q.isDeleted || q.status == QuestionStatus.RETIRED) throw ConflictException("question-retired", "A question in this exam was retired or deleted", mapOf("examQuestionId" to eq.id))
                }
                e.status = ExamStatus.SUBMITTED
                e.submittedAt = access.now()
                e.reviewNote = null
            }
            "APPROVE", "RETURN" -> {
                Authz.require("exams:exam:approve")
                if (e.status != ExamStatus.SUBMITTED) throw ConflictException("exam-not-submitted", "Only a submitted exam is reviewed")
                if (e.createdBy == me) throw DomainException("self-approval", "Someone else approves your exam")
                if (r.action == "APPROVE") {
                    freezeVariants(e)
                    e.status = ExamStatus.APPROVED
                    e.approvedBy = me
                    e.approvedAt = access.now()
                    e.reviewNote = r.note
                    outbox.append(ExamApproved(e.tenantId!!, e.id, e.subjectId, e.title, e.authorId))
                } else {
                    if (r.note.isNullOrBlank()) throw DomainException("note-required", "Say what to change")
                    e.status = ExamStatus.DRAFT
                    e.reviewNote = r.note
                }
            }
            "ARCHIVE" -> {
                if (e.status != ExamStatus.APPROVED) throw ConflictException("exam-not-approved", "Only an approved exam is archived")
                if (e.createdBy != me) Authz.require("exams:exam:approve")
                e.status = ExamStatus.ARCHIVED
            }
            else -> throw DomainException("invalid-action", "Action is SUBMIT, APPROVE, RETURN or ARCHIVE")
        }
        e.onUpdate()
        exams.save(e)
        audit.record("exam.${r.action.lowercase()}", "Exam", e.id, after = mapOf("note" to r.note))
        return get(e.id)
    }

    /** A new DRAFT from any visible exam or template (R12.4 templates), with the same question versions and a new seed. */
    @Transactional
    fun copy(id: UUID, c: ExamCopyDto): ExamDto {
        val src = loadVisible(id)
        val content = content(src)
        val branch = if (access.isTeacher()) access.staffBranch() ?: src.branchId else src.branchId
        val draft = Exam(branch, src.subjectId, src.gradeNodeId, src.academicYearId, c.title ?: src.title, src.instructions, src.durationMin, src.mode, src.lang,
            access.staffId(), random.nextLong(), copiedFrom = src.id)
        draft.isTemplate = c.asTemplate
        draft.heldOn = c.heldOn
        draft.termLabel = src.termLabel
        draft.shuffleQuestions = src.shuffleQuestions; draft.shuffleOptions = src.shuffleOptions; draft.variantCount = src.variantCount
        draft.blueprint = src.blueprint
        val e = exams.save(draft)
        val sectionMap = content.sections.associate { s -> s.id to sections.save(ExamSection(e.id, s.title, s.instructions, s.ordinal)).id }
        content.questions.forEach { q -> examQuestions.save(ExamQuestion(e.id, sectionMap.getValue(q.sectionId), q.questionVersionId, q.marks, q.ordinal, q.answerLines)) }
        e.totalMarks = content.questions.fold(BigDecimal.ZERO) { a, q -> a + q.marks }
        exams.save(e)
        audit.record("exam.copy", "Exam", e.id, after = mapOf("from" to src.id))
        return get(e.id)
    }

    @Transactional
    fun delete(id: UUID) {
        val e = loadVisible(id)
        requireEditable(e)
        e.softDelete()
        exams.save(e)
        audit.record("exam.delete", "Exam", e.id)
    }

    /** Frozen variants of an approved exam, or a preview built from the current structure. */
    @Transactional(readOnly = true)
    fun variants(id: UUID): List<VariantDto> {
        val e = loadVisible(id)
        val stored = variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(e.id)
        if (stored.isNotEmpty()) return stored.map { VariantDto(it.label, it.seed, it.questions, it.answerKey, true) }
        return generate(content(e)).map { VariantDto(it.label, it.seed, it.questions, it.key, false) }
    }

    internal fun loadVisible(id: UUID): Exam {
        val e = exams.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Exam", id)
        if (e.createdBy == access.userId()) return e
        val visible = when (access.scope()) {
            is AccessScope.Assignments -> e.status == ExamStatus.APPROVED && e.branchId == access.staffBranch() && access.seesSubject(e.subjectId)
            else -> access.officeSees(e.branchId, e.subjectId)
        }
        if (!visible) throw NotFoundException("Exam", id)
        return e
    }

    internal fun content(e: Exam): ExamContent {
        val secs = sections.findAllByExamIdAndDeletedAtIsNullOrderByOrdinal(e.id)
        val order = secs.withIndex().associate { it.value.id to it.index }
        val qs = examQuestions.findAllByExamIdAndDeletedAtIsNullOrderByOrdinal(e.id).sortedWith(compareBy({ order[it.sectionId] ?: Int.MAX_VALUE }, { it.ordinal }))
        return ExamContent(e, secs, qs, questionService.versionsById(qs.map { it.questionVersionId }.toSet()))
    }

    /** May the caller print this exam (R13, "X(approved)" for teachers)? */
    internal fun canPrint(e: Exam): Boolean {
        if (!Authz.has("exams:exam:print") || e.status == ExamStatus.ARCHIVED) return false
        return e.status == ExamStatus.APPROVED || (!access.isTeacher() && access.officeSees(e.branchId, e.subjectId))
    }

    internal fun generate(content: ExamContent): List<GeneratedVariant> =
        Variants.generate(content.exam.seed, content.exam.variantCount, variantInput(content), content.exam.shuffleQuestions, content.exam.shuffleOptions)

    internal fun storedOrGenerated(content: ExamContent): List<GeneratedVariant> {
        val stored = variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(content.exam.id)
        return if (stored.isNotEmpty()) stored.map { GeneratedVariant(it.label, it.seed, it.questions, it.answerKey) } else generate(content)
    }

    private fun variantInput(content: ExamContent): List<VariantInput> = content.questions.map { eq ->
        val v = content.versions.getValue(eq.questionVersionId)
        val spec = v.answerSpec.orEmpty()
        val items = when (v.type) {
            QuestionType.MATCHING -> (spec["pairs"] as? List<*>)?.size ?: 0
            QuestionType.ORDERING -> (spec["items"] as? List<*>)?.size ?: 0
            else -> 0
        }
        val answer = when (v.type) {
            QuestionType.TRUE_FALSE -> mapOf("value" to spec["value"])
            QuestionType.NUMERIC -> mapOf("value" to spec["value"], "tolerance" to (spec["tolerance"] ?: 0), "unit" to spec["unit"])
            QuestionType.FILL_BLANK -> mapOf("blanks" to spec["blanks"])
            QuestionType.SHORT_ANSWER -> mapOf("accepted" to (spec["accepted"] ?: emptyList<String>()))
            QuestionType.ESSAY -> v.rubric?.let { mapOf("rubric" to it) }
            else -> null
        }
        VariantInput(
            eq.id, eq.sectionId, v.type, eq.marks, v.options.size,
            v.options.indices.filter { v.options[it].fixed }.toSet(), v.options.indices.filter { v.options[it].correct }.toSet(), items, answer,
        )
    }

    private fun freezeVariants(e: Exam) {
        variants.findAllByExamIdAndDeletedAtIsNullOrderByLabel(e.id).forEach { it.softDelete(); variants.save(it) }
        generate(content(e)).forEach { g -> variants.save(ExamVariant(e.id, g.label, g.seed, g.questions, g.key)) }
    }

    private fun writeStructure(e: Exam, s: ExamStructureDto) {
        if (s.sections.size > 20) throw DomainException("invalid-structure", "At most 20 sections")
        val all = s.sections.flatMap { it.questions }
        if (all.size > 200) throw DomainException("invalid-structure", "At most 200 questions")
        if (all.map { it.questionId }.toSet().size != all.size) throw DomainException("duplicate-question", "A question appears twice")
        val resolved = all.associate { w ->
            val q = questionService.loadVisible(w.questionId)
            if (q.unapprovedAi) throw DomainException("ai-question-not-approved", "A question written by AI must be approved before it is used", mapOf("questionId" to q.id))
            if (q.status == QuestionStatus.RETIRED) throw DomainException("question-retired", "A retired question cannot be added", mapOf("questionId" to q.id))
            if (q.subjectId != e.subjectId) throw DomainException("question-wrong-subject", "A question belongs to another subject", mapOf("questionId" to q.id))
            val version = w.questionVersionId?.let { vid -> questionService.versionsById(listOf(vid))[vid]?.takeIf { it.questionId == q.id } ?: throw DomainException("invalid-structure", "Unknown question version") }
                ?: currentVersion(q)
            w.marks?.let { if (it.signum() <= 0 || it > BigDecimal(1000)) throw DomainException("invalid-structure", "Marks must be positive") }
            w.answerLines?.let { if (it !in 0..60) throw DomainException("invalid-structure", "Answer lines are 0 to 60") }
            w.questionId to version
        }
        s.sections.forEach { sec ->
            if (sec.title.ar.isBlank()) throw DomainException("invalid-structure", "Each section needs a title")
            RichDocs.validate(sec.instructions)
        }
        sections.findAllByExamIdAndDeletedAtIsNullOrderByOrdinal(e.id).forEach { it.softDelete(); sections.save(it) }
        examQuestions.findAllByExamIdAndDeletedAtIsNullOrderByOrdinal(e.id).forEach { it.softDelete(); examQuestions.save(it) }
        var total = BigDecimal.ZERO
        s.sections.forEachIndexed { i, sec ->
            val section = sections.save(ExamSection(e.id, sec.title, sec.instructions, i + 1))
            sec.questions.forEachIndexed { j, w ->
                val v = resolved.getValue(w.questionId)
                val marks = w.marks ?: v.defaultMarks
                total += marks
                examQuestions.save(ExamQuestion(e.id, section.id, v.id, marks, j + 1, w.answerLines))
            }
        }
        e.totalMarks = total
    }

    private fun currentVersion(q: Question): QuestionVersion =
        questionVersions.findByQuestionIdAndNumber(q.id, q.currentVersion) ?: throw NotFoundException("QuestionVersion", q.id)

    private fun sectionDtos(c: ExamContent): List<SectionDto> {
        val latest = questions.findAllByIdInAndDeletedAtIsNull(c.versions.values.map { it.questionId }.toSet()).associateBy { it.id }
        val bySection = c.questions.groupBy { it.sectionId }
        return c.sections.map { s ->
            SectionDto(s.id, s.title, s.instructions, s.ordinal, bySection[s.id].orEmpty().map { eq ->
                val v = c.versions.getValue(eq.questionVersionId)
                val q = latest[v.questionId]
                ExamQuestionDto(
                    eq.id, v.questionId, v.id, v.number, q?.currentVersion ?: v.number, v.type, eq.marks, eq.ordinal, eq.answerLines,
                    q?.difficulty ?: 0, q?.unitId, v.stem, v.options.map { OptionDto(it.body, it.correct, it.fixed) }, v.answerSpec, v.rubric,
                )
            })
        }
    }

    private fun canEdit(e: Exam): Boolean = e.status == ExamStatus.DRAFT &&
        (e.createdBy == access.userId() || (!access.isTeacher() && Authz.has("exams:exam:update") && access.officeSees(e.branchId, e.subjectId)))

    private fun requireEditable(e: Exam) {
        if (e.status != ExamStatus.DRAFT) throw ConflictException("exam-not-draft", "Only a draft exam can be changed")
        if (!canEdit(e)) throw DomainException("exam-read-only", "Only the author or the department can change this exam")
    }

    private fun validate(w: ExamWriteDto) {
        if (w.title.ar.isBlank()) throw DomainException("invalid-exam", "The exam needs a title", mapOf("field" to "title"))
        if (w.durationMin !in 1..600) throw DomainException("invalid-exam", "Duration is 1 to 600 minutes", mapOf("field" to "durationMin"))
        if (w.variantCount !in 1..Variants.LABELS.size) throw DomainException("invalid-exam", "1 to 6 variants", mapOf("field" to "variantCount"))
        if (w.lang !in setOf("ar", "en")) throw DomainException("invalid-exam", "Language is ar or en", mapOf("field" to "lang"))
        RichDocs.validate(w.instructions)
        academic.subject(w.subjectId) ?: throw DomainException("invalid-exam", "Unknown subject", mapOf("field" to "subjectId"))
        academic.gradeNode(w.gradeNodeId) ?: throw DomainException("invalid-exam", "Unknown grade", mapOf("field" to "gradeNodeId"))
        w.academicYearId?.let { academic.year(it) ?: throw DomainException("invalid-exam", "Unknown academic year", mapOf("field" to "academicYearId")) }
    }

    private fun resolveBranch(w: ExamWriteDto): UUID {
        if (access.isTeacher()) return access.staffBranch() ?: throw DomainException("no-branch", "Your staff record has no branch")
        w.branchId?.let { b -> if (b !in tenancy.branchIds()) throw DomainException("invalid-exam", "Unknown branch", mapOf("field" to "branchId")); return b }
        return academic.gradeNode(w.gradeNodeId)?.branchId ?: throw DomainException("invalid-exam", "Choose a branch", mapOf("field" to "branchId"))
    }

    private fun apply(e: Exam, w: ExamWriteDto) {
        e.heldOn = w.heldOn; e.termLabel = w.termLabel; e.shuffleQuestions = w.shuffleQuestions; e.shuffleOptions = w.shuffleOptions
        e.variantCount = w.variantCount; e.isTemplate = w.isTemplate
    }

    private fun dto(e: Exam, secs: List<SectionDto>?, count: Int, author: LocalizedText?) = ExamDto(
        e.id, e.title, e.subjectId, e.gradeNodeId, e.branchId, e.academicYearId, e.instructions, e.durationMin, e.totalMarks, count, e.mode, e.lang,
        e.status, e.isTemplate, e.heldOn, e.termLabel, e.shuffleQuestions, e.shuffleOptions, e.variantCount, e.blueprint, e.authorId, author,
        e.submittedAt, e.approvedAt, e.reviewNote, secs, canEdit(e),
        e.status == ExamStatus.SUBMITTED && Authz.has("exams:exam:approve") && e.createdBy != access.userId(), canPrint(e), e.version,
    )

    companion object {
        fun sectionTitle(type: QuestionType): LocalizedText = when (type) {
            QuestionType.SINGLE_CHOICE -> LocalizedText("اختر الإجابة الصحيحة", "Choose the correct answer")
            QuestionType.MULTIPLE_CHOICE -> LocalizedText("اختر كل الإجابات الصحيحة", "Choose all correct answers")
            QuestionType.TRUE_FALSE -> LocalizedText("ضع علامة (✓) أمام العبارة الصحيحة وعلامة (✗) أمام الخاطئة", "Mark each statement true or false")
            QuestionType.FILL_BLANK -> LocalizedText("أكمل الفراغات", "Fill in the blanks")
            QuestionType.MATCHING -> LocalizedText("صل من العمود (أ) ما يناسبه من العمود (ب)", "Match column A with column B")
            QuestionType.ORDERING -> LocalizedText("رتّب ما يلي", "Put in order")
            QuestionType.NUMERIC -> LocalizedText("أوجد ناتج ما يلي", "Calculate")
            QuestionType.SHORT_ANSWER -> LocalizedText("أجب باختصار", "Answer briefly")
            QuestionType.ESSAY -> LocalizedText("أجب عما يلي", "Answer the following")
        }
    }
}
