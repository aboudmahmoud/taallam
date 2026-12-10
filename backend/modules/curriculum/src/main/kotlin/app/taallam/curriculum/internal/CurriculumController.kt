package app.taallam.curriculum.internal

import app.taallam.kernel.LocalizedText
import app.taallam.people.PeopleApi
import app.taallam.people.StudentSummary
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.time.Clock
import java.time.LocalDate
import java.util.UUID

data class AssignmentWrite(
    val academicYearId: UUID, val teacherId: UUID, val subjectId: UUID, val classSectionId: UUID? = null, val electiveGroupId: UUID? = null,
    val role: AssignmentRole? = null, val validFrom: LocalDate, val validTo: LocalDate? = null,
)

data class AssignmentView(
    val id: UUID, val academicYearId: UUID, val teacherId: UUID, val subjectId: UUID, val classSectionId: UUID?, val electiveGroupId: UUID?,
    val role: AssignmentRole, val validFrom: LocalDate, val validTo: LocalDate?, val teacherName: LocalizedText?, val subjectName: LocalizedText?,
    val className: LocalizedText?,
)

data class ReassignBody(val newTeacherId: UUID, val effectiveFrom: LocalDate)

data class ElectiveGroupDto(
    val id: UUID? = null, val academicYearId: UUID, val subjectId: UUID, val name: LocalizedText, val weeklyPeriods: Int? = null,
    val studentIds: List<UUID>? = null,
)

@RestController
@RequestMapping("/api/v1")
class CurriculumController(private val service: AssignmentService, private val people: PeopleApi, private val clock: Clock) {

    @GetMapping("/teaching-assignments")
    @RequiresPermission("curriculum:assignment:view")
    fun list(
        @RequestParam(required = false) academicYearId: UUID?,
        @RequestParam(required = false) teacherId: UUID?,
        @RequestParam(required = false) classId: UUID?,
        @RequestParam(required = false) asOf: LocalDate?,
    ) = views(service.list(academicYearId, teacherId, classId, asOf))

    @PostMapping("/teaching-assignments")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("curriculum:assignment:create")
    fun create(@RequestBody b: AssignmentWrite) = views(
        listOf(service.create(AssignmentInput(b.academicYearId, b.teacherId, b.subjectId, b.classSectionId, b.electiveGroupId, b.role ?: AssignmentRole.PRIMARY, b.validFrom, b.validTo))),
    ).single()

    @PostMapping("/teaching-assignments/{id}/reassign")
    @RequiresPermission("curriculum:assignment:update")
    fun reassign(@PathVariable id: UUID, @RequestBody b: ReassignBody) = views(listOf(service.reassign(id, b.newTeacherId, b.effectiveFrom))).single()

    @GetMapping("/teaching-assignments/{id}/roster")
    @RequiresPermission("curriculum:assignment:view")
    fun roster(@PathVariable id: UUID, @RequestParam(required = false) asOf: LocalDate?): List<StudentSummary> =
        people.studentSummaries(service.rosterIds(id, asOf ?: LocalDate.now(clock))).sortedBy { it.fullName.ar }

    @GetMapping("/elective-groups")
    @RequiresPermission("curriculum:assignment:view")
    fun groups(@RequestParam(required = false) academicYearId: UUID?) =
        service.listGroups(academicYearId).map { (g, ids) -> ElectiveGroupDto(g.id, g.academicYearId, g.subjectId, g.name, g.weeklyPeriods, ids) }

    @PostMapping("/elective-groups")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("curriculum:assignment:create")
    fun createGroup(@RequestBody b: ElectiveGroupDto) = service.createGroup(b.academicYearId, b.subjectId, b.name, b.weeklyPeriods, b.studentIds.orEmpty())
        .let { (g, ids) -> ElectiveGroupDto(g.id, g.academicYearId, g.subjectId, g.name, g.weeklyPeriods, ids) }

    private fun views(list: List<TeachingAssignment>): List<AssignmentView> {
        val (teachers, subjects, classes) = service.names(list)
        return list.map { a ->
            AssignmentView(
                a.id, a.academicYearId, a.teacherId, a.subjectId, a.classSectionId, a.electiveGroupId, a.role, a.validFrom, a.validTo,
                teachers[a.teacherId], subjects[a.subjectId], (a.classSectionId ?: a.electiveGroupId)?.let { classes[it] },
            )
        }
    }
}
