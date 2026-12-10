package app.taallam.scheduling.internal

import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.data.jpa.repository.Query
import java.time.Instant
import java.time.LocalDate
import java.time.LocalTime
import java.util.UUID

enum class TimetableStatus { DRAFT, PUBLISHED, ARCHIVED }

@Entity
@Table(name = "period_template", schema = "scheduling")
class PeriodTemplate(
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
) : TenantEntity()

/** A period of the week: ISO day (1 = Monday) and number; breaks carry no lessons. */
@Entity
@Table(name = "period_slot", schema = "scheduling")
class PeriodSlot(
    @Column(name = "template_id", nullable = false, updatable = false) val templateId: UUID,
    @Column(name = "day_of_week", nullable = false) var dayOfWeek: Int,
    @Column(name = "period_no", nullable = false) var periodNo: Int,
    @Column(name = "starts_at", nullable = false) var startsAt: LocalTime,
    @Column(name = "ends_at", nullable = false) var endsAt: LocalTime,
    @Column(name = "is_break", nullable = false) var isBreak: Boolean,
) : TenantEntity()

@Entity
@Table(name = "timetable", schema = "scheduling")
class Timetable(
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "term_id", updatable = false) val termId: UUID?,
    @Column(name = "period_template_id", nullable = false, updatable = false) val periodTemplateId: UUID,
    @Column(name = "effective_from", nullable = false) var effectiveFrom: LocalDate,
) : TenantEntity() {
    @Enumerated(EnumType.STRING) @Column(nullable = false) var status: TimetableStatus = TimetableStatus.DRAFT
    @Column(name = "published_at") var publishedAt: Instant? = null
}

@Entity
@Table(name = "timetable_entry", schema = "scheduling")
class TimetableEntry(
    @Column(name = "timetable_id", nullable = false, updatable = false) val timetableId: UUID,
    @Column(name = "period_slot_id", nullable = false, updatable = false) val periodSlotId: UUID,
    @Column(name = "class_section_id", updatable = false) val classSectionId: UUID?,
    @Column(name = "elective_group_id", updatable = false) val electiveGroupId: UUID?,
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Column(name = "teacher_id", nullable = false, updatable = false) val teacherId: UUID,
    @Column(name = "room_id", updatable = false) val roomId: UUID?,
) : TenantEntity()

@Entity
@Table(name = "substitution", schema = "scheduling")
class Substitution(
    @Column(name = "entry_id", nullable = false, updatable = false) val entryId: UUID,
    @Column(name = "on_date", nullable = false, updatable = false) val onDate: LocalDate,
    @Column(name = "substitute_teacher_id", nullable = false, updatable = false) val substituteTeacherId: UUID,
    @Column(name = "room_id", updatable = false) val roomId: UUID?,
    var reason: String?,
) : TenantEntity()

interface PeriodTemplateRepository : JpaRepository<PeriodTemplate, UUID> {
    fun findAllByBranchIdAndDeletedAtIsNull(branchId: UUID): List<PeriodTemplate>
    fun findAllByDeletedAtIsNull(): List<PeriodTemplate>
}

interface PeriodSlotRepository : JpaRepository<PeriodSlot, UUID> {
    fun findAllByTemplateIdAndDeletedAtIsNull(templateId: UUID): List<PeriodSlot>
    fun findAllByTemplateIdInAndDeletedAtIsNull(templateIds: Collection<UUID>): List<PeriodSlot>
}

interface TimetableRepository : JpaRepository<Timetable, UUID> {
    fun findAllByDeletedAtIsNull(): List<Timetable>
    fun findAllByBranchIdAndDeletedAtIsNull(branchId: UUID): List<Timetable>
    fun findAllByStatusAndDeletedAtIsNull(status: TimetableStatus): List<Timetable>
}

interface TimetableEntryRepository : JpaRepository<TimetableEntry, UUID> {
    fun findAllByTimetableIdAndDeletedAtIsNull(timetableId: UUID): List<TimetableEntry>
    fun findAllByTimetableIdInAndDeletedAtIsNull(timetableIds: Collection<UUID>): List<TimetableEntry>
}

interface SubstitutionRepository : JpaRepository<Substitution, UUID> {
    @Query("select s from Substitution s where s.deletedAt is null and s.onDate between :from and :to order by s.onDate")
    fun between(from: LocalDate, to: LocalDate): List<Substitution>

    fun findAllByOnDateAndDeletedAtIsNull(onDate: LocalDate): List<Substitution>
    fun findByEntryIdAndOnDateAndDeletedAtIsNull(entryId: UUID, onDate: LocalDate): Substitution?
}
