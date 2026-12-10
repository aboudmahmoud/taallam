package app.taallam.curriculum.internal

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
import java.time.LocalDate
import java.util.UUID

enum class AssignmentRole { PRIMARY, ASSISTANT }

@Entity
@Table(name = "teaching_assignment", schema = "curriculum")
class TeachingAssignment(
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "teacher_id", nullable = false, updatable = false) val teacherId: UUID,
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Column(name = "class_section_id", updatable = false) val classSectionId: UUID?,
    @Column(name = "elective_group_id", updatable = false) val electiveGroupId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var role: AssignmentRole,
    @Column(name = "valid_from", nullable = false) var validFrom: LocalDate,
    @Column(name = "valid_to") var validTo: LocalDate?,
) : TenantEntity() {
    fun activeOn(day: LocalDate) = !isDeleted && !day.isBefore(validFrom) && (validTo == null || !day.isAfter(validTo))

    fun overlaps(from: LocalDate, to: LocalDate?) = !isDeleted && !validFrom.isAfter(to ?: LocalDate.MAX) && !(validTo ?: LocalDate.MAX).isBefore(from)
}

@Entity
@Table(name = "elective_group", schema = "curriculum")
class ElectiveGroup(
    @Column(name = "academic_year_id", nullable = false, updatable = false) val academicYearId: UUID,
    @Column(name = "subject_id", nullable = false, updatable = false) val subjectId: UUID,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(name = "weekly_periods") var weeklyPeriods: Int?,
) : TenantEntity()

@Entity
@Table(name = "elective_member", schema = "curriculum")
class ElectiveMember(
    @Column(name = "elective_group_id", nullable = false, updatable = false) val groupId: UUID,
    @Column(name = "student_id", nullable = false, updatable = false) val studentId: UUID,
    @Column(name = "valid_from", nullable = false) var validFrom: LocalDate,
    @Column(name = "valid_to") var validTo: LocalDate?,
) : TenantEntity() {
    fun activeOn(day: LocalDate) = !isDeleted && !day.isBefore(validFrom) && (validTo == null || !day.isAfter(validTo))
}

interface TeachingAssignmentRepository : JpaRepository<TeachingAssignment, UUID> {
    fun findAllByAcademicYearIdAndDeletedAtIsNull(yearId: UUID): List<TeachingAssignment>
    fun findAllByTeacherIdAndDeletedAtIsNull(teacherId: UUID): List<TeachingAssignment>
    fun findAllBySubjectIdAndClassSectionIdAndDeletedAtIsNull(subjectId: UUID, classId: UUID): List<TeachingAssignment>
    fun findAllBySubjectIdAndElectiveGroupIdAndDeletedAtIsNull(subjectId: UUID, groupId: UUID): List<TeachingAssignment>

    @Query("select a from TeachingAssignment a where a.deletedAt is null and a.validFrom <= :day and (a.validTo is null or a.validTo >= :day)")
    fun activeOn(day: LocalDate): List<TeachingAssignment>
}

interface ElectiveGroupRepository : JpaRepository<ElectiveGroup, UUID> {
    fun findAllByAcademicYearIdAndDeletedAtIsNull(yearId: UUID): List<ElectiveGroup>
}

interface ElectiveMemberRepository : JpaRepository<ElectiveMember, UUID> {
    fun findAllByGroupIdAndDeletedAtIsNull(groupId: UUID): List<ElectiveMember>
    fun findAllByGroupIdInAndDeletedAtIsNull(groupIds: Collection<UUID>): List<ElectiveMember>
    fun findAllByStudentIdInAndDeletedAtIsNull(studentIds: Collection<UUID>): List<ElectiveMember>
}
