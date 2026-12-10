package app.taallam.academic.internal

import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.StringListConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.UuidListConverter
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import java.math.BigDecimal
import java.time.LocalDate
import java.util.UUID

enum class YearStatus { PLANNED, ACTIVE, CLOSED }
enum class PeriodKind { MONTH, TERM, YEAR, CUSTOM }
enum class RoomKind { CLASSROOM, LAB, HALL, ONLINE, OTHER }
enum class SubjectCategory { CORE, ELECTIVE, ACTIVITY }
enum class EventKind { HOLIDAY, EVENT, EXAM_PERIOD, MEETING }

@Entity
@Table(name = "academic_year", schema = "academic")
class AcademicYear(
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(name = "starts_on", nullable = false) var startsOn: LocalDate,
    @Column(name = "ends_on", nullable = false) var endsOn: LocalDate,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false)
    var status: YearStatus = YearStatus.PLANNED

    init { require(endsOn.isAfter(startsOn)) { "endsOn must be after startsOn" } }

    fun contains(date: LocalDate) = !date.isBefore(startsOn) && !date.isAfter(endsOn)
}

@Entity
@Table(name = "term", schema = "academic")
class Term(
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(nullable = false) var ordinal: Int,
    @Column(name = "starts_on", nullable = false) var startsOn: LocalDate,
    @Column(name = "ends_on", nullable = false) var endsOn: LocalDate,
) : TenantEntity()

@Entity
@Table(name = "grading_period", schema = "academic")
class GradingPeriod(
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "term_id") var termId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var kind: PeriodKind,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(name = "starts_on", nullable = false) var startsOn: LocalDate,
    @Column(name = "ends_on", nullable = false) var endsOn: LocalDate,
) : TenantEntity()

@Entity
@Table(name = "structure_node_type", schema = "academic")
class StructureNodeType(
    @Column(name = "type_key", nullable = false) var key: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var label: LocalizedText,
    @Column(nullable = false) var depth: Int,
) : TenantEntity()

@Entity
@Table(name = "structure_node", schema = "academic")
class StructureNode(
    @Column(name = "branch_id", nullable = false) var branchId: UUID,
    @Column(name = "parent_id") var parentId: UUID?,
    @Column(name = "type_id", nullable = false) var typeId: UUID,
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(name = "sort_order", nullable = false) var sortOrder: Int = 0,
) : TenantEntity()

@Entity
@Table(name = "room", schema = "academic")
class Room(
    @Column(name = "branch_id", nullable = false) var branchId: UUID,
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var kind: RoomKind,
    var capacity: Int?,
) : TenantEntity()

@Entity
@Table(name = "class_section", schema = "academic")
class ClassSection(
    @Column(name = "grade_node_id", nullable = false) var gradeNodeId: UUID,
    @Column(name = "academic_year_id", nullable = false) var academicYearId: UUID,
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    var capacity: Int?,
    @Column(name = "homeroom_teacher_id") var homeroomTeacherId: UUID?,
    @Column(name = "room_id") var roomId: UUID?,
) : TenantEntity()

@Entity
@Table(name = "subject", schema = "academic")
class Subject(
    @Column(nullable = false) var code: String,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var category: SubjectCategory,
    @Column(name = "credit_hours") var creditHours: BigDecimal?,
    var color: String?,
    var language: String?,
) : TenantEntity()

@Entity
@Table(name = "grade_subject", schema = "academic")
class GradeSubject(
    @Column(name = "grade_node_id", nullable = false, updatable = false) val gradeNodeId: UUID,
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Column(name = "weekly_periods") var weeklyPeriods: Int?,
    @Column(nullable = false) var graded: Boolean = true,
) : TenantEntity()

@Entity
@Table(name = "calendar_event", schema = "academic")
class CalendarEvent(
    @Column(name = "academic_year_id") var academicYearId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var kind: EventKind,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Column(name = "starts_on", nullable = false) var startsOn: LocalDate,
    @Column(name = "ends_on", nullable = false) var endsOn: LocalDate,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "branch_ids", columnDefinition = "jsonb")
    var branchIds: List<UUID>?,
    @Convert(converter = StringListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(columnDefinition = "jsonb")
    var audience: List<String>?,
) : TenantEntity()
