package app.taallam.curriculum

import java.time.LocalDate
import java.util.UUID

data class AssignmentInfo(
    val id: UUID,
    val academicYearId: UUID,
    val teacherId: UUID,
    val subjectId: UUID,
    val classSectionId: UUID?,
    val electiveGroupId: UUID?,
    val role: String,
    val validFrom: LocalDate,
    val validTo: LocalDate?,
)

data class ElectiveGroupInfo(val id: UUID, val academicYearId: UUID, val subjectId: UUID, val name: app.taallam.kernel.LocalizedText)

/** A syllabus unit or lesson with the subject and grade it belongs to (content and homework link to them). */
data class SyllabusNodeInfo(
    val id: UUID,
    val syllabusId: UUID,
    val unitId: UUID,
    val subjectId: UUID,
    val gradeNodeId: UUID,
    val code: String,
    val title: app.taallam.kernel.LocalizedText,
)

/** Units and lessons of a subject by code. */
data class SyllabusCodes(val units: Map<String, SyllabusNodeInfo>, val lessons: Map<String, SyllabusNodeInfo>)

/** Public interface of the curriculum module (M4/M5) for scheduling, attendance, homework and grading. */
interface CurriculumApi {
    /** Assignments active on [day], optionally for one teacher. */
    fun activeAssignments(day: LocalDate, teacherId: UUID? = null): List<AssignmentInfo>
    fun assignment(id: UUID): AssignmentInfo?

    /** Student ids taught by an assignment on [day] (class roster or elective members). */
    fun roster(assignmentId: UUID, day: LocalDate): List<UUID>

    fun electiveGroups(ids: Collection<UUID>): Map<UUID, ElectiveGroupInfo>

    /** Members of each elective group on [day]. */
    fun electiveMembers(groupIds: Collection<UUID>, day: LocalDate): Map<UUID, List<UUID>>

    /** Elective groups each student belongs to on [day]. */
    fun electiveGroupsOfStudents(studentIds: Collection<UUID>, day: LocalDate): Map<UUID, Set<UUID>>

    /** Syllabus lessons by id (deleted lessons are skipped). */
    fun lessons(ids: Collection<UUID>): Map<UUID, SyllabusNodeInfo>

    /** Syllabus units by id; [SyllabusNodeInfo.unitId] equals the id. */
    fun units(ids: Collection<UUID>): Map<UUID, SyllabusNodeInfo>

    /**
     * Units and lessons of [subjectId] by code, from its syllabi (only [gradeNodeId]'s when given; the newest syllabus wins
     * when a code repeats across years). For imports that name syllabus nodes by code.
     */
    /** Learning objectives with their lesson (analytics labels mastery by objective). */
    fun objectives(ids: Collection<UUID>): Map<UUID, ObjectiveInfo>


    /** Learning objectives of a lesson, in code order. */
    fun objectivesOfLesson(lessonId: UUID): List<ObjectiveInfo>
    fun syllabusNodesByCode(subjectId: UUID, gradeNodeId: UUID?): SyllabusCodes
}

/** Coverage of one teaching plan on a day: lessons planned up to then, lessons taught of those, and the status (R5.4). */
data class CoverageInfo(val classSectionId: UUID, val subjectId: UUID, val teacherId: UUID?, val plannedToDate: Int, val taughtToDate: Int, val totalLessons: Int, val status: String)

/** Coverage of a teacher's plans, as the caller may see them (analytics, teacher evaluation). */
fun interface CurriculumCoverage {
    fun coverageOf(teacherId: UUID, asOf: LocalDate): List<CoverageInfo>
}

/** A learning objective of a syllabus lesson (R5.1). */
data class ObjectiveInfo(val id: UUID, val lessonId: UUID, val code: String, val text: app.taallam.kernel.LocalizedText)
