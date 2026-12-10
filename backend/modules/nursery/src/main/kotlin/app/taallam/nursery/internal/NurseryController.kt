package app.taallam.nursery.internal

import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import org.springframework.format.annotation.DateTimeFormat
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.time.LocalDate
import java.util.UUID

data class SendBody(val day: LocalDate, val classId: UUID? = null)
data class CodeBody(val studentId: UUID)

/** M31 nursery mode. */
@RestController
@RequestMapping("/api/v1/nursery")
@RequiresFeature("nursery")
class NurseryController(private val reports: ReportService, private val pickups: PickupService, private val milestones: MilestoneService) {
    @GetMapping("/daily-reports")
    @RequiresPermission("nursery:daily-report:view")
    fun list(
        @RequestParam(required = false) classId: UUID?, @RequestParam(required = false) studentId: UUID?,
        @RequestParam(required = false) @DateTimeFormat(iso = DateTimeFormat.ISO.DATE) day: LocalDate?,
    ): List<DailyReportDto> = reports.list(classId, studentId, day)

    @PostMapping("/daily-reports")
    @RequiresPermission("nursery:daily-report:update")
    fun save(@RequestBody b: DailyReportDto): DailyReportDto = reports.save(b)

    @PostMapping("/daily-reports/send")
    @RequiresPermission("nursery:daily-report:publish")
    @ResponseStatus(HttpStatus.ACCEPTED)
    fun send(@RequestBody b: SendBody): Map<String, Int> = mapOf("sent" to reports.send(b.day, b.classId))

    @GetMapping("/settings")
    @RequiresPermission("nursery:daily-report:view")
    fun settings(): NurserySettingsDto = reports.settings()

    @PutMapping("/settings")
    @RequiresPermission("tenancy:settings:update")
    fun saveSettings(@RequestBody b: NurserySettingsDto): NurserySettingsDto = reports.saveSettings(b)

    @GetMapping("/incidents")
    @RequiresPermission("nursery:daily-report:view")
    fun incidents(@RequestParam studentId: UUID): List<IncidentDto> = reports.incidents(studentId)

    @PostMapping("/incidents")
    @RequiresPermission("nursery:daily-report:update")
    @ResponseStatus(HttpStatus.CREATED)
    fun incident(@RequestBody b: IncidentDto): IncidentDto = reports.incident(b)

    @GetMapping("/milestones")
    @RequiresPermission("nursery:milestone:view")
    fun milestones(@RequestParam(required = false) studentId: UUID?): List<SkillAreaDto> = milestones.progress(studentId)

    @PostMapping("/milestones")
    @RequiresPermission("nursery:milestone:update")
    @ResponseStatus(HttpStatus.CREATED)
    fun rate(@RequestBody b: RateBody) = milestones.rate(b)

    @GetMapping("/pickup-authorizations")
    @RequiresPermission("nursery:pickup:view")
    fun authorizations(@RequestParam studentId: UUID): List<AuthorizationDto> = pickups.list(studentId)

    @PostMapping("/pickup-authorizations")
    @RequiresPermission("nursery:pickup:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun authorize(@RequestBody b: AuthorizationDto): AuthorizationDto = pickups.add(b)

    @DeleteMapping("/pickup-authorizations/{id}")
    @RequiresPermission("nursery:pickup:manage")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun revoke(@PathVariable id: UUID) = pickups.revoke(id)

    @PostMapping("/pickup-authorizations/{id}/code")
    @RequiresPermission("nursery:pickup:view")
    @ResponseStatus(HttpStatus.CREATED)
    fun code(@PathVariable id: UUID, @RequestBody b: CodeBody): PickupCodeDto = pickups.sendCode(b.studentId, id)

    @GetMapping("/pickups")
    @RequiresPermission("nursery:pickup:verify")
    fun today(@RequestParam(required = false) @DateTimeFormat(iso = DateTimeFormat.ISO.DATE) day: LocalDate?): List<PickupDto> = pickups.pickups(day)

    @PostMapping("/pickups")
    @RequiresPermission("nursery:pickup:verify")
    @ResponseStatus(HttpStatus.CREATED)
    fun verify(@RequestBody b: PickupBody): PickupDto = pickups.verify(b)
}
