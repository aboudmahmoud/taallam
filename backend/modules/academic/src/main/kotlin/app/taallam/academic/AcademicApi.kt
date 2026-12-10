package app.taallam.academic

import app.taallam.kernel.LocalizedText
import java.time.LocalDate
import java.util.UUID

data class YearInfo(val id: UUID, val branchId: UUID, val name: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate, val status: String)

data class ClassInfo(
    val id: UUID,
    val code: String,
    val name: LocalizedText,
    val gradeNodeId: UUID,
    val academicYearId: UUID,
    val branchId: UUID,
    val capacity: Int?,
    val homeroomTeacherId: UUID?,
)

data class SubjectInfo(val id: UUID, val code: String, val name: LocalizedText, val category: String)

data class GradeInfo(val id: UUID, val branchId: UUID, val code: String, val name: LocalizedText, val parentId: UUID?)

data class RoomInfo(val id: UUID, val branchId: UUID, val code: String, val name: LocalizedText, val capacity: Int?)

/** A grading period (MONTH, TERM, YEAR …) of a year; results are computed per period. */
data class GradingPeriodInfo(val id: UUID, val academicYearId: UUID, val termId: UUID?, val kind: String, val name: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate)

data class TermInfo(val id: UUID, val academicYearId: UUID, val name: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate)

/** An institution calendar entry; [branchIds] null = every branch. Kinds: HOLIDAY, EVENT, EXAM_PERIOD, MEETING. */
data class CalendarEventInfo(val id: UUID, val kind: String, val title: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate, val branchIds: List<UUID>?)

data class DepartmentScope(val branchIds: Set<UUID>, val subjectIds: Set<UUID>)

/** Public interface of the academic module (M1 structure) for people, curriculum, scheduling and grading. */
interface AcademicApi {
    fun year(id: UUID): YearInfo?
    fun activeYear(branchId: UUID): YearInfo?
    fun classInfo(id: UUID): ClassInfo?
    fun classes(ids: Collection<UUID>): Map<UUID, ClassInfo>
    fun classesOfYear(yearId: UUID): List<ClassInfo>
    fun classByCode(yearId: UUID, code: String): ClassInfo?
    fun subject(id: UUID): SubjectInfo?
    fun subjects(ids: Collection<UUID>): Map<UUID, SubjectInfo>
    fun subjectByCode(code: String): SubjectInfo?
    fun gradeNode(id: UUID): GradeInfo?
    fun rooms(ids: Collection<UUID>): Map<UUID, RoomInfo>

    /** Classes (of years that are not closed) whose homeroom teacher is [teacherId]. */
    fun homeroomClasses(teacherId: UUID): Set<UUID>
    fun term(id: UUID): TermInfo?
    fun termsOfYear(yearId: UUID): List<TermInfo>
    fun gradingPeriod(id: UUID): GradingPeriodInfo?
    fun gradingPeriodsOfYear(yearId: UUID): List<GradingPeriodInfo>

    /** Calendar events overlapping [from]..[to] that apply to [branchId]. */
    fun events(branchId: UUID, from: LocalDate, to: LocalDate): List<CalendarEventInfo>
    fun gradeByCode(branchId: UUID, code: String): GradeInfo?

    /** Weekly periods of [subjectId] in [gradeNodeId] (grade-subject table), or null when not offered. */
    fun weeklyPeriods(gradeNodeId: UUID, subjectId: UUID): Int?

    /** The grade a student is promoted to: the next leaf of the branch's structure tree in display order, or null after the last. */
    fun nextGrade(gradeNodeId: UUID): GradeInfo?

    /** Creates a class in [toYearId] for every class of [fromYearId] (same grade, code and name) unless one exists; returns old → new ids. */
    fun copyClasses(fromYearId: UUID, toYearId: UUID): Map<UUID, UUID>

    /** DEPARTMENT data scope of a structure node: its branch and the subjects offered in the grades beneath it. */
    fun departmentScope(nodeId: UUID): DepartmentScope

    /** Closes [closeYearId] and activates [activateYearId] (rollover). */
    fun switchActiveYear(closeYearId: UUID, activateYearId: UUID)
}

/** Implemented by the people module, which owns enrollments: number of currently enrolled students per class. */
fun interface EnrollmentCounter {
    fun enrolledCounts(classIds: Collection<UUID>): Map<UUID, Int>
}

/** Implemented by the people module, which runs the year-end rollover saga (C13). Returns the job id. */
fun interface RolloverRunner {
    fun start(fromYearId: UUID, request: RolloverCommand): UUID
}

data class RolloverCommand(
    val targetAcademicYearId: UUID,
    val dryRun: Boolean,
    val promotionRule: String = "ALL",
    val copyClasses: Boolean = true,
    val exceptions: List<RolloverException> = emptyList(),
)

data class RolloverException(val studentId: UUID, val action: String, val targetClassId: UUID?)
