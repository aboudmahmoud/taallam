package app.taallam.assessment.internal

import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.JsonMapConverter
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import jakarta.persistence.AttributeConverter
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Converter
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import org.springframework.data.jpa.repository.JpaRepository
import app.taallam.platform.persistence.StringListConverter
import app.taallam.platform.persistence.dbJson
import tools.jackson.module.kotlin.readValue
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

enum class QuestionType { SINGLE_CHOICE, MULTIPLE_CHOICE, TRUE_FALSE, FILL_BLANK, MATCHING, ORDERING, NUMERIC, SHORT_ANSWER, ESSAY }
enum class QuestionStatus { DRAFT, APPROVED, RETIRED }
enum class QuestionSource { MANUAL, IMPORT, AI }
enum class BloomLevel { REMEMBER, UNDERSTAND, APPLY, ANALYZE, EVALUATE, CREATE }
enum class ExamStatus { DRAFT, SUBMITTED, APPROVED, ARCHIVED }
enum class ExamMode { PAPER, ONLINE, BOTH }

/** A choice option: its rich body, whether it is correct, and whether shuffling must leave it in place. */
data class QuestionOption(val body: Map<String, Any?>, val correct: Boolean = false, val fixed: Boolean = false)

@Converter
class OptionListConverter : AttributeConverter<List<QuestionOption>, String> {
    override fun convertToDatabaseColumn(attribute: List<QuestionOption>?): String = dbJson.writeValueAsString(attribute ?: emptyList<QuestionOption>())
    override fun convertToEntityAttribute(dbData: String?): List<QuestionOption> = if (dbData.isNullOrBlank()) emptyList() else dbJson.readValue(dbData)
}

@Converter
class VariantQuestionListConverter : AttributeConverter<List<VariantQuestion>, String> {
    override fun convertToDatabaseColumn(attribute: List<VariantQuestion>?): String = dbJson.writeValueAsString(attribute ?: emptyList<VariantQuestion>())
    override fun convertToEntityAttribute(dbData: String?): List<VariantQuestion> = if (dbData.isNullOrBlank()) emptyList() else dbJson.readValue(dbData)
}

@Converter
class KeyEntryListConverter : AttributeConverter<List<KeyEntry>, String> {
    override fun convertToDatabaseColumn(attribute: List<KeyEntry>?): String = dbJson.writeValueAsString(attribute ?: emptyList<KeyEntry>())
    override fun convertToEntityAttribute(dbData: String?): List<KeyEntry> = if (dbData.isNullOrBlank()) emptyList() else dbJson.readValue(dbData)
}

@Entity
@Table(name = "question", schema = "assessment")
class Question(
    @Column(name = "subject_id", nullable = false) var subjectId: UUID,
    @Column(name = "grade_node_id") var gradeNodeId: UUID?,
    @Column(name = "unit_id") var unitId: UUID?,
    @Column(name = "lesson_id") var lessonId: UUID?,
    @Column(name = "objective_id") var objectiveId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var type: QuestionType,
    @Column(nullable = false) var difficulty: Int,
    @Enumerated(EnumType.STRING) @Column(name = "bloom_level") var bloomLevel: BloomLevel?,
    @Column(name = "default_marks", nullable = false) var defaultMarks: BigDecimal,
    @Column(nullable = false) var lang: String,
    @Convert(converter = StringListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var tags: List<String>,
    @Column(name = "author_id", updatable = false) val authorId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val source: QuestionSource,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: QuestionStatus = QuestionStatus.DRAFT
    @Column(name = "current_version", nullable = false) var currentVersion: Int = 1
    @Column(name = "approved_by") var approvedBy: UUID? = null
    @Column(name = "approved_at") var approvedAt: Instant? = null
    @Column(name = "search_text", nullable = false) var searchText: String = ""
}

/** Immutable: a question's content as one numbered version (the application role cannot update these rows). */
@Entity
@Table(name = "question_version", schema = "assessment")
class QuestionVersion(
    @Column(name = "question_id", nullable = false, updatable = false) val questionId: UUID,
    @Column(nullable = false, updatable = false) val number: Int,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val type: QuestionType,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, updatable = false, columnDefinition = "jsonb")
    val stem: Map<String, Any?>,
    @Convert(converter = OptionListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, updatable = false, columnDefinition = "jsonb")
    val options: List<QuestionOption>,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "answer_spec", updatable = false, columnDefinition = "jsonb")
    val answerSpec: Map<String, Any?>?,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(updatable = false, columnDefinition = "jsonb")
    val rubric: Map<String, Any?>?,
    @Column(name = "default_marks", nullable = false, updatable = false) val defaultMarks: BigDecimal,
) : TenantEntity()

@Entity
@Table(name = "exam", schema = "assessment")
class Exam(
    @Column(name = "branch_id", nullable = false) var branchId: UUID,
    @Column(name = "subject_id", nullable = false) var subjectId: UUID,
    @Column(name = "grade_node_id", nullable = false) var gradeNodeId: UUID,
    @Column(name = "academic_year_id") var academicYearId: UUID?,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(columnDefinition = "jsonb")
    var instructions: Map<String, Any?>?,
    @Column(name = "duration_min", nullable = false) var durationMin: Int,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var mode: ExamMode,
    @Column(nullable = false) var lang: String,
    @Column(name = "author_id", updatable = false) val authorId: UUID?,
    @Column(nullable = false, updatable = false) val seed: Long,
    @Column(name = "copied_from", updatable = false) val copiedFrom: UUID? = null,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: ExamStatus = ExamStatus.DRAFT
    @Column(name = "is_template", nullable = false) var isTemplate: Boolean = false
    @Column(name = "total_marks", nullable = false) var totalMarks: BigDecimal = BigDecimal.ZERO
    @Column(name = "held_on") var heldOn: LocalDate? = null
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "term_label", columnDefinition = "jsonb")
    var termLabel: LocalizedText? = null
    @Column(name = "shuffle_questions", nullable = false) var shuffleQuestions: Boolean = true
    @Column(name = "shuffle_options", nullable = false) var shuffleOptions: Boolean = true
    @Column(name = "variant_count", nullable = false) var variantCount: Int = 1
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(columnDefinition = "jsonb")
    var blueprint: Map<String, Any?>? = null
    @Column(name = "submitted_at") var submittedAt: Instant? = null
    @Column(name = "approved_by") var approvedBy: UUID? = null
    @Column(name = "approved_at") var approvedAt: Instant? = null
    @Column(name = "review_note") var reviewNote: String? = null
}

@Entity
@Table(name = "exam_section", schema = "assessment")
class ExamSection(
    @Column(name = "exam_id", nullable = false, updatable = false) val examId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(columnDefinition = "jsonb")
    var instructions: Map<String, Any?>?,
    @Column(nullable = false) var ordinal: Int,
) : TenantEntity()

@Entity
@Table(name = "exam_question", schema = "assessment")
class ExamQuestion(
    @Column(name = "exam_id", nullable = false, updatable = false) val examId: UUID,
    @Column(name = "section_id", nullable = false) var sectionId: UUID,
    @Column(name = "question_version_id", nullable = false) var questionVersionId: UUID,
    @Column(nullable = false) var marks: BigDecimal,
    @Column(nullable = false) var ordinal: Int,
    @Column(name = "answer_lines") var answerLines: Int? = null,
) : TenantEntity()

@Entity
@Table(name = "exam_variant", schema = "assessment")
class ExamVariant(
    @Column(name = "exam_id", nullable = false, updatable = false) val examId: UUID,
    @Column(nullable = false, updatable = false) val label: String,
    @Column(nullable = false, updatable = false) val seed: Long,
    @Convert(converter = VariantQuestionListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "question_order", nullable = false, columnDefinition = "jsonb")
    val questions: List<VariantQuestion>,
    @Convert(converter = KeyEntryListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "answer_key", nullable = false, columnDefinition = "jsonb")
    val answerKey: List<KeyEntry>,
) : TenantEntity()

interface QuestionRepository : JpaRepository<Question, UUID> {
    fun findAllByIdInAndDeletedAtIsNull(ids: Collection<UUID>): List<Question>
}

interface QuestionVersionRepository : JpaRepository<QuestionVersion, UUID> {
    fun findByQuestionIdAndNumber(questionId: UUID, number: Int): QuestionVersion?
    fun findAllByQuestionIdOrderByNumber(questionId: UUID): List<QuestionVersion>
}

interface ExamRepository : JpaRepository<Exam, UUID>

interface ExamSectionRepository : JpaRepository<ExamSection, UUID> {
    fun findAllByExamIdAndDeletedAtIsNullOrderByOrdinal(examId: UUID): List<ExamSection>
}

interface ExamQuestionRepository : JpaRepository<ExamQuestion, UUID> {
    fun findAllByExamIdAndDeletedAtIsNullOrderByOrdinal(examId: UUID): List<ExamQuestion>
    fun existsByQuestionVersionIdInAndDeletedAtIsNull(versionIds: Collection<UUID>): Boolean
}

interface ExamVariantRepository : JpaRepository<ExamVariant, UUID> {
    fun findAllByExamIdAndDeletedAtIsNullOrderByLabel(examId: UUID): List<ExamVariant>
}
