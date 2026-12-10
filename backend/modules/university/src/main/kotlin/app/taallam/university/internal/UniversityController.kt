package app.taallam.university.internal

import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.util.UUID

/** M32 university mode. */
@RestController
@RequestMapping("/api/v1/university")
@RequiresFeature("university")
class UniversityController(private val catalog: CatalogService, private val registrations: RegistrationService) {
    @GetMapping("/courses")
    @RequiresPermission("university:course:view")
    fun courses(@RequestParam(required = false) departmentId: UUID?, @RequestParam(required = false) q: String?): List<CourseDto> = catalog.courses(departmentId, q)

    @PostMapping("/courses")
    @RequiresPermission("university:course:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun createCourse(@RequestBody b: CourseDto): CourseDto = catalog.saveCourse(null, b)

    @PutMapping("/courses/{id}")
    @RequiresPermission("university:course:create")
    fun updateCourse(@PathVariable id: UUID, @RequestBody b: CourseDto): CourseDto = catalog.saveCourse(id, b)

    @GetMapping("/sections")
    @RequiresPermission("university:course:view")
    fun sections(@RequestParam termId: UUID, @RequestParam(required = false) courseId: UUID?): List<SectionDto> = catalog.sections(termId, courseId)

    @PostMapping("/sections")
    @RequiresPermission("university:course:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun createSection(@RequestBody b: SectionDto): SectionDto = catalog.createSection(b)

    @PostMapping("/sections/{id}/grades")
    @RequiresPermission("university:grade:enter")
    fun grade(@PathVariable id: UUID, @RequestBody b: List<GradeEntry>): List<RegistrationDto> = registrations.grade(id, b)

    @GetMapping("/registration-windows/{id}")
    @RequiresPermission("university:course:view")
    fun window(@PathVariable id: UUID): WindowDto = catalog.window(id) ?: throw app.taallam.kernel.NotFoundException("RegistrationWindow", id)

    @PutMapping("/registration-windows/{id}")
    @RequiresPermission("university:settings:update")
    fun saveWindow(@PathVariable id: UUID, @RequestBody b: WindowDto): WindowDto = catalog.saveWindow(id, b)

    @GetMapping("/rules")
    @RequiresPermission("university:course:view")
    fun rules(): UniversityRules = catalog.rules()

    @PutMapping("/rules")
    @RequiresPermission("university:settings:update")
    fun saveRules(@RequestBody b: UniversityRules): UniversityRules = catalog.saveRules(b)

    @GetMapping("/registrations")
    @RequiresPermission("university:registration:view")
    fun list(@RequestParam(required = false) studentId: UUID?, @RequestParam(required = false) termId: UUID?, @RequestParam(required = false) sectionId: UUID?): List<RegistrationDto> =
        registrations.list(studentId, termId, sectionId)

    @PostMapping("/registrations")
    @RequiresPermission("university:registration:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun register(@RequestBody b: RegisterBody): RegistrationDto = registrations.register(b)

    @PostMapping("/registrations/{id}/drop")
    @RequiresPermission("university:registration:create")
    fun drop(@PathVariable id: UUID): RegistrationDto = registrations.drop(id)

    @GetMapping("/students/{id}/standing")
    @RequiresPermission("university:registration:view")
    fun standing(@PathVariable id: UUID): StandingDto = registrations.standing(id)
}
