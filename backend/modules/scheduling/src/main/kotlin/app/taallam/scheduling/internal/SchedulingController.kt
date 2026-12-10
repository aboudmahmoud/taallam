package app.taallam.scheduling.internal

import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.ContentDisposition
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.nio.charset.StandardCharsets
import java.time.LocalDate
import java.util.UUID

@RestController
@RequestMapping("/api/v1")
class SchedulingController(private val service: SchedulingService, private val calendar: CalendarService) {

    @GetMapping("/period-templates")
    @RequiresPermission("scheduling:timetable:view")
    fun templates(@RequestParam(required = false) branchId: UUID?) = service.listTemplates(branchId)

    @PostMapping("/period-templates")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("scheduling:timetable:create")
    fun createTemplate(@RequestBody b: PeriodTemplateDto) = service.createTemplate(b)

    @GetMapping("/timetables")
    @RequiresPermission("scheduling:timetable:view")
    fun timetables(@RequestParam(required = false) branchId: UUID?, @RequestParam(required = false) academicYearId: UUID?) =
        service.listTimetables(branchId, academicYearId)

    @PostMapping("/timetables")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("scheduling:timetable:create")
    fun createTimetable(@RequestBody b: TimetableDto) = service.createTimetable(b)

    @GetMapping("/timetables/{id}/entries")
    @RequiresPermission("scheduling:timetable:view")
    fun entries(@PathVariable id: UUID) = service.listEntries(id)

    @PostMapping("/timetables/{id}/entries")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("scheduling:timetable:update")
    fun addEntry(@PathVariable id: UUID, @RequestBody b: EntryDto) = service.addEntry(id, b)

    @DeleteMapping("/timetables/{id}/entries/{entryId}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission("scheduling:timetable:update")
    fun removeEntry(@PathVariable id: UUID, @PathVariable entryId: UUID) = service.removeEntry(id, entryId)

    @PostMapping("/timetables/{id}/conflicts")
    @RequiresPermission("scheduling:timetable:view")
    fun conflicts(@PathVariable id: UUID, @RequestBody b: List<EntryDto>) = service.checkConflicts(id, b)

    @PostMapping("/timetables/{id}/publish")
    @RequiresPermission("scheduling:timetable:publish")
    fun publish(@PathVariable id: UUID) = service.publish(id)

    @GetMapping("/substitutions")
    @RequiresPermission("scheduling:substitution:view")
    fun substitutions(@RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?) =
        service.listSubstitutions(from, to)

    @PostMapping("/substitutions")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("scheduling:substitution:create")
    fun createSubstitution(@RequestBody b: SubstitutionDto) = service.createSubstitution(b)

    @GetMapping("/calendar/view")
    @RequiresPermission("scheduling:timetable:view")
    fun view(
        @RequestParam ownerType: OwnerType,
        @RequestParam(required = false) ownerId: UUID?,
        @RequestParam(required = false) from: LocalDate?,
        @RequestParam(required = false) to: LocalDate?,
    ) = calendar.view(ownerType, ownerId, from, to)

    /** The same occurrences as an iCalendar file for phone and desktop calendar apps (R8.4). */
    @GetMapping("/calendar/ical")
    @RequiresPermission("scheduling:timetable:view")
    fun ical(
        @RequestParam ownerType: OwnerType,
        @RequestParam(required = false) ownerId: UUID?,
        @RequestParam(required = false) from: LocalDate?,
        @RequestParam(required = false) to: LocalDate?,
    ): ResponseEntity<String> {
        val language = if (TaallamContext.current()?.locale?.language == "en") "en" else "ar"
        val body = calendar.ical(calendar.view(ownerType, ownerId, from, to), if (language == "en") "Ta'allam" else "تعلّم", language)
        return ResponseEntity.ok()
            .contentType(MediaType("text", "calendar", StandardCharsets.UTF_8))
            .header(HttpHeaders.CONTENT_DISPOSITION, ContentDisposition.attachment().filename("taallam.ics").build().toString())
            .header(HttpHeaders.CACHE_CONTROL, "no-store")
            .body(body)
    }
}
