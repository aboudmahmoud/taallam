package app.taallam.grading.internal

import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.JsonListConverter
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.UuidListConverter
import app.taallam.platform.persistence.dbJson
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
import tools.jackson.module.kotlin.readValue
import java.math.BigDecimal
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

enum class BatchStatus { DRAFT, SUBMITTED, APPROVED, RETURNED, PUBLISHED }
enum class AssessmentSource { MANUAL, ONLINE, HOMEWORK, IMPORT }
enum class AmendmentStatus { PENDING, APPLIED, REJECTED }
enum class AppealStatus { SUBMITTED, AWAITING_PAYMENT, UNDER_REVIEW, REMARKED, ACCEPTED, REJECTED, WITHDRAWN }
enum class PeriodKind { EXAM, MONTH, TERM, YEAR, RANGE }

@Converter
class CategoryListConverter : AttributeConverter<List<SchemeCategory>, String> {
    override fun convertToDatabaseColumn(attribute: List<SchemeCategory>?): String = dbJson.writeValueAsString(attribute ?: emptyList<SchemeCategory>())
    override fun convertToEntityAttribute(dbData: String?): List<SchemeCategory> = if (dbData.isNullOrBlank()) emptyList() else dbJson.readValue(dbData)
}

@Converter
class BandListConverter : AttributeConverter<List<ScaleBand>, String> {
    override fun convertToDatabaseColumn(attribute: List<ScaleBand>?): String = dbJson.writeValueAsString(attribute ?: emptyList<ScaleBand>())
    override fun convertToEntityAttribute(dbData: String?): List<ScaleBand> = if (dbData.isNullOrBlank()) emptyList() else dbJson.readValue(dbData)
}

/** An assessment of one teaching assignment (a class or elective group in one subject) in a grading period. */
@Entity
@Table(name = "assessment", schema = "grading")
class GradedAssessment(
    @Column(name = "teaching_assignment_id", nullable = false, updatable = false) val teachingAssignmentId: UUID,
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Column(name = "class_section_id", updatable = false) val classSectionId: UUID?,
    @Column(name = "elective_group_id", updatable = false) val electiveGroupId: UUID?,
    @Column(name = "grade_node_id", updatable = false) val gradeNodeId: UUID?,
    @Enumerated(EnumType.STRING) @Column(name = "category_key", nullable = false) var category: CategoryKey,
    @Column(name = "grading_period_id", nullable = false) var gradingPeriodId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Column(name = "held_on") var heldOn: LocalDate?,
    @Column(name = "max_marks", nullable = false) var maxMarks: BigDecimal,
    @Column(name = "exam_id") var examId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val source: AssessmentSource,
) : TenantEntity() {
    @Column(name = "sitting_id") var sittingId: UUID? = null
    @Enumerated(EnumType.STRING) @Column(name = "batch_status", nullable = false) var status: BatchStatus = BatchStatus.DRAFT
    @Column(name = "release_on") var releaseOn: LocalDate? = null
    @Column(name = "submitted_by") var submittedBy: UUID? = null
    @Column(name = "submitted_at") var submittedAt: Instant? = null
    @Column(name = "approved_by") var approvedBy: UUID? = null
    @Column(name = "approved_at") var approvedAt: Instant? = null
    @Column(name = "published_by") var publishedBy: UUID? = null
    @Column(name = "published_at") var publishedAt: Instant? = null
    @Column(name = "review_note") var reviewNote: String? = null

    val editable: Boolean get() = status == BatchStatus.DRAFT || status == BatchStatus.RETURNED
}

@Entity
@Table(name = "mark", schema = "grading")
class Mark(
    @Column(name = "assessment_id", nullable = false, updatable = false) val assessmentId: UUID,
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column var value: BigDecimal?,
    @Enumerated(EnumType.STRING) @Column var special: SpecialMark?,
    @Column var comment: String?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var source: AssessmentSource,
) : TenantEntity() {
    @Column(nullable = false) var published: Boolean = false
}

@Entity
@Table(name = "mark_amendment", schema = "grading")
class MarkAmendment(
    @Column(name = "mark_id", nullable = false, updatable = false) val markId: UUID,
    @Column(name = "old_value", updatable = false) val oldValue: BigDecimal?,
    @Enumerated(EnumType.STRING) @Column(name = "old_special", updatable = false) val oldSpecial: SpecialMark?,
    @Column(name = "new_value", updatable = false) val newValue: BigDecimal?,
    @Enumerated(EnumType.STRING) @Column(name = "new_special", updatable = false) val newSpecial: SpecialMark?,
    @Column(nullable = false, updatable = false) val reason: String,
    @Column(name = "appeal_id", updatable = false) val appealId: UUID?,
    @Column(name = "actor_id", nullable = false, updatable = false) val actorId: UUID,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: AmendmentStatus = AmendmentStatus.PENDING
    @Column(name = "approved_by") var approvedBy: UUID? = null
    @Column(name = "decided_at") var decidedAt: Instant? = null
}

@Entity
@Table(name = "scheme", schema = "grading")
class GradingScheme(
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "grade_node_id", updatable = false) val gradeNodeId: UUID?,
    @Column(name = "subject_id", updatable = false) val subjectId: UUID?,
    @Column(updatable = false) val track: String?,
    @Enumerated(EnumType.STRING) @Column(name = "scale_kind", nullable = false) var scaleKind: ScaleKind,
    @Column(name = "pass_threshold", nullable = false) var passThreshold: BigDecimal,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var rounding: Rounding,
    @Column(nullable = false) var decimals: Int,
    @Enumerated(EnumType.STRING) @Column(name = "rank_method", nullable = false) var rankMethod: RankMethod,
    @Enumerated(EnumType.STRING) @Column(name = "absent_policy", nullable = false) var absentPolicy: AbsentPolicy,
    @Enumerated(EnumType.STRING) @Column(name = "excused_policy", nullable = false) var excusedPolicy: ExcusedPolicy,
    @Convert(converter = CategoryListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var categories: List<SchemeCategory>,
    @Convert(converter = BandListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var bands: List<ScaleBand>,
) : TenantEntity() {
    @Column(name = "scheme_version", nullable = false) var schemeVersion: Int = 1

    fun rules() = SchemeRules(scaleKind, passThreshold, rounding, decimals, rankMethod, absentPolicy, excusedPolicy, categories, bands)
}

@Entity
@Table(name = "report_card", schema = "grading")
class ReportCard(
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "grading_period_id", nullable = false, updatable = false) val gradingPeriodId: UUID,
    @Column(nullable = false, updatable = false) val revision: Int,
    @Column(name = "file_id", nullable = false, updatable = false) val fileId: UUID,
    @Column(nullable = false, updatable = false) val locale: String,
    @Column(name = "release_at", nullable = false) var releaseAt: Instant,
    @Column(updatable = false) val reason: String?,
) : TenantEntity()

@Entity
@Table(name = "appeal", schema = "grading")
class Appeal(
    @Column(name = "mark_id", nullable = false, updatable = false) val markId: UUID,
    @Column(name = "assessment_id", nullable = false, updatable = false) val assessmentId: UUID,
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "original_value", updatable = false) val originalValue: BigDecimal?,
    @Column(nullable = false, updatable = false) val reason: String,
    @Column(name = "fee_minor", nullable = false, updatable = false) val feeMinor: Long,
    @Column(nullable = false, updatable = false) val currency: String,
    @Column(name = "filed_by", nullable = false, updatable = false) val filedBy: UUID,
) : TenantEntity() {
    @Column(name = "invoice_id") var invoiceId: UUID? = null
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: AppealStatus = AppealStatus.SUBMITTED
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "remarker_ids", nullable = false, columnDefinition = "jsonb")
    var remarkerIds: List<UUID> = emptyList()
    @Column(name = "remark_value") var remarkValue: BigDecimal? = null
    @Column(name = "remarked_by") var remarkedBy: UUID? = null
    @Column(name = "decision_reason") var decisionReason: String? = null
    @Column(name = "decided_by") var decidedBy: UUID? = null
    @Convert(converter = JsonListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var history: List<Map<String, Any?>> = emptyList()
}

interface GradedAssessmentRepository : JpaRepository<GradedAssessment, UUID> {
    fun findAllBySittingIdAndDeletedAtIsNull(sittingId: UUID): List<GradedAssessment>
}

interface MarkRepository : JpaRepository<Mark, UUID> {
    fun findAllByAssessmentIdAndDeletedAtIsNull(assessmentId: UUID): List<Mark>
    fun findByAssessmentIdAndStudentIdAndDeletedAtIsNull(assessmentId: UUID, studentId: UUID): Mark?
}

interface MarkAmendmentRepository : JpaRepository<MarkAmendment, UUID> {
    fun findAllByMarkIdOrderByCreatedAt(markId: UUID): List<MarkAmendment>
}

interface GradingSchemeRepository : JpaRepository<GradingScheme, UUID> {
    fun findAllByAcademicYearIdAndDeletedAtIsNull(yearId: UUID): List<GradingScheme>
}

interface ReportCardRepository : JpaRepository<ReportCard, UUID> {
    fun findAllByStudentIdAndDeletedAtIsNullOrderByGradingPeriodIdAscRevisionAsc(studentId: UUID): List<ReportCard>
    fun findAllByStudentIdAndGradingPeriodIdAndDeletedAtIsNullOrderByRevision(studentId: UUID, periodId: UUID): List<ReportCard>
    fun findByFileIdAndDeletedAtIsNull(fileId: UUID): ReportCard?
}

interface AppealRepository : JpaRepository<Appeal, UUID> {
    fun findAllByInvoiceIdAndDeletedAtIsNull(invoiceId: UUID): List<Appeal>
}
