package app.taallam.booking.internal

import app.taallam.identity.IssuedTokens
import app.taallam.kernel.DomainException
import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import jakarta.servlet.http.HttpServletRequest
import org.springframework.format.annotation.DateTimeFormat
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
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
import java.time.LocalDate
import java.util.UUID

/** Public tutoring endpoints (R26.1, R26.2): the catalog and external learner signup. The tenant comes from its code. */
@RestController
@RequestMapping("/api/v1/public")
class PublicTutoringController(private val offerings: OfferingService, private val learners: LearnerService) {

    @GetMapping("/tutoring/catalog")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun catalog(
        @RequestHeader("X-Tenant-Code") tenantCode: String,
        @RequestParam(required = false) subjectId: UUID?,
        @RequestParam(required = false) gradeNodeId: UUID?,
        @RequestParam(required = false) teacherId: UUID?,
        @RequestParam(required = false) @DateTimeFormat(iso = DateTimeFormat.ISO.DATE) from: LocalDate?,
        @RequestParam(required = false) @DateTimeFormat(iso = DateTimeFormat.ISO.DATE) to: LocalDate?,
    ): List<OfferingDto> = offerings.catalog(tenantCode, subjectId, gradeNodeId, teacherId, from, to)

    @PostMapping("/learners/register")
    @RequiresPermission(RequiresPermission.PUBLIC)
    @ResponseStatus(HttpStatus.CREATED)
    fun register(@RequestBody b: RegisterLearnerBody, request: HttpServletRequest): IssuedTokens =
        learners.register(b, request.remoteAddr, request.getHeader("User-Agent")?.take(120))
}

/** M26 tutoring endpoints. */
@RestController
@RequestMapping("/api/v1/tutoring")
@RequiresFeature("tutoring")
class TutoringController(
    private val offerings: OfferingService,
    private val bookings: BookingService,
    private val learners: LearnerService,
    private val settlements: SettlementService,
) {
    @GetMapping("/offerings")
    @RequiresPermission("tutoring:offering:view")
    fun offerings(): List<OfferingDto> = offerings.list()

    @PostMapping("/offerings")
    @RequiresPermission("tutoring:offering:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: OfferingDto): OfferingDto = offerings.create(b)

    @GetMapping("/offerings/{id}")
    @RequiresPermission("tutoring:offering:view")
    fun offering(@PathVariable id: UUID): OfferingDto = offerings.get(id)

    @PutMapping("/offerings/{id}")
    @RequiresPermission("tutoring:offering:update")
    fun update(@PathVariable id: UUID, @RequestBody b: OfferingDto): OfferingDto = offerings.update(id, b) { bookings.promote(it) }

    @PostMapping("/offerings/{id}/sessions")
    @RequiresPermission("tutoring:offering:update")
    @ResponseStatus(HttpStatus.CREATED)
    fun schedule(@PathVariable id: UUID, @RequestBody b: List<SessionDto>): List<SessionDto> = offerings.schedule(id, b)

    @PostMapping("/sessions/{id}/cancel")
    @RequiresPermission("tutoring:offering:update")
    fun cancelSession(@PathVariable id: UUID): SessionDto = bookings.cancelSession(id)

    @GetMapping("/bookings")
    @RequiresPermission("tutoring:booking:view")
    fun bookings(@RequestParam(required = false) sessionId: UUID?, @RequestParam(required = false) mine: Boolean?): List<BookingDto> = bookings.list(sessionId, mine)

    @PostMapping("/bookings")
    @RequiresPermission("tutoring:booking:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun book(@RequestBody b: BookBody, @RequestHeader("Idempotency-Key", required = false) key: String?): BookingDto = bookings.book(b, key)

    @GetMapping("/bookings/{id}")
    @RequiresPermission("tutoring:booking:view")
    fun booking(@PathVariable id: UUID): BookingDto = bookings.get(id)

    @GetMapping("/bookings/{id}/qr")
    @RequiresPermission("tutoring:booking:view")
    fun code(@PathVariable id: UUID): ResponseEntity<ByteArray> {
        val payload = bookings.get(id).checkInQr ?: throw DomainException("no-code", "There is a check-in code only while the seat is confirmed")
        return ResponseEntity.ok().contentType(MediaType.IMAGE_PNG).header(HttpHeaders.CACHE_CONTROL, "private, no-store").body(CheckInCodes.png(payload))
    }

    @PostMapping("/bookings/{id}/cancel")
    @RequiresPermission("tutoring:booking:cancel")
    fun cancel(@PathVariable id: UUID): BookingDto = bookings.cancel(id)

    @PostMapping("/check-ins")
    @RequiresPermission("tutoring:booking:check-in")
    fun checkIn(@RequestBody b: CheckInBody): BookingDto = bookings.checkIn(b)

    @GetMapping("/learners/me")
    @RequiresPermission("tutoring:booking:view")
    fun me(): LearnerProfileDto = learners.profile()

    @PostMapping("/learners/me/guardian-consent")
    @RequiresPermission("tutoring:booking:create")
    fun consent(@RequestBody b: ConsentCodeBody): LearnerProfileDto = learners.confirmConsent(b)

    @PostMapping("/learners/me/guardian-consent/resend")
    @RequiresPermission("tutoring:booking:create")
    fun resend(): LearnerProfileDto = learners.resendConsent()

    @GetMapping("/settlements")
    @RequiresPermission("tutoring:settlement:view")
    fun settlements(@RequestParam(required = false) period: String?, @RequestParam(required = false) teacherId: UUID?): List<SettlementDto> = settlements.list(period, teacherId)

    @PostMapping("/settlements")
    @RequiresPermission("tutoring:settlement:create")
    @ResponseStatus(HttpStatus.ACCEPTED)
    fun generate(@RequestBody b: Map<String, String>): JobView = settlements.start(b["period"] ?: "")

    @PostMapping("/settlements/{id}/status")
    @RequiresPermission("tutoring:settlement:approve")
    fun settlementStatus(@PathVariable id: UUID, @RequestBody b: SettlementStatusBody): SettlementDto = settlements.setStatus(id, b)
}
