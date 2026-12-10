package app.taallam.finance.internal

import app.taallam.kernel.DomainException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.RequiresPermission
import jakarta.servlet.http.HttpServletRequest
import org.springframework.context.event.EventListener
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.MediaType
import org.springframework.http.ResponseEntity
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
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
import tools.jackson.databind.json.JsonMapper
import java.net.URI
import java.time.LocalDate
import java.util.UUID

data class FinanceSettingsDto(val lateFee: MoneyDto, val lateFeeGraceDays: Int, val reminderDaysBefore: Int, val receiptFooter: String? = null)

data class SendReceiptBody(val channels: List<String>? = null)

@RestController
@RequestMapping("/api/v1")
class FinanceController(
    private val fees: FeeService,
    private val billing: Billing,
    private val payments: PaymentService,
    private val online: OnlinePayments,
    private val documents: ReceiptDocuments,
    private val backOffice: BackOfficeService,
    private val reports: FinanceReports,
    private val exporter: ReportExporter,
    private val settings: FinanceSettingsService,
    private val notifier: ReceiptNotifier,
    private val jobs: JobService,
) {
    // ---- fees ----

    @GetMapping("/fee-items")
    @RequiresPermission("finance:fee:view")
    fun feeItems() = fees.listItems()

    @PostMapping("/fee-items")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:fee:create")
    fun createFeeItem(@RequestBody b: FeeItemDto) = fees.createItem(b)

    @GetMapping("/fee-structures")
    @RequiresPermission("finance:fee:view")
    fun structures(@RequestParam(required = false) academicYearId: UUID?) = fees.listStructures(academicYearId)

    @PostMapping("/fee-structures")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:fee:create")
    fun createStructure(@RequestBody b: FeeStructureDto) = fees.createStructure(b)

    @PostMapping("/fee-structures/{id}/assign")
    @RequiresPermission("finance:fee:assign")
    fun assign(@PathVariable id: UUID, @RequestBody b: AssignBody): ResponseEntity<JobView> {
        val job = fees.assign(id, b)
        return ResponseEntity.accepted().location(URI.create("/api/v1/jobs/${job.id}")).body(jobs.get(job.id))
    }

    @GetMapping("/discount-rules")
    @RequiresPermission("finance:discount:view")
    fun rules() = fees.listRules()

    @PostMapping("/discount-rules")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:discount:create")
    fun createRule(@RequestBody b: DiscountRuleDto) = fees.createRule(b)

    @GetMapping("/discount-grants")
    @RequiresPermission("finance:discount:view")
    fun grants(@RequestParam(required = false) status: GrantStatus?) = fees.listGrants(status)

    @PostMapping("/discount-grants")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:discount:create")
    fun requestGrant(@RequestBody b: DiscountGrantDto) = fees.requestGrant(b)

    @PostMapping("/discount-grants/{id}/review")
    @RequiresPermission("finance:discount:approve")
    fun reviewGrant(@PathVariable id: UUID, @RequestBody b: ReviewDecision) = fees.reviewGrant(id, b)

    // ---- invoices and ledger ----

    @GetMapping("/students/{id}/ledger")
    @RequiresPermission("finance:ledger:view")
    fun ledger(@PathVariable id: UUID) = billing.ledgerOf(id)

    @GetMapping("/invoices")
    @RequiresPermission("finance:invoice:view")
    fun invoices(
        @RequestParam(required = false) studentId: UUID?,
        @RequestParam(required = false) status: InvoiceStatus?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(required = false) limit: Int?,
    ) = billing.list(studentId, status, cursor, limit)

    @PostMapping("/invoices")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:invoice:create")
    fun createInvoice(@RequestBody b: InvoiceDto) = billing.createAdHoc(b)

    // ---- payments ----

    @GetMapping("/payments")
    @RequiresPermission("finance:payment:view")
    fun payments(
        @RequestParam(required = false) studentId: UUID?,
        @RequestParam(required = false) shiftId: UUID?,
        @RequestParam(required = false) from: LocalDate?,
        @RequestParam(required = false) to: LocalDate?,
        @RequestParam(required = false) cursor: String?,
        @RequestParam(required = false) limit: Int?,
    ) = payments.list(studentId, shiftId, from, to, cursor, limit)

    @PostMapping("/payments")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:payment:collect")
    fun record(@RequestBody b: PaymentDto, @RequestHeader("Idempotency-Key", required = false) key: String?) = payments.record(b, key)

    @GetMapping("/payment-gateways")
    @RequiresPermission("finance:payment:pay-online")
    fun gateways() = online.gateways()

    @PostMapping("/payments/online")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:payment:pay-online")
    fun payOnline(@RequestBody b: OnlineBody, @RequestHeader("Idempotency-Key", required = false) key: String?) = online.start(b, key)

    /** Public, authenticated by the gateway's signature (x-permission public-signed). */
    @PostMapping("/payments/webhooks/{gateway}")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun webhook(@PathVariable gateway: String, @RequestBody body: String, request: HttpServletRequest): ResponseEntity<Void> {
        val query = request.parameterMap.mapValues { it.value.firstOrNull().orEmpty() }
        val headers = request.headerNames.toList().associate { it.lowercase() to request.getHeader(it) }
        return if (online.webhook(gateway, body, query, headers)) ResponseEntity.ok().build() else ResponseEntity.status(HttpStatus.UNAUTHORIZED).build()
    }

    @PostMapping("/payments/{id}/reversals")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:payment:reverse-request")
    fun requestReversal(@PathVariable id: UUID, @RequestBody b: ReversalBody) = payments.requestReversal(id, b)

    @GetMapping("/payment-reversals")
    @RequiresPermission("finance:payment:view")
    fun reversals(@RequestParam(required = false) status: ReversalStatus?) = payments.listReversals(status)

    @PostMapping("/payment-reversals/{id}/review")
    @RequiresPermission("finance:payment:reverse-approve")
    fun reviewReversal(@PathVariable id: UUID, @RequestBody b: ReviewDecision) = payments.reviewReversal(id, b)

    @GetMapping("/receipts/{id}")
    @RequiresPermission("finance:payment:view")
    fun receipt(@PathVariable id: UUID, @RequestParam(required = false) layout: String?): ResponseEntity<ByteArray> {
        val content = documents.content(id)
        return when (layout ?: "A4") {
            "A4" -> file(documents.a4(content), MediaType.APPLICATION_PDF, "${content.number}.pdf")
            "THERMAL_80MM" -> file(documents.thermal(content), MediaType.IMAGE_PNG, "${content.number}.png")
            else -> throw DomainException("invalid-layout", "Unknown layout $layout")
        }
    }

    @PostMapping("/receipts/{id}/send")
    @ResponseStatus(HttpStatus.ACCEPTED)
    @RequiresPermission("finance:payment:collect")
    fun sendReceipt(@PathVariable id: UUID, @RequestBody(required = false) b: SendReceiptBody?) = notifier.resend(id)

    @PostMapping("/receipt-blocks")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:payment:collect")
    fun reserveBlock(@RequestBody b: BlockBody) = payments.reserveBlock(b)

    // ---- cashier shifts ----

    @GetMapping("/cashier-shifts")
    @RequiresPermission("finance:shift:view")
    fun shifts(@RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?, @RequestParam(required = false) branchId: UUID?) =
        payments.listShifts(from, to, branchId)

    @PostMapping("/cashier-shifts")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:shift:operate")
    fun openShift(@RequestBody b: OpenShiftBody) = payments.openShift(b)

    @PostMapping("/cashier-shifts/{id}/close")
    @RequiresPermission("finance:shift:operate")
    fun closeShift(@PathVariable id: UUID, @RequestBody b: CloseShiftBody) = payments.closeShift(id, b)

    // ---- back office ----

    @GetMapping("/exchange-rates")
    @RequiresPermission("finance:exchange-rate:view")
    fun rates() = backOffice.listRates()

    @PostMapping("/exchange-rates")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:exchange-rate:update")
    fun createRate(@RequestBody b: ExchangeRateDto) = backOffice.createRate(b)

    @GetMapping("/expense-categories")
    @RequiresPermission("finance:expense:view")
    fun categories() = backOffice.listCategories()

    @PostMapping("/expense-categories")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:expense:create")
    fun createCategory(@RequestBody b: ExpenseCategoryDto) = backOffice.createCategory(b)

    @GetMapping("/expenses")
    @RequiresPermission("finance:expense:view")
    fun expenses(@RequestParam(required = false) from: LocalDate?, @RequestParam(required = false) to: LocalDate?) = backOffice.listExpenses(from, to)

    @PostMapping("/expenses")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:expense:create")
    fun createExpense(@RequestBody b: ExpenseDto) = backOffice.createExpense(b)

    @PostMapping("/expenses/{id}/review")
    @RequiresPermission("finance:expense:approve")
    fun reviewExpense(@PathVariable id: UUID, @RequestBody b: ReviewDecision) = backOffice.reviewExpense(id, b)

    @GetMapping("/payroll-runs")
    @RequiresPermission("finance:payroll:view")
    fun payrollRuns() = backOffice.listRuns()

    @PostMapping("/payroll-runs")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("finance:payroll:create")
    fun preparePayroll(@RequestBody b: PayrollBody) = backOffice.prepare(b)

    @PostMapping("/payroll-runs/{id}/workflow")
    @RequiresPermission("finance:payroll:approve")
    fun payrollWorkflow(@PathVariable id: UUID, @RequestBody b: PayrollAction) = backOffice.transition(id, b)

    @GetMapping("/finance/settings")
    @RequiresPermission("finance:fee:view")
    fun getSettings() = settings.get()

    @PutMapping("/finance/settings")
    @RequiresPermission("finance:fee:create")
    fun putSettings(@RequestBody b: FinanceSettingsDto) = settings.put(b)

    // ---- reports ----

    @GetMapping("/finance/reports/{report}")
    @RequiresPermission("finance:report:view")
    fun report(
        @PathVariable report: String,
        @RequestParam(required = false) from: LocalDate?,
        @RequestParam(required = false) to: LocalDate?,
        @RequestParam(required = false) branchId: UUID?,
        @RequestParam(required = false) groupBy: String?,
        @RequestParam(required = false) format: String?,
    ): ResponseEntity<*> {
        val data = reports.build(report, from, to, branchId, groupBy)
        val english = TaallamContext.require().locale.language == "en"
        return when (format ?: "JSON") {
            "JSON" -> ResponseEntity.ok(data)
            "XLSX" -> file(exporter.xlsx(report, data, english), MediaType.parseMediaType("application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"), "$report.xlsx")
            "PDF" -> file(exporter.pdf(report, data), MediaType.APPLICATION_PDF, "$report.pdf")
            else -> throw DomainException("unsupported-format", "Format $format is not available for finance reports")
        }
    }

    private fun file(bytes: ByteArray, type: MediaType, name: String): ResponseEntity<ByteArray> = ResponseEntity.ok()
        .contentType(type).header(HttpHeaders.CONTENT_DISPOSITION, "attachment; filename=\"$name\"").header(HttpHeaders.CACHE_CONTROL, "no-store").body(bytes)
}

@Component
@Transactional
class FinanceSettingsService(private val repo: FinanceSettingRepository, private val calendar: FinanceCalendar, private val audit: AuditTrail) {
    @Transactional(readOnly = true)
    fun get(): FinanceSettingsDto = (repo.findFirstByDeletedAtIsNull() ?: FinanceSetting()).dto()

    fun put(b: FinanceSettingsDto): FinanceSettingsDto {
        if (b.lateFee.amountMinor < 0 || b.lateFeeGraceDays !in 0..365 || b.reminderDaysBefore !in 0..60) throw DomainException("invalid-settings", "Values are out of range")
        if (b.lateFee.currency != calendar.currency()) throw DomainException("currency-mismatch", "The late fee must be in ${calendar.currency()}")
        val s = repo.findFirstByDeletedAtIsNull() ?: FinanceSetting()
        s.lateFeeMinor = b.lateFee.amountMinor
        s.lateFeeGraceDays = b.lateFeeGraceDays
        s.reminderDaysBefore = b.reminderDaysBefore
        s.receiptFooter = b.receiptFooter?.trim()?.take(200)
        repo.save(s)
        audit.record("finance.settings.update", "FinanceSetting", s.id, after = mapOf("lateFee" to s.lateFeeMinor, "grace" to s.lateFeeGraceDays))
        return s.dto()
    }

    private fun FinanceSetting.dto() = FinanceSettingsDto(MoneyDto.of(lateFeeMinor, calendar.currency()), lateFeeGraceDays, reminderDaysBefore, receiptFooter)
}

/** Tells the student's guardians about each receipt (finance.payment-posted) and on request. */
@Component
class ReceiptNotifier(
    private val tx: TenantTransactions,
    private val consumed: ConsumedEvents,
    private val receipts: ReceiptRepository,
    private val payments: PaymentRepository,
    private val people: PeopleApi,
    private val notifications: NotificationApi,
    private val access: FinanceAccess,
    private val json: JsonMapper,
) {
    @EventListener(condition = "#message.eventType == 'finance.payment-posted'")
    fun on(message: OutboxMessage) {
        val paymentId = UUID.fromString(json.readTree(message.payload).get("paymentId").asString())
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("finance.receipt-notifier", message.eventId)) return@asSystem
            receipts.findByPaymentId(paymentId)?.let { send(it, "receipt:${it.id}") }
        }
    }

    @Transactional
    fun resend(receiptId: UUID): Map<String, Any> {
        val r = receipts.findById(receiptId).orElseThrow { app.taallam.kernel.NotFoundException("Receipt", receiptId) }
        val p = payments.findById(r.paymentId).get()
        if (!access.visible(p.studentId, p.branchId)) throw app.taallam.kernel.NotFoundException("Receipt", receiptId)
        return mapOf("queued" to send(r, "receipt:${r.id}:${UUID.randomUUID()}"))
    }

    private fun send(r: Receipt, dedup: String): Int {
        val p = payments.findById(r.paymentId).get()
        val users = people.guardianUsers(listOf(p.studentId))[p.studentId].orEmpty().ifEmpty { listOfNotNull(access.external(p.studentId)?.userId) }
        if (users.isEmpty()) return 0
        return notifications.notify(
            NotificationRequest(
                users, "finance.receipt-issued", NotificationCategory.FINANCE,
                mapOf("receiptNumber" to r.number, "amount" to Signatures.major(p.amountMinor), "currency" to p.currency),
                dedup, "taallam://students/${p.studentId}/fees",
            ),
        )
    }
}
