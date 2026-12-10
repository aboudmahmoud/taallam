package app.taallam.assessment.internal

import app.taallam.academic.AcademicApi
import app.taallam.ai.AiApi
import app.taallam.ai.AiRequest
import app.taallam.curriculum.CurriculumApi
import app.taallam.curriculum.ObjectiveInfo
import app.taallam.curriculum.SyllabusNodeInfo
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import org.slf4j.LoggerFactory
import org.springframework.http.HttpHeaders
import org.springframework.http.ResponseEntity
import org.springframework.stereotype.Service
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.util.UUID

data class AiDraftBody(
    val lessonId: UUID, val objectiveIds: List<UUID> = emptyList(), val types: List<QuestionType> = emptyList(), val difficulty: Int? = null, val count: Int, val language: String = "ar",
)

private data class DraftOption(val text: String, val correct: Boolean)
private data class DraftPair(val left: String, val right: String)

private data class Draft(
    val type: QuestionType, val difficulty: Int, val bloomLevel: BloomLevel, val objectiveCode: String, val stem: String, val options: List<DraftOption>, val trueFalseAnswer: Boolean, val numericAnswer: Double,
    val acceptedAnswers: List<String>, val blanks: List<List<String>>, val pairs: List<DraftPair>, val orderedItems: List<String>,
)

private data class Drafts(val questions: List<Draft>)

/**
 * R11.5 / C6: the model writes question drafts for one lesson. It is told the subject, grade, lesson and objectives and
 * nothing else: nobody's name, no marks, no school. What comes back is stored as DRAFT with source AI, and a person has
 * to approve it before an exam accepts it.
 */
@Service
class AiQuestionDrafts(
    private val ai: AiApi, private val questions: QuestionService, private val access: AssessmentAccess, private val curriculum: CurriculumApi, private val academic: AcademicApi,
    private val jobs: JobService, private val tx: TenantTransactions, private val json: JsonMapper,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    private data class Material(val lesson: SyllabusNodeInfo, val unit: LocalizedText?, val subject: LocalizedText, val grade: LocalizedText?, val objectives: List<ObjectiveInfo>)

    fun start(b: AiDraftBody): JobView {
        if (b.count !in 1..20) throw DomainException("invalid-count", "Ask for 1 to 20 questions")
        if (b.difficulty != null && b.difficulty !in 1..5) throw DomainException("invalid-difficulty", "Difficulty is 1 to 5")
        if (b.language !in setOf("ar", "en")) throw DomainException("invalid-language", "Language is ar or en")
        val material = tx.newTransaction {
            val lesson = curriculum.lessons(listOf(b.lessonId))[b.lessonId] ?: throw NotFoundException("Lesson", b.lessonId)
            if (!access.seesSubject(lesson.subjectId)) throw NotFoundException("Lesson", b.lessonId)
            ai.requireAvailable()
            val all = curriculum.objectivesOfLesson(b.lessonId)
            b.objectiveIds.firstOrNull { id -> all.none { it.id == id } }?.let { throw NotFoundException("Objective", it) }
            Material(
                lesson, curriculum.units(listOf(lesson.unitId))[lesson.unitId]?.title, academic.subject(lesson.subjectId)?.name ?: throw NotFoundException("Subject", lesson.subjectId),
                academic.gradeNode(lesson.gradeNodeId)?.name, all.filter { b.objectiveIds.isEmpty() || it.id in b.objectiveIds },
            )
        }
        val types = b.types.distinct().ifEmpty { listOf(QuestionType.SINGLE_CHOICE, QuestionType.TRUE_FALSE, QuestionType.SHORT_ANSWER) }
        return jobs.start("AI_QUESTION_DRAFTS") { progress ->
            progress.update(10)
            val answer = ai.generate(AiRequest("QUESTION_DRAFTS", INSTRUCTIONS, prompt(b, material, types), schema(types, material.objectives)))
            progress.update(80)
            val drafts = json.readValue<Drafts>(answer.json).questions.take(b.count)
            val ids = drafts.mapNotNull { d ->
                // A draft that breaks the question rules (say, two right answers in a single choice) is dropped, not repaired.
                runCatching { tx.newTransaction { questions.create(write(d, b, material), QuestionSource.AI).id } }
                    .onFailure { log.info("An AI draft was not usable: {}", it.message) }.getOrNull()
            }
            if (ids.isEmpty()) throw DomainException("ai-no-usable-questions", "The AI service returned no usable question. Try again")
            JobOutcome(null, mapOf("questionIds" to ids, "created" to ids.size, "dropped" to drafts.size - ids.size))
        }
    }

    private fun prompt(b: AiDraftBody, m: Material, types: List<QuestionType>): String {
        fun pick(t: LocalizedText) = if (b.language == "en") t.en ?: t.ar else t.ar
        return buildString {
            appendLine("Write ${b.count} questions in ${if (b.language == "ar") "Arabic" else "English"}.")
            appendLine("Subject: ${pick(m.subject)}")
            m.grade?.let { appendLine("Grade: ${pick(it)}") }
            m.unit?.let { appendLine("Unit: ${pick(it)}") }
            appendLine("Lesson: ${pick(m.lesson.title)}")
            if (m.objectives.isNotEmpty()) {
                appendLine("Learning objectives:")
                m.objectives.forEach { appendLine("- ${it.code}: ${pick(it.text)}") }
            }
            appendLine("Question types to use: ${types.joinToString()}")
            append(b.difficulty?.let { "Difficulty: $it of 5 for every question." } ?: "Difficulty: a mix, from 2 to 4 of 5.")
        }
    }

    /** `$…$` in generated text is an equation. */
    private fun doc(text: String): Map<String, Any?> {
        val parts = text.trim().split('$')
        val nodes = if (parts.size % 2 == 0) listOf(mapOf("type" to "text", "text" to text.trim())) else parts.mapIndexedNotNull { i, p ->
            if (p.isEmpty()) null else if (i % 2 == 1) mapOf("type" to "mathInline", "attrs" to mapOf("latex" to p.trim())) else mapOf("type" to "text", "text" to p)
        }
        return mapOf("type" to "doc", "content" to listOf(mapOf("type" to "paragraph", "content" to nodes)))
    }

    private fun write(d: Draft, b: AiDraftBody, m: Material): QuestionWriteDto = QuestionWriteDto(
        subjectId = m.lesson.subjectId, gradeNodeId = m.lesson.gradeNodeId, unitId = m.lesson.unitId, lessonId = m.lesson.id,
        objectiveId = m.objectives.firstOrNull { it.code == d.objectiveCode }?.id, type = d.type, difficulty = b.difficulty ?: d.difficulty.coerceIn(1, 5), bloomLevel = d.bloomLevel, lang = b.language, stem = doc(d.stem),
        options = if (d.type == QuestionType.SINGLE_CHOICE || d.type == QuestionType.MULTIPLE_CHOICE) d.options.map { OptionDto(doc(it.text), it.correct) } else emptyList(),
        answerSpec = when (d.type) {
            QuestionType.TRUE_FALSE -> mapOf("value" to d.trueFalseAnswer)
            QuestionType.NUMERIC -> mapOf("value" to d.numericAnswer)
            QuestionType.SHORT_ANSWER -> mapOf("accepted" to d.acceptedAnswers)
            QuestionType.FILL_BLANK -> mapOf("blanks" to d.blanks)
            QuestionType.MATCHING -> mapOf("pairs" to d.pairs.map { mapOf("left" to it.left, "right" to it.right) })
            QuestionType.ORDERING -> mapOf("items" to d.orderedItems)
            else -> null
        },
    )

    private fun schema(types: List<QuestionType>, objectives: List<ObjectiveInfo>): Map<String, Any> {
        fun obj(vararg p: Pair<String, Any>): Map<String, Any> = mapOf("type" to "object", "properties" to mapOf(*p), "required" to p.map { it.first }, "additionalProperties" to false)
        fun list(item: Any, description: String? = null): Map<String, Any> = buildMap { put("type", "array"); put("items", item); description?.let { put("description", it) } }
        fun str(description: String? = null): Map<String, Any> = buildMap { put("type", "string"); description?.let { put("description", it) } }
        val question = obj(
            "type" to mapOf("type" to "string", "enum" to types.map { it.name }),
            "difficulty" to mapOf("type" to "integer", "enum" to listOf(1, 2, 3, 4, 5)),
            "bloomLevel" to mapOf("type" to "string", "enum" to BloomLevel.entries.map { it.name }),
            "objectiveCode" to mapOf("type" to "string", "enum" to objectives.map { it.code }.distinct() + ""),
            "stem" to str("The question text"),
            "options" to list(obj("text" to str(), "correct" to mapOf("type" to "boolean")), "Choice questions: 4 options. Other types: empty"),
            "trueFalseAnswer" to mapOf("type" to "boolean", "description" to "TRUE_FALSE only, else false"),
            "numericAnswer" to mapOf("type" to "number", "description" to "NUMERIC only, else 0"),
            "acceptedAnswers" to list(str(), "SHORT_ANSWER: every wording to accept. Other types: empty"),
            "blanks" to list(list(str()), "FILL_BLANK: for each blank in order, the accepted answers. Other types: empty"),
            "pairs" to list(obj("left" to str(), "right" to str()), "MATCHING: 3 to 6 pairs. Other types: empty"),
            "orderedItems" to list(str(), "ORDERING: 3 to 6 items in the right order. Other types: empty"),
        )
        return obj("questions" to list(question))
    }

    private companion object {
        val INSTRUCTIONS = """
            You write exam questions for school teachers in Egypt. A teacher reviews every question before students see it.
            Keep to the lesson and objectives given and to what students of that grade have learned. Each question must have one defensible answer, checked by working it out, and must not depend on a picture or on another question.
            Make wrong options plausible mistakes of similar length, and vary which position is correct. Do not write "all of the above".
            In FILL_BLANK, mark each blank in the text with ____. Write formulas in LaTeX between dollar signs, such as ${'$'}x^2${'$'}. Use Western digits.
            Do not name real people other than figures the subject is about.
        """.trimIndent()
    }
}

@RestController
@RequestMapping("/api/v1/questions")
@RequiresFeature("ai")
class AiDraftController(private val drafts: AiQuestionDrafts) {
    @PostMapping("/ai-drafts")
    @RequiresPermission("questions:question:ai-generate")
    fun generate(@RequestBody b: AiDraftBody): ResponseEntity<JobView> = drafts.start(b).let { ResponseEntity.accepted().header(HttpHeaders.LOCATION, "/api/v1/jobs/${it.id}").body(it) }
}
