package app.taallam.academic.internal

import app.taallam.academic.EnrollmentCounter
import app.taallam.academic.RolloverCommand
import app.taallam.academic.RolloverException
import app.taallam.academic.RolloverRunner
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresPermission
import org.springframework.beans.factory.ObjectProvider
import org.springframework.http.HttpStatus
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.math.BigDecimal
import java.net.URI
import java.time.LocalDate
import java.util.UUID

data class YearWrite(val branchId: UUID, val name: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate)
data class YearView(val id: UUID, val branchId: UUID, val name: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate, val status: YearStatus, val version: Long)
data class TermDto(val id: UUID? = null, val name: LocalizedText, val ordinal: Int, val startsOn: LocalDate, val endsOn: LocalDate)
data class PeriodDto(val id: UUID? = null, val termId: UUID? = null, val kind: PeriodKind, val name: LocalizedText, val startsOn: LocalDate, val endsOn: LocalDate)
data class RolloverBody(
    val targetAcademicYearId: UUID,
    val dryRun: Boolean,
    val promotionRule: String? = null,
    val copyClasses: Boolean? = null,
    val copyFeeStructures: Boolean? = null,
    val copyTimetableTemplates: Boolean? = null,
    val exceptions: List<RolloverExceptionDto>? = null,
)
data class RolloverExceptionDto(val studentId: UUID, val action: String, val targetClassId: UUID? = null)
data class NodeTypeDto(val id: UUID? = null, val key: String, val label: LocalizedText, val depth: Int)
data class NodeWrite(val branchId: UUID, val parentId: UUID? = null, val typeId: UUID, val code: String, val name: LocalizedText, val sortOrder: Int? = null)
data class NodeView(
    val id: UUID, val branchId: UUID, val parentId: UUID?, val typeId: UUID, val code: String, val name: LocalizedText, val sortOrder: Int,
    val children: List<NodeView>, val version: Long,
)
data class ClassWrite(
    val gradeNodeId: UUID, val academicYearId: UUID, val code: String, val name: LocalizedText, val capacity: Int? = null,
    val homeroomTeacherId: UUID? = null, val roomId: UUID? = null,
)
data class ClassView(
    val id: UUID, val gradeNodeId: UUID, val academicYearId: UUID, val code: String, val name: LocalizedText, val capacity: Int?,
    val homeroomTeacherId: UUID?, val roomId: UUID?, val enrolledCount: Int, val version: Long,
)
data class RoomDto(val id: UUID? = null, val branchId: UUID, val code: String, val name: LocalizedText, val kind: RoomKind, val capacity: Int? = null)
data class SubjectDto(
    val id: UUID? = null, val code: String, val name: LocalizedText, val category: SubjectCategory, val creditHours: BigDecimal? = null,
    val color: String? = null, val language: String? = null,
)
data class GradeSubjectDto(val subjectId: UUID, val weeklyPeriods: Int? = null, val graded: Boolean? = null)
data class EventDto(
    val id: UUID? = null, val academicYearId: UUID? = null, val kind: EventKind, val title: LocalizedText, val startsOn: LocalDate,
    val endsOn: LocalDate, val branchIds: List<UUID>? = null, val audience: List<String>? = null,
)

@RestController
@RequestMapping("/api/v1")
class AcademicController(
    private val service: AcademicService,
    private val counter: ObjectProvider<EnrollmentCounter>,
    private val rollover: ObjectProvider<RolloverRunner>,
    private val jobs: JobService,
) {
    // ---- years ----

    @GetMapping("/academic-years")
    @RequiresPermission("academic:year:view")
    fun listYears(@RequestParam(required = false) branchId: UUID?) = service.listYears(branchId).map { it.view() }

    @PostMapping("/academic-years")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("academic:year:create")
    fun createYear(@RequestBody b: YearWrite) = service.createYear(b.branchId, b.name, b.startsOn, b.endsOn).view()

    @PostMapping("/academic-years/{id}/activate")
    @RequiresPermission("academic:year:update")
    fun activate(@PathVariable id: UUID) = service.activateYear(id).view()

    @GetMapping("/academic-years/{id}/terms")
    @RequiresPermission("academic:year:view")
    fun terms(@PathVariable id: UUID) = service.listTerms(id).map { it.dto() }

    @PutMapping("/academic-years/{id}/terms")
    @RequiresPermission("academic:year:update")
    fun replaceTerms(@PathVariable id: UUID, @RequestBody b: List<TermDto>) =
        service.replaceTerms(id, b.map { TermInput(it.id, it.name, it.ordinal, it.startsOn, it.endsOn) }).map { it.dto() }

    @GetMapping("/academic-years/{id}/grading-periods")
    @RequiresPermission("academic:year:view")
    fun periods(@PathVariable id: UUID) = service.listPeriods(id).map { it.dto() }

    @PostMapping("/academic-years/{id}/grading-periods")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("academic:year:update")
    fun createPeriod(@PathVariable id: UUID, @RequestBody b: PeriodDto) = service.createPeriod(id, b.termId, b.kind, b.name, b.startsOn, b.endsOn).dto()

    @PostMapping("/academic-years/{id}/rollover")
    @RequiresPermission("academic:year:rollover")
    fun rollover(@PathVariable id: UUID, @RequestBody b: RolloverBody): ResponseEntity<JobView> {
        val runner = rollover.ifAvailable ?: throw DomainException("rollover-unavailable", "Rollover is not available")
        val rule = b.promotionRule ?: "ALL"
        if (rule !in setOf("PASSED_ONLY", "ALL", "MANUAL")) throw DomainException("invalid-rule", "Unknown promotion rule $rule")
        val jobId = runner.start(
            id,
            RolloverCommand(
                b.targetAcademicYearId, b.dryRun, rule, b.copyClasses ?: true,
                b.exceptions.orEmpty().map { RolloverException(it.studentId, it.action, it.targetClassId) },
            ),
        )
        return ResponseEntity.accepted().location(URI.create("/api/v1/jobs/$jobId")).body(jobs.get(jobId))
    }

    // ---- structure ----

    @GetMapping("/structure/node-types")
    @RequiresPermission("academic:structure:view")
    fun nodeTypes() = service.listNodeTypes().map { NodeTypeDto(it.id, it.key, it.label, it.depth) }

    @PutMapping("/structure/node-types")
    @RequiresPermission("academic:structure:update")
    fun replaceNodeTypes(@RequestBody b: List<NodeTypeDto>) =
        service.replaceNodeTypes(b.map { Triple(it.key, it.label, it.depth) }).map { NodeTypeDto(it.id, it.key, it.label, it.depth) }

    /** The structure as a forest (roots with nested children), ordered by sortOrder. */
    @GetMapping("/structure/nodes")
    @RequiresPermission("academic:structure:view")
    fun tree(@RequestParam(required = false) branchId: UUID?): List<NodeView> {
        val all = service.listNodes(branchId)
        val ids = all.map { it.id }.toSet()
        val byParent = all.groupBy { it.parentId?.takeIf { p -> p in ids } }
        fun build(n: StructureNode): NodeView = NodeView(
            n.id, n.branchId, n.parentId, n.typeId, n.code, n.name, n.sortOrder,
            byParent[n.id].orEmpty().sortedWith(compareBy({ it.sortOrder }, { it.code })).map(::build), n.version,
        )
        return byParent[null].orEmpty().sortedWith(compareBy({ it.sortOrder }, { it.code })).map(::build)
    }

    @PostMapping("/structure/nodes")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("academic:structure:create")
    fun createNode(@RequestBody b: NodeWrite) = service.createNode(b.input()).let { NodeView(it.id, it.branchId, it.parentId, it.typeId, it.code, it.name, it.sortOrder, emptyList(), it.version) }

    @PutMapping("/structure/nodes/{id}")
    @RequiresPermission("academic:structure:update")
    fun updateNode(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: NodeWrite) =
        service.updateNode(id, b.input(), ifMatch).let { NodeView(it.id, it.branchId, it.parentId, it.typeId, it.code, it.name, it.sortOrder, emptyList(), it.version) }

    @DeleteMapping("/structure/nodes/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("academic:structure:delete")
    fun deleteNode(@PathVariable id: UUID) = service.deleteNode(id)

    @GetMapping("/structure/nodes/{id}/subjects")
    @RequiresPermission("academic:subject:view")
    fun gradeSubjects(@PathVariable id: UUID) = service.gradeSubjectsOf(id).map { GradeSubjectDto(it.subjectId, it.weeklyPeriods, it.graded) }

    @PutMapping("/structure/nodes/{id}/subjects")
    @RequiresPermission("academic:subject:update")
    fun setGradeSubjects(@PathVariable id: UUID, @RequestBody b: List<GradeSubjectDto>) =
        service.setGradeSubjects(id, b.map { GradeSubjectInput(it.subjectId, it.weeklyPeriods, it.graded ?: true) })
            .map { GradeSubjectDto(it.subjectId, it.weeklyPeriods, it.graded) }

    // ---- classes, rooms ----

    @GetMapping("/classes")
    @RequiresPermission("academic:class:view")
    fun classes(
        @RequestParam(required = false) academicYearId: UUID?,
        @RequestParam(required = false) gradeNodeId: UUID?,
        @RequestParam(required = false) branchId: UUID?,
    ): List<ClassView> = views(service.listClasses(academicYearId, gradeNodeId, branchId))

    @GetMapping("/classes/{id}")
    @RequiresPermission("academic:class:view")
    fun getClass(@PathVariable id: UUID) = views(listOf(service.getClass(id))).single()

    @PostMapping("/classes")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("academic:class:create")
    fun createClass(@RequestBody b: ClassWrite) = views(listOf(service.createClass(b.input()))).single()

    @PutMapping("/classes/{id}")
    @RequiresPermission("academic:class:update")
    fun updateClass(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: ClassWrite) =
        views(listOf(service.updateClass(id, b.input(), ifMatch))).single()

    @GetMapping("/rooms")
    @RequiresPermission("academic:room:view")
    fun rooms(@RequestParam(required = false) branchId: UUID?) = service.listRooms(branchId).map { it.dto() }

    @PostMapping("/rooms")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("academic:room:create")
    fun createRoom(@RequestBody b: RoomDto) = service.createRoom(b.branchId, b.code, b.name, b.kind, b.capacity).dto()

    // ---- subjects, calendar ----

    @GetMapping("/subjects")
    @RequiresPermission("academic:subject:view")
    fun subjects() = service.listSubjects().map { it.dto() }

    @PostMapping("/subjects")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("academic:subject:create")
    fun createSubject(@RequestBody b: SubjectDto) =
        service.createSubject(SubjectInput(b.code, b.name, b.category, b.creditHours, b.color, b.language)).dto()

    @GetMapping("/calendar/events")
    @RequiresPermission("academic:calendar:view")
    fun events(@RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?) = service.listEvents(from, to).map { it.dto() }

    @PostMapping("/calendar/events")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("academic:calendar:create")
    fun createEvent(@RequestBody b: EventDto) =
        service.createEvent(EventInput(b.academicYearId, b.kind, b.title, b.startsOn, b.endsOn, b.branchIds, b.audience)).dto()

    // ---- mapping ----

    private fun views(list: List<ClassSection>): List<ClassView> {
        val counts = counter.ifAvailable?.enrolledCounts(list.map { it.id }).orEmpty()
        return list.map { ClassView(it.id, it.gradeNodeId, it.academicYearId, it.code, it.name, it.capacity, it.homeroomTeacherId, it.roomId, counts[it.id] ?: 0, it.version) }
    }

    private fun AcademicYear.view() = YearView(id, branchId, name, startsOn, endsOn, status, version)
    private fun Term.dto() = TermDto(id, name, ordinal, startsOn, endsOn)
    private fun GradingPeriod.dto() = PeriodDto(id, termId, kind, name, startsOn, endsOn)
    private fun Room.dto() = RoomDto(id, branchId, code, name, kind, capacity)
    private fun Subject.dto() = SubjectDto(id, code, name, category, creditHours, color, language)
    private fun CalendarEvent.dto() = EventDto(id, academicYearId, kind, title, startsOn, endsOn, branchIds, audience)
    private fun NodeWrite.input() = NodeInput(branchId, parentId, typeId, code, name, sortOrder)
    private fun ClassWrite.input() = ClassInput(gradeNodeId, academicYearId, code, name, capacity, homeroomTeacherId, roomId)
}
