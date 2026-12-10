package app.taallam.addons.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import org.springframework.format.annotation.DateTimeFormat
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PatchMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.RequestParam
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import tools.jackson.databind.JsonNode
import java.time.LocalDate
import java.util.UUID

/** M34 transport. */
@RestController
@RequestMapping("/api/v1/addons/transport")
@RequiresFeature("transport")
class TransportController(private val service: TransportService) {
    @GetMapping("/routes")
    @RequiresPermission("addons:transport:view")
    fun routes(): List<RouteDto> = service.list()

    @PostMapping("/routes")
    @RequiresPermission("addons:transport:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: RouteDto): RouteDto = service.save(null, b)

    @PutMapping("/routes/{id}")
    @RequiresPermission("addons:transport:manage")
    fun update(@PathVariable id: UUID, @RequestBody b: RouteDto): RouteDto = service.save(id, b)

    @DeleteMapping("/routes/{id}")
    @RequiresPermission("addons:transport:manage")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun delete(@PathVariable id: UUID) = service.delete(id)

    @PostMapping("/routes/{id}/trips")
    @RequiresPermission("addons:transport:drive")
    @ResponseStatus(HttpStatus.CREATED)
    fun start(@PathVariable id: UUID, @RequestBody b: TripBody): TripDto = service.start(id, b)

    @PostMapping("/trips/{id}/end")
    @RequiresPermission("addons:transport:drive")
    fun end(@PathVariable id: UUID): TripDto = service.end(id)

    @PostMapping("/trips/{id}/positions")
    @RequiresPermission("addons:transport:drive")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun post(@PathVariable id: UUID, @RequestBody b: List<PositionDto>) = service.post(id, b)

    @GetMapping("/trips/{id}/positions")
    @RequiresPermission("addons:transport:view")
    fun position(@PathVariable id: UUID): LivePositionDto = service.position(id)
}

/** M34 library. */
@RestController
@RequestMapping("/api/v1/addons/library")
@RequiresFeature("library")
class LibraryController(private val service: LibraryService) {
    @GetMapping("/items")
    @RequiresPermission("addons:library:view")
    fun items(@RequestParam(required = false) q: String?, @RequestParam(required = false) cursor: String?, @RequestParam(required = false) limit: Int?): LibraryPage = service.items(q, cursor, limit)

    @PostMapping("/items")
    @RequiresPermission("addons:library:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: LibraryItemDto): LibraryItemDto = service.save(null, b)

    @PutMapping("/items/{id}")
    @RequiresPermission("addons:library:manage")
    fun update(@PathVariable id: UUID, @RequestBody b: LibraryItemDto): LibraryItemDto = service.save(id, b)

    @PostMapping("/copies/{barcode}/status")
    @RequiresPermission("addons:library:manage")
    fun copyStatus(@PathVariable barcode: String, @RequestBody b: CopyStatusBody): LibraryItemDto = service.setCopyStatus(barcode, b.status)

    @GetMapping("/loans")
    @RequiresPermission("addons:library:view")
    fun loans(@RequestParam(required = false) borrowerId: UUID?, @RequestParam(defaultValue = "false") overdue: Boolean, @RequestParam(defaultValue = "false") open: Boolean): List<LoanDto> = service.loans(borrowerId, overdue, open)

    @PostMapping("/loans")
    @RequiresPermission("addons:library:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun lend(@RequestBody b: LoanBody): LoanDto = service.lend(b)

    @PostMapping("/loans/{id}/return")
    @RequiresPermission("addons:library:manage")
    fun giveBack(@PathVariable id: UUID): LoanDto = service.giveBack(id)

    @GetMapping("/settings")
    @RequiresPermission("addons:library:view")
    fun settings(): LibrarySettingsDto = service.settings()

    @PutMapping("/settings")
    @RequiresPermission("addons:library:manage")
    fun saveSettings(@RequestBody b: LibrarySettingsDto): LibrarySettingsDto = service.saveSettings(b)
}

/** M34 inventory and point of sale. */
@RestController
@RequestMapping("/api/v1/addons")
@RequiresFeature("inventory")
class InventoryController(private val stock: StockService, private val pos: PosService) {
    @GetMapping("/inventory/products")
    @RequiresPermission("addons:inventory:view")
    fun products(): List<ProductDto> = stock.list()

    @PostMapping("/inventory/products")
    @RequiresPermission("addons:inventory:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: ProductDto): ProductDto = stock.save(null, b)

    @PutMapping("/inventory/products/{id}")
    @RequiresPermission("addons:inventory:manage")
    fun update(@PathVariable id: UUID, @RequestBody b: ProductDto): ProductDto = stock.save(id, b)

    @DeleteMapping("/inventory/products/{id}")
    @RequiresPermission("addons:inventory:manage")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun delete(@PathVariable id: UUID) = stock.delete(id)

    @PostMapping("/inventory/stock-movements")
    @RequiresPermission("addons:inventory:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun move(@RequestBody b: MovementBody): ProductDto = stock.move(b)

    @GetMapping("/pos/sales")
    @RequiresPermission("addons:pos:sell")
    fun sales(@RequestParam(required = false) @DateTimeFormat(iso = DateTimeFormat.ISO.DATE) day: LocalDate?): List<PosSaleDto> = pos.list(day)

    @PostMapping("/pos/sales")
    @RequiresPermission("addons:pos:sell")
    @ResponseStatus(HttpStatus.CREATED)
    fun sell(@RequestBody b: PosSaleDto, @RequestHeader("Idempotency-Key", required = false) key: String?): PosSaleDto = pos.sell(b, key)

    @PostMapping("/pos/sales/{id}/void")
    @RequiresPermission("addons:pos:sell")
    fun void(@PathVariable id: UUID, @RequestBody b: ReasonBody): PosSaleDto = pos.void(id, b.reason)
}

/** M34 HR. */
@RestController
@RequestMapping("/api/v1/addons/hr")
@RequiresFeature("hr")
class HrController(private val service: LeaveService) {
    @GetMapping("/leave-requests")
    @RequiresPermission("addons:hr:view")
    fun list(@RequestParam(required = false) status: String?): List<LeaveRequestDto> = service.list(status)

    @PostMapping("/leave-requests")
    @RequiresPermission("addons:hr:request")
    @ResponseStatus(HttpStatus.CREATED)
    fun request(@RequestBody b: LeaveRequestDto): LeaveRequestDto = service.request(b)

    @PostMapping("/leave-requests/{id}/review")
    @RequiresPermission("addons:hr:approve")
    fun review(@PathVariable id: UUID, @RequestBody b: LeaveDecision): LeaveRequestDto = service.review(id, b)

    @PostMapping("/leave-requests/{id}/cancel")
    @RequiresPermission("addons:hr:request")
    fun cancel(@PathVariable id: UUID): LeaveRequestDto = service.cancel(id)

    @GetMapping("/leave-balance")
    @RequiresPermission("addons:hr:view")
    fun balance(@RequestParam(required = false) staffId: UUID?, @RequestParam(required = false) year: Int?): LeaveBalanceDto = service.balance(staffId, year)

    @GetMapping("/settings")
    @RequiresPermission("addons:hr:view")
    fun settings(): HrSettingsDto = service.settings()

    @PutMapping("/settings")
    @RequiresPermission("addons:hr:approve")
    fun saveSettings(@RequestBody b: HrSettingsDto): HrSettingsDto = service.saveSettings(b)
}

/** M34 canteen. */
@RestController
@RequestMapping("/api/v1/addons/canteen")
@RequiresFeature("canteen")
class CanteenController(private val service: CanteenService, private val stock: StockService) {
    /** What the canteen sells, for the till and for a family choosing what to block. */
    @GetMapping("/products")
    @RequiresPermission("addons:canteen:view")
    fun products(): List<ProductDto> = stock.list().filter { it.category == "FOOD" }

    @GetMapping("/wallets/{studentId}")
    @RequiresPermission("addons:canteen:view")
    fun wallet(@PathVariable studentId: UUID): WalletDto = service.get(studentId)

    @PatchMapping("/wallets/{studentId}", consumes = ["application/merge-patch+json", "application/json"])
    @RequiresPermission("addons:canteen:configure")
    fun configure(@PathVariable studentId: UUID, @RequestBody patch: JsonNode): WalletDto = service.configure(studentId, patch)

    @PostMapping("/wallets/{studentId}/top-ups")
    @RequiresPermission("addons:canteen:configure")
    @ResponseStatus(HttpStatus.CREATED)
    fun topUp(@PathVariable studentId: UUID, @RequestBody b: TopUpBody): TopUpDto = service.topUp(studentId, b)

    @PostMapping("/wallets/{studentId}/deposits")
    @RequiresPermission("addons:canteen:sell")
    @ResponseStatus(HttpStatus.CREATED)
    fun deposit(@PathVariable studentId: UUID, @RequestBody b: DepositBody, @RequestHeader("Idempotency-Key", required = false) key: String?): DepositDto = service.deposit(studentId, b, key)

    @PostMapping("/card")
    @RequiresPermission("addons:canteen:sell")
    fun scan(@RequestBody b: CardBody): WalletDto = service.scan(b)

    @PostMapping("/purchases")
    @RequiresPermission("addons:canteen:sell")
    @ResponseStatus(HttpStatus.CREATED)
    fun purchase(@RequestBody b: PurchaseBody, @RequestHeader("Idempotency-Key", required = false) key: String?): PurchaseDto = service.purchase(b, key)

    @PostMapping("/purchases/{id}/void")
    @RequiresPermission("addons:canteen:sell")
    fun void(@PathVariable id: UUID, @RequestBody b: ReasonBody): PurchaseDto = service.voidPurchase(id, b.reason)
}

/** M34 events and trips. */
@RestController
@RequestMapping("/api/v1/addons/events")
@RequiresFeature("events")
class SchoolEventController(private val service: EventService) {
    @GetMapping
    @RequiresPermission("addons:events:view")
    fun list(): List<SchoolEventDto> = service.list()

    @PostMapping
    @RequiresPermission("addons:events:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: SchoolEventDto): SchoolEventDto = service.create(b)

    @PostMapping("/{id}/cancel")
    @RequiresPermission("addons:events:manage")
    fun cancel(@PathVariable id: UUID, @RequestBody b: ReasonBody): SchoolEventDto = service.cancel(id, b.reason)

    @GetMapping("/{id}/consents")
    @RequiresPermission("addons:events:manage")
    fun consents(@PathVariable id: UUID): List<ConsentDto> = service.consentsOf(id)

    @PostMapping("/{id}/consents")
    @RequiresPermission("addons:events:consent")
    @ResponseStatus(HttpStatus.CREATED)
    fun answer(@PathVariable id: UUID, @RequestBody b: ConsentBody): ConsentDto = service.answer(id, b)
}

/** M34 certificates. */
@RestController
@RequestMapping("/api/v1/addons/certificates")
@RequiresFeature("certificates")
class CertificateController(private val service: CertificateService) {
    @GetMapping
    @RequiresPermission("addons:certificates:view")
    fun list(@RequestParam(required = false) holderId: UUID?): List<CertificateDto> = service.list(holderId)

    @PostMapping
    @RequiresPermission("addons:certificates:issue")
    fun issue(@RequestBody b: IssueBody): ResponseEntity<JobView> = service.issue(b).let { ResponseEntity.accepted().header(HttpHeaders.LOCATION, "/api/v1/jobs/${it.id}").body(it) }

    @PostMapping("/{id}/revoke")
    @RequiresPermission("addons:certificates:issue")
    fun revoke(@PathVariable id: UUID, @RequestBody b: ReasonBody): CertificateDto = service.revoke(id, b.reason)

    @GetMapping("/templates")
    @RequiresPermission("addons:certificates:issue")
    fun templates(): List<CertificateTemplateDto> = service.templates()

    @PostMapping("/templates")
    @RequiresPermission("addons:certificates:issue")
    @ResponseStatus(HttpStatus.CREATED)
    fun createTemplate(@RequestBody b: CertificateTemplateDto): CertificateTemplateDto = service.saveTemplate(null, b)

    @PutMapping("/templates/{id}")
    @RequiresPermission("addons:certificates:issue")
    fun updateTemplate(@PathVariable id: UUID, @RequestBody b: CertificateTemplateDto): CertificateTemplateDto = service.saveTemplate(id, b)

    @DeleteMapping("/templates/{id}")
    @RequiresPermission("addons:certificates:issue")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun deleteTemplate(@PathVariable id: UUID) = service.deleteTemplate(id)
}

/** Anyone holding a certificate can check it. It works even if the institution later switches the add-on off. */
@RestController
@RequestMapping("/api/v1/public/certificates")
class PublicCertificateController(private val service: CertificateService) {
    @GetMapping("/{code}")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun verify(@PathVariable code: String): VerificationDto = service.verify(code)
}

/** M34 forms and surveys. */
@RestController
@RequestMapping("/api/v1/addons/forms")
@RequiresFeature("forms")
class FormController(private val service: FormService) {
    @GetMapping
    @RequiresPermission("addons:forms:view")
    fun list(): List<FormDto> = service.list()

    @PostMapping
    @RequiresPermission("addons:forms:manage")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: FormDto): FormDto = service.create(b)

    @PostMapping("/{id}/close")
    @RequiresPermission("addons:forms:manage")
    fun close(@PathVariable id: UUID): FormDto = service.close(id)

    /** Answers need `addons:forms:manage` (checked in the service): seeing a form does not mean seeing what others wrote. */
    @GetMapping("/{id}/responses")
    @RequiresPermission("addons:forms:view")
    fun responses(@PathVariable id: UUID, @RequestParam(required = false) format: String?): ResponseEntity<*> {
        val (form, report) = service.report(id)
        fun file(bytes: ByteArray, type: String, name: String) = ResponseEntity.ok().contentType(MediaType.parseMediaType(type))
            .header(HttpHeaders.CONTENT_DISPOSITION, "attachment; filename=\"$name\"").header(HttpHeaders.CACHE_CONTROL, "no-store").body(bytes)
        return when (format ?: "JSON") {
            "JSON" -> ResponseEntity.ok(report)
            "XLSX" -> file(service.xlsx(form, report), "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "responses.xlsx")
            "PDF" -> file(service.pdf(form, report), "application/pdf", "responses.pdf")
            else -> throw DomainException("unsupported-format", "Format $format is not available for form responses")
        }
    }

    @PostMapping("/{id}/responses")
    @RequiresPermission("addons:forms:respond")
    @ResponseStatus(HttpStatus.CREATED)
    fun submit(@PathVariable id: UUID, @RequestBody b: AnswersBody) = service.submit(id, b)
}

/** M34 live classes. */
@RestController
@RequestMapping("/api/v1/addons/live-classes")
@RequiresFeature("liveclass")
class LiveClassController(private val service: LiveClassService) {
    @GetMapping
    @RequiresPermission("addons:liveclass:view")
    fun list(): LiveClassList = service.list()

    @PostMapping
    @RequiresPermission("addons:liveclass:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: LiveClassBody): LiveClassDto = service.create(b)

    @DeleteMapping("/{id}")
    @RequiresPermission("addons:liveclass:create")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun cancel(@PathVariable id: UUID) = service.cancel(id)
}
