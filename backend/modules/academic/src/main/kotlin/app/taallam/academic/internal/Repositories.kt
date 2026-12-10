package app.taallam.academic.internal

import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.data.jpa.repository.Query
import java.time.LocalDate
import java.util.UUID

interface AcademicYearRepository : JpaRepository<AcademicYear, UUID> {
    fun findAllByDeletedAtIsNullOrderByStartsOnDesc(): List<AcademicYear>
    fun findAllByBranchIdAndDeletedAtIsNullOrderByStartsOnDesc(branchId: UUID): List<AcademicYear>
    fun findByBranchIdAndStatusAndDeletedAtIsNull(branchId: UUID, status: YearStatus): AcademicYear?
}

interface TermRepository : JpaRepository<Term, UUID> {
    fun findAllByAcademicYearIdOrderByOrdinal(yearId: UUID): List<Term>
}

interface GradingPeriodRepository : JpaRepository<GradingPeriod, UUID> {
    fun findAllByAcademicYearIdAndDeletedAtIsNullOrderByStartsOn(yearId: UUID): List<GradingPeriod>
    fun existsByTermId(termId: UUID): Boolean
}

interface StructureNodeTypeRepository : JpaRepository<StructureNodeType, UUID> {
    fun findAllByDeletedAtIsNullOrderByDepth(): List<StructureNodeType>
}

interface StructureNodeRepository : JpaRepository<StructureNode, UUID> {
    fun findAllByDeletedAtIsNullOrderBySortOrder(): List<StructureNode>
    fun findAllByBranchIdAndDeletedAtIsNullOrderBySortOrder(branchId: UUID): List<StructureNode>
    fun existsByParentIdAndDeletedAtIsNull(parentId: UUID): Boolean
    fun existsByTypeIdAndDeletedAtIsNull(typeId: UUID): Boolean
    fun findByBranchIdAndCodeAndDeletedAtIsNull(branchId: UUID, code: String): StructureNode?
    fun findAllByIdIn(ids: Collection<UUID>): List<StructureNode>
}

interface RoomRepository : JpaRepository<Room, UUID> {
    fun findAllByDeletedAtIsNullOrderByCode(): List<Room>
    fun findAllByBranchIdAndDeletedAtIsNullOrderByCode(branchId: UUID): List<Room>
}

interface ClassSectionRepository : JpaRepository<ClassSection, UUID> {
    fun findAllByAcademicYearIdAndDeletedAtIsNullOrderByCode(yearId: UUID): List<ClassSection>
    fun findAllByDeletedAtIsNullOrderByCode(): List<ClassSection>
    fun existsByGradeNodeIdAndDeletedAtIsNull(gradeNodeId: UUID): Boolean
    fun findByAcademicYearIdAndCodeAndDeletedAtIsNull(yearId: UUID, code: String): ClassSection?
    fun findAllByHomeroomTeacherIdAndDeletedAtIsNull(teacherId: UUID): List<ClassSection>
}

interface SubjectRepository : JpaRepository<Subject, UUID> {
    fun findAllByDeletedAtIsNullOrderByCode(): List<Subject>
    fun findByCodeAndDeletedAtIsNull(code: String): Subject?
}

interface GradeSubjectRepository : JpaRepository<GradeSubject, UUID> {
    fun findAllByGradeNodeId(gradeNodeId: UUID): List<GradeSubject>
}

interface CalendarEventRepository : JpaRepository<CalendarEvent, UUID> {
    @Query("select e from CalendarEvent e where e.deletedAt is null and e.endsOn >= :from and e.startsOn <= :to order by e.startsOn")
    fun findOverlapping(from: LocalDate, to: LocalDate): List<CalendarEvent>
}
