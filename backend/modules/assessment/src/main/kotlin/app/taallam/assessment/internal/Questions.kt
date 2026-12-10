package app.taallam.assessment.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.kernel.RichDocs
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.security.Authz
import app.taallam.platform.search.SearchText
import app.taallam.platform.web.Page
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.math.BigDecimal
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

// ───────────────────────── access ─────────────────────────

/** Who the caller is for question bank and exam rules (docs/02-permission-matrix.md, M11–M13). */
@Component
class AssessmentAccess(
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val tenancy: TenancyApi,
    private val clock: Clock,
) {
    fun scope(): AccessScope = TaallamContext.require().scope
    fun userId(): UUID = TaallamContext.require().requireUser()

    /** The caller's staff record id, if they are staff. */
    fun staffId(): UUID? = when (val s = scope()) {
        is AccessScope.Assignments -> s.teacherId
        else -> people.staffByUser(userId())?.id
    }

    /** Subjects a teacher teaches today, with the branches of those classes; null for office scopes (no subject limit by assignment). */
    fun teacherSubjects(): Set<UUID>? = when (val s = scope()) {
        is AccessScope.Assignments -> curriculum.activeAssignments(today(), s.teacherId).map { it.subjectId }.toSet()
        else -> null
    }

    /** Branch of the calling staff member (where a teacher's exams belong). */
    fun staffBranch(): UUID? = staffId()?.let { people.staff(listOf(it))[it]?.branchId }

    /** May the caller see bank questions of [subjectId] beyond their own? */
    fun seesSubject(subjectId: UUID): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches -> true
        is AccessScope.Department -> subjectId in s.subjectIds
        is AccessScope.Assignments -> subjectId in teacherSubjects().orEmpty()
        else -> false
    }

    /** Office scopes: may they see exams of [branchId] and [subjectId]? */
    fun officeSees(branchId: UUID, subjectId: UUID): Boolean = when (val s = scope()) {
        AccessScope.Tenant, AccessScope.Platform -> true
        is AccessScope.Branches -> branchId in s.branchIds
        is AccessScope.Department -> branchId in s.branchIds && subjectId in s.subjectIds
        else -> false
    }

    fun isTeacher(): Boolean = scope() is AccessScope.Assignments

    fun zone(): ZoneId {
        val tz = TaallamContext.tenantIdOrNull()?.let { tenancy.tenantInfo(it)?.settings?.timeZone } ?: "Africa/Cairo"
        return runCatching { ZoneId.of(tz) }.getOrDefault(ZoneId.of("Africa/Cairo"))
    }

    fun now(): Instant = clock.instant()
    fun today(): LocalDate = LocalDate.ofInstant(clock.instant(), zone())
}

// ───────────────────────── DTOs ─────────────────────────

data class OptionDto(val body: Map<String, Any?>, val correct: Boolean = false, val fixed: Boolean = false)

data class QuestionWriteDto(
    val subjectId: UUID,
    val gradeNodeId: UUID? = null,
    val unitId: UUID? = null,
    val lessonId: UUID? = null,
    val objectiveId: UUID? = null,
    val type: QuestionType,
    val difficulty: Int = 3,
    val bloomLevel: BloomLevel? = null,
    val defaultMarks: BigDecimal = BigDecimal.ONE,
    val lang: String = "ar",
    val tags: List<String> = emptyList(),
    val stem: Map<String, Any?>,
    val options: List<OptionDto> = emptyList(),
    val answerSpec: Map<String, Any?>? = null,
    val rubric: Map<String, Any?>? = null,
)

data class QuestionDto(
    val id: UUID,
    val subjectId: UUID,
    val gradeNodeId: UUID?,
    val unitId: UUID?,
    val lessonId: UUID?,
    val objectiveId: UUID?,
    val type: QuestionType,
    val difficulty: Int,
    val bloomLevel: BloomLevel?,
    val defaultMarks: BigDecimal,
    val lang: String,
    val tags: List<String>,
    val status: QuestionStatus,
    val source: QuestionSource,
    val versionNumber: Int,
    val versionId: UUID,
    val stem: Map<String, Any?>,
    val options: List<OptionDto>,
    val answerSpec: Map<String, Any?>?,
    val rubric: Map<String, Any?>?,
    val authorId: UUID?,
    val authorName: LocalizedText?,
    val approvedAt: Instant?,
    val canEdit: Boolean,
    val version: Long,
)

data class QuestionReviewDto(val action: String, val note: String? = null)

/** Written by AI and not approved by a person yet: it enters no exam, whoever asks (C6). */
internal val Question.unapprovedAi: Boolean get() = source == QuestionSource.AI && status == QuestionStatus.DRAFT

// ───────────────────────── rules ─────────────────────────

/** Per-type content rules (R11.1). Throws `invalid-question` with the field at fault. */
object QuestionRules {
    private fun bad(field: String, message: String): Nothing = throw DomainException("invalid-question", message, mapOf("field" to field))

    fun validate(w: QuestionWriteDto) {
        if (w.difficulty !in 1..5) bad("difficulty", "Difficulty is 1 to 5")
        if (w.defaultMarks.signum() <= 0 || w.defaultMarks > BigDecimal(1000)) bad("defaultMarks", "Marks must be positive")
        if (w.lang !in setOf("ar", "en")) bad("lang", "Language is ar or en")
        if (w.tags.size > 20 || w.tags.any { it.isBlank() || it.length > 40 }) bad("tags", "At most 20 tags of up to 40 characters")
        RichDocs.validate(w.stem)
        if (RichDocs.plainText(w.stem).isBlank() && RichDocs.fileIds(w.stem).isEmpty() && !hasMath(w.stem)) bad("stem", "The question text is empty")
        w.options.forEach { RichDocs.validate(it.body) }
        val spec = w.answerSpec.orEmpty()
        when (w.type) {
            QuestionType.SINGLE_CHOICE -> {
                if (w.options.size !in 2..6) bad("options", "A single-choice question has 2 to 6 options")
                if (w.options.count { it.correct } != 1) bad("options", "Exactly one option is correct")
            }
            QuestionType.MULTIPLE_CHOICE -> {
                if (w.options.size !in 2..8) bad("options", "A multiple-choice question has 2 to 8 options")
                if (w.options.none { it.correct }) bad("options", "At least one option is correct")
            }
            QuestionType.TRUE_FALSE -> if (spec["value"] !is Boolean) bad("answerSpec.value", "The answer is true or false")
            QuestionType.FILL_BLANK -> {
                val blanks = spec["blanks"] as? List<*>
                if (blanks.isNullOrEmpty() || blanks.size > 20) bad("answerSpec.blanks", "List 1 to 20 blanks")
                if (blanks.any { b -> (b as? List<*>)?.let { l -> l.isEmpty() || l.any { it !is String || it.isBlank() } } != false }) bad("answerSpec.blanks", "Each blank needs at least one accepted answer")
            }
            QuestionType.MATCHING -> {
                val pairs = spec["pairs"] as? List<*>
                if (pairs == null || pairs.size !in 2..10) bad("answerSpec.pairs", "Matching has 2 to 10 pairs")
                if (pairs.any { p -> (p as? Map<*, *>)?.let { (it["left"] as? String).isNullOrBlank() || (it["right"] as? String).isNullOrBlank() } != false }) bad("answerSpec.pairs", "Each pair needs a left and a right text")
            }
            QuestionType.ORDERING -> {
                val items = spec["items"] as? List<*>
                if (items == null || items.size !in 2..10 || items.any { it !is String || it.isBlank() }) bad("answerSpec.items", "Ordering has 2 to 10 items in the right order")
            }
            QuestionType.NUMERIC -> {
                if (spec["value"] !is Number) bad("answerSpec.value", "The answer is a number")
                val tol = spec["tolerance"]
                if (tol != null && (tol !is Number || tol.toDouble() < 0)) bad("answerSpec.tolerance", "Tolerance is zero or positive")
            }
            QuestionType.SHORT_ANSWER -> {
                val accepted = spec["accepted"] as? List<*>
                if (accepted != null && accepted.any { it !is String || it.isBlank() }) bad("answerSpec.accepted", "Accepted answers are text")
            }
            QuestionType.ESSAY -> Unit
        }
        if (w.type !in setOf(QuestionType.SINGLE_CHOICE, QuestionType.MULTIPLE_CHOICE) && w.options.isNotEmpty()) bad("options", "Only choice questions have options")
        w.rubric?.let { r ->
            val criteria = r["criteria"] as? List<*> ?: bad("rubric.criteria", "A rubric lists criteria")
            if (criteria.isEmpty() || criteria.size > 12) bad("rubric.criteria", "A rubric has 1 to 12 criteria")
            var sum = BigDecimal.ZERO
            criteria.forEach { c ->
                val m = c as? Map<*, *> ?: bad("rubric.criteria", "Each criterion is an object")
                if ((m["title"] as? String).isNullOrBlank()) bad("rubric.criteria", "Each criterion has a title")
                val marks = (m["marks"] as? Number)?.let { BigDecimal(it.toString()) } ?: bad("rubric.criteria", "Each criterion has marks")
                if (marks.signum() <= 0) bad("rubric.criteria", "Criterion marks are positive")
                sum += marks
            }
            if (sum.compareTo(w.defaultMarks) != 0) bad("rubric", "The rubric marks add up to the question's marks")
        }
    }

    private fun hasMath(doc: Map<String, Any?>): Boolean {
        fun walk(n: Any?): Boolean {
            val m = n as? Map<*, *> ?: return false
            if (m["type"] == "mathInline" || m["type"] == "mathBlock") return true
            return (m["content"] as? List<*>)?.any(::walk) == true
        }
        return walk(doc)
    }

    /** Text indexed for search: stem, options, answers and tags. */
    fun searchText(w: QuestionWriteDto): String = buildString {
        append(RichDocs.plainText(w.stem))
        w.options.forEach { append(' ').append(RichDocs.plainText(it.body)) }
        w.tags.forEach { append(' ').append(it) }
    }.lowercase().take(8000)
}

// ───────────────────────── service ─────────────────────────

@Service
class QuestionService(
    private val questions: QuestionRepository,
    private val versions: QuestionVersionRepository,
    private val examQuestions: ExamQuestionRepository,
    private val access: AssessmentAccess,
    private val academic: AcademicApi,
    private val curriculum: CurriculumApi,
    private val people: PeopleApi,
    private val audit: AuditTrail,
    private val jdbc: JdbcTemplate,
) {
    @Transactional(readOnly = true)
    fun list(
        subjectId: UUID?, unitId: UUID?, lessonId: UUID?, type: QuestionType?, difficulty: Int?, status: QuestionStatus?,
        q: String?, mine: Boolean, cursor: String?, limit: Int?,
    ): Page<QuestionDto> {
        val size = (limit ?: 50).coerceIn(1, 200)
        val where = StringBuilder("deleted_at is null")
        val args = ArrayList<Any>()
        subjectId?.let { where.append(" and subject_id = ?"); args += it }
        unitId?.let { where.append(" and unit_id = ?"); args += it }
        lessonId?.let { where.append(" and lesson_id = ?"); args += it }
        type?.let { where.append(" and type = ?"); args += it.name }
        difficulty?.let { where.append(" and difficulty = ?"); args += it }
        status?.let { where.append(" and status = ?"); args += it.name }
        q?.let(SearchText::normalize)?.takeIf { it.isNotEmpty() }?.let { where.append(" and platform.search_text(search_text) like ?"); args += "%$it%" }
        cursor?.let { where.append(" and id > ?"); args += UUID.fromString(it) }
        val me = access.userId()
        when (val s = access.scope()) {
            AccessScope.Tenant, AccessScope.Platform, is AccessScope.Branches -> if (mine) { where.append(" and created_by = ?"); args += me }
            is AccessScope.Department -> {
                if (mine) { where.append(" and created_by = ?"); args += me }
                else {
                    if (s.subjectIds.isEmpty()) return Page(emptyList(), null)
                    where.append(" and (created_by = ? or subject_id in (${s.subjectIds.joinToString(",") { "?" }}))"); args += me; args.addAll(s.subjectIds)
                }
            }
            is AccessScope.Assignments -> {
                val subjects = access.teacherSubjects().orEmpty()
                if (mine || subjects.isEmpty()) { where.append(" and created_by = ?"); args += me }
                else {
                    where.append(" and (created_by = ? or (status = 'APPROVED' and subject_id in (${subjects.joinToString(",") { "?" }})))"); args += me; args.addAll(subjects)
                }
            }
            else -> return Page(emptyList(), null)
        }
        args += size + 1
        val ids = jdbc.queryForList("select id from assessment.question where $where order by id limit ?", UUID::class.java, *args.toTypedArray()).filterNotNull()
        val page = ids.take(size)
        val byId = questions.findAllById(page).associateBy { it.id }
        val items = dtos(page.mapNotNull { byId[it] })
        return Page(items, if (ids.size > size) page.last().toString() else null)
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): QuestionDto = dtos(listOf(loadVisible(id))).single()

    @Transactional(readOnly = true)
    fun history(id: UUID): List<QuestionDto> {
        val q = loadVisible(id)
        return versions.findAllByQuestionIdOrderByNumber(q.id).map { dto(q, it, null) }
    }

    @Transactional
    fun create(w: QuestionWriteDto, source: QuestionSource = QuestionSource.MANUAL): QuestionDto {
        QuestionRules.validate(w)
        checkPlacement(w)
        if (!Authz.has("questions:question:approve") && !access.seesSubject(w.subjectId)) throw DomainException("subject-not-taught", "You can add questions only for subjects you teach")
        val q = Question(
            w.subjectId, w.gradeNodeId, w.unitId, w.lessonId, w.objectiveId, w.type, w.difficulty, w.bloomLevel, w.defaultMarks, w.lang,
            w.tags.distinct(), access.staffId(), source,
        )
        q.searchText = QuestionRules.searchText(w)
        questions.save(q)
        versions.save(QuestionVersion(q.id, 1, w.type, w.stem, w.options.map { QuestionOption(it.body, it.correct, it.fixed) }, w.answerSpec, w.rubric, w.defaultMarks))
        audit.record("question.create", "Question", q.id)
        return get(q.id)
    }

    /**
     * Saves metadata in place; a change of content (type, stem, options, answer, rubric or marks) becomes a new version.
     * A new version of an approved question goes back to DRAFT for approval; exams keep the version they were built with.
     */
    @Transactional
    fun update(id: UUID, w: QuestionWriteDto, ifMatch: String?): QuestionDto {
        val q = loadVisible(id)
        requireEditable(q)
        Versioning.check(q, ifMatch)
        QuestionRules.validate(w)
        checkPlacement(w)
        val current = versions.findByQuestionIdAndNumber(q.id, q.currentVersion) ?: throw NotFoundException("QuestionVersion", q.id)
        val options = w.options.map { QuestionOption(it.body, it.correct, it.fixed) }
        val contentChanged = current.type != w.type || current.stem != w.stem || current.options != options || current.answerSpec != w.answerSpec ||
            current.rubric != w.rubric || current.defaultMarks.compareTo(w.defaultMarks) != 0
        if (contentChanged) {
            q.currentVersion += 1
            versions.save(QuestionVersion(q.id, q.currentVersion, w.type, w.stem, options, w.answerSpec, w.rubric, w.defaultMarks))
            if (q.status == QuestionStatus.APPROVED) {
                q.status = QuestionStatus.DRAFT
                q.approvedBy = null
                q.approvedAt = null
            }
        }
        q.subjectId = w.subjectId; q.gradeNodeId = w.gradeNodeId; q.unitId = w.unitId; q.lessonId = w.lessonId; q.objectiveId = w.objectiveId
        q.type = w.type; q.difficulty = w.difficulty; q.bloomLevel = w.bloomLevel; q.defaultMarks = w.defaultMarks; q.lang = w.lang; q.tags = w.tags.distinct()
        q.searchText = QuestionRules.searchText(w)
        q.onUpdate()
        questions.save(q)
        audit.record("question.update", "Question", q.id, after = mapOf("newVersion" to contentChanged, "versionNumber" to q.currentVersion))
        return get(q.id)
    }

    /** APPROVE, RETIRE or REINSTATE (R11.3). Approving needs `questions:question:approve` and is never your own question. */
    @Transactional
    fun review(id: UUID, r: QuestionReviewDto, ifMatch: String?): QuestionDto {
        val q = loadVisible(id)
        Versioning.check(q, ifMatch)
        when (r.action) {
            "APPROVE", "REINSTATE" -> {
                Authz.require("questions:question:approve")
                if (q.createdBy == access.userId()) throw DomainException("self-approval", "Someone else approves your questions")
                if (r.action == "APPROVE" && q.status != QuestionStatus.DRAFT) throw ConflictException("question-not-draft", "Only a draft is approved")
                if (r.action == "REINSTATE" && q.status != QuestionStatus.RETIRED) throw ConflictException("question-not-retired", "Only a retired question is reinstated")
                q.status = QuestionStatus.APPROVED
                q.approvedBy = access.userId()
                q.approvedAt = access.now()
            }
            "RETIRE" -> {
                if (q.createdBy != access.userId()) Authz.require("questions:question:approve")
                q.status = QuestionStatus.RETIRED
            }
            else -> throw DomainException("invalid-action", "Action is APPROVE, RETIRE or REINSTATE")
        }
        q.onUpdate()
        questions.save(q)
        audit.record("question.${r.action.lowercase()}", "Question", q.id, after = mapOf("note" to r.note))
        return get(q.id)
    }

    @Transactional
    fun delete(id: UUID) {
        val q = loadVisible(id)
        requireEditable(q)
        Authz.require("questions:question:delete")
        val versionIds = versions.findAllByQuestionIdOrderByNumber(q.id).map { it.id }
        if (examQuestions.existsByQuestionVersionIdInAndDeletedAtIsNull(versionIds)) throw ConflictException("question-in-use", "An exam uses this question; retire it instead")
        q.softDelete()
        questions.save(q)
        audit.record("question.delete", "Question", q.id)
    }

    /** Versions with their questions, for exam building and printing (no visibility check: the exam was already checked). */
    fun versionsById(ids: Collection<UUID>): Map<UUID, QuestionVersion> = versions.findAllById(ids).associateBy { it.id }

    internal fun loadVisible(id: UUID): Question {
        val q = questions.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("Question", id)
        val own = q.createdBy == access.userId()
        val visible = own || when (access.scope()) {
            is AccessScope.Assignments -> q.status == QuestionStatus.APPROVED && access.seesSubject(q.subjectId)
            else -> access.seesSubject(q.subjectId)
        }
        if (!visible) throw NotFoundException("Question", id)
        return q
    }

    private fun canEdit(q: Question): Boolean =
        q.createdBy == access.userId() || (!access.isTeacher() && Authz.has("questions:question:update") && access.seesSubject(q.subjectId))

    private fun requireEditable(q: Question) {
        if (!canEdit(q)) throw DomainException("question-read-only", "Only the author or the department can change this question")
    }

    private fun checkPlacement(w: QuestionWriteDto) {
        academic.subject(w.subjectId) ?: throw DomainException("invalid-question", "Unknown subject", mapOf("field" to "subjectId"))
        w.gradeNodeId?.let { academic.gradeNode(it) ?: throw DomainException("invalid-question", "Unknown grade", mapOf("field" to "gradeNodeId")) }
        w.lessonId?.let { id ->
            val lesson = curriculum.lessons(listOf(id))[id] ?: throw DomainException("invalid-question", "Unknown lesson", mapOf("field" to "lessonId"))
            if (lesson.subjectId != w.subjectId) throw DomainException("invalid-question", "The lesson belongs to another subject", mapOf("field" to "lessonId"))
            if (w.unitId != null && lesson.unitId != w.unitId) throw DomainException("invalid-question", "The lesson belongs to another unit", mapOf("field" to "lessonId"))
        }
        w.unitId?.let { id ->
            val unit = curriculum.units(listOf(id))[id] ?: throw DomainException("invalid-question", "Unknown unit", mapOf("field" to "unitId"))
            if (unit.subjectId != w.subjectId) throw DomainException("invalid-question", "The unit belongs to another subject", mapOf("field" to "unitId"))
        }
    }

    private fun dtos(list: List<Question>): List<QuestionDto> {
        if (list.isEmpty()) return emptyList()
        val current = list.associate { it.id to (versions.findByQuestionIdAndNumber(it.id, it.currentVersion) ?: throw NotFoundException("QuestionVersion", it.id)) }
        val authors = people.staff(list.mapNotNull { it.authorId }.toSet())
        return list.map { q -> dto(q, current.getValue(q.id), authors[q.authorId]?.fullName) }
    }

    private fun dto(q: Question, v: QuestionVersion, authorName: LocalizedText?) = QuestionDto(
        q.id, q.subjectId, q.gradeNodeId, q.unitId, q.lessonId, q.objectiveId, v.type, q.difficulty, q.bloomLevel, v.defaultMarks, q.lang, q.tags,
        q.status, q.source, v.number, v.id, v.stem, v.options.map { OptionDto(it.body, it.correct, it.fixed) }, v.answerSpec, v.rubric,
        q.authorId, authorName, q.approvedAt, canEdit(q), q.version,
    )
}
