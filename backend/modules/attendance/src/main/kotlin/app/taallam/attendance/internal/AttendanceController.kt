package app.taallam.attendance.internal

import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PatchMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

data class ScanBody(val qrPayload: String, val scannedAt: Instant, val direction: Direction? = null)

data class StaffCheckBody(val staffId: UUID? = null, val direction: Direction, val at: Instant? = null, val qrPayload: String? = null)

@RestController
@RequestMapping("/api/v1")
class AttendanceController(private val service: AttendanceService) {
    @GetMapping("/attendance/sessions")
    @RequiresPermission("attendance:record:view")
    fun sessions(@RequestParam(required = false) classId: UUID?, @RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?) =
        service.list(classId, from, to)

    @PostMapping("/attendance/sessions")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("attendance:record:create")
    fun submit(@RequestBody b: SessionDto) = service.submit(b)

    @PatchMapping("/attendance/records/{id}", consumes = ["application/merge-patch+json", "application/json"])
    @RequiresPermission("attendance:record:update")
    fun update(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody b: RecordPatch) =
        service.update(id, b, ifMatch)

    @PostMapping("/attendance/scan")
    @RequiresPermission("attendance:record:scan")
    fun scan(@RequestBody b: ScanBody) = service.scan(b.qrPayload, b.scannedAt, b.direction)

    @PostMapping("/attendance/excuses")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("attendance:excuse:create")
    fun excuse(@RequestBody b: ExcuseDto) = service.submitExcuse(b)

    @GetMapping("/attendance/summary")
    @RequiresPermission("attendance:record:view")
    fun summary(
        @RequestParam(required = false) studentId: UUID?,
        @RequestParam(required = false) classId: UUID?,
        @RequestParam(required = false) from: LocalDate?,
        @RequestParam(required = false) to: LocalDate?,
    ) = service.summary(studentId, classId, from, to)

    @GetMapping("/staff-attendance")
    @RequiresPermission("attendance:staff:view")
    fun staff(@RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?, @RequestParam(required = false) branchId: UUID?) =
        service.staffList(from, to, branchId)

    @PostMapping("/staff-attendance")
    @RequiresPermission("attendance:staff:check")
    fun staffCheck(@RequestBody b: StaffCheckBody) = service.staffCheck(b.staffId, b.direction, b.at, b.qrPayload)
}
