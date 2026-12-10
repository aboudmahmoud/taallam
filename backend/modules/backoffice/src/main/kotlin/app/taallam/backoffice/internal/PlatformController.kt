package app.taallam.backoffice.internal

import app.taallam.analytics.AnalyticsApi
import app.taallam.kernel.DomainException
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.security.RequiresPermission
import org.springframework.format.annotation.DateTimeFormat
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PatchMapping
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

data class InvoiceSettlement(val status: String)

/** M33 platform administration. */
@RestController
@RequestMapping("/api/v1/platform")
class PlatformController(
    private val onboarding: OnboardingService,
    private val plans: SubscriptionService,
    private val platform: PlatformContext,
    private val analytics: AnalyticsApi,
    private val tenants: app.taallam.tenancy.TenantAdministration,
    private val jobs: JobService,
) {
    @GetMapping("/tenants")
    @RequiresPermission("platform:tenant:view")
    fun tenants(@RequestParam(required = false) q: String?, @RequestParam(required = false) cursor: UUID?, @RequestParam(required = false) limit: Int?) = onboarding.list(q, cursor, limit)

    @GetMapping("/templates")
    @RequiresPermission("platform:tenant:view")
    fun templates(): List<TemplateDto> = onboarding.templates()

    @PostMapping("/tenants")
    @RequiresPermission("platform:tenant:create")
    @ResponseStatus(HttpStatus.ACCEPTED)
    fun onboard(@RequestBody b: TenantOnboardingDto): JobView = onboarding.start(b)

    @PatchMapping("/tenants/{id}", consumes = ["application/merge-patch+json", "application/json"])
    @RequiresPermission("platform:tenant:update")
    fun update(@PathVariable id: UUID, @RequestBody b: TenantPatch) = onboarding.update(id, b)

    @GetMapping("/tenants/{id}/feature-flags")
    @RequiresPermission("platform:tenant:view")
    fun flags(@PathVariable id: UUID): Map<String, Boolean> = onboarding.flags(id)

    @PutMapping("/tenants/{id}/feature-flags")
    @RequiresPermission("platform:flag:update")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun setFlags(@PathVariable id: UUID, @RequestBody b: Map<String, Boolean>) = onboarding.setFlags(id, b)

    @GetMapping("/plans")
    @RequiresPermission("platform:plan:view")
    fun plans(): List<PlanDto> = plans.list()

    @PostMapping("/plans")
    @RequiresPermission("platform:plan:create")
    @ResponseStatus(HttpStatus.CREATED)
    fun createPlan(@RequestBody b: PlanDto): PlanDto = plans.create(b)

    @GetMapping("/usage")
    @RequiresPermission("platform:usage:view")
    fun usage(
        @RequestParam(required = false) tenantId: UUID?,
        @RequestParam(required = false) @DateTimeFormat(iso = DateTimeFormat.ISO.DATE) from: LocalDate?,
        @RequestParam(required = false) @DateTimeFormat(iso = DateTimeFormat.ISO.DATE) to: LocalDate?,
    ): List<UsageDto> = plans.usage(tenantId, from, to)

    @GetMapping("/invoices")
    @RequiresPermission("platform:billing:view")
    fun invoices(@RequestParam(required = false) tenantId: UUID?): List<PlatformInvoiceDto> { platform.requireOperator(); return plans.invoices(tenantId) }

    @PostMapping("/invoices/{id}/settlement")
    @RequiresPermission("platform:billing:update")
    fun settle(@PathVariable id: UUID, @RequestBody b: InvoiceSettlement): PlatformInvoiceDto = plans.settle(id, b.status)

    @PostMapping("/projections/{name}/rebuild")
    @RequiresPermission("platform:ops:rebuild")
    @ResponseStatus(HttpStatus.ACCEPTED)
    fun rebuild(@PathVariable name: String, @RequestParam(required = false) tenantId: UUID?): JobView {
        platform.requireOperator()
        if (name != "analytics") throw DomainException("unknown-projection", "Unknown projection $name")
        val ids = if (tenantId != null) listOf(tenants.summary(tenantId)?.id ?: throw app.taallam.kernel.NotFoundException("Tenant", tenantId)) else tenants.list(null, null, Int.MAX_VALUE).map { it.id }
        return jobs.start("platform.rebuild") { p ->
            JobOutcome(result = mapOf("events" to ids.withIndex().sumOf { (i, id) -> analytics.rebuild(id) { }.also { p.update(100 * (i + 1) / ids.size) } }))
        }
    }
}

/** An institution's side: its subscription invoices and who from support may look inside. */
@RestController
@RequestMapping("/api/v1")
class SupportAccessController(private val support: SupportAccessService, private val plans: SubscriptionService) {
    @GetMapping("/subscription/invoices")
    @RequiresPermission("tenancy:settings:view")
    fun invoices(): List<PlatformInvoiceDto> = plans.invoices(app.taallam.platform.context.TaallamContext.require().requireTenant())

    @GetMapping("/support-access/requests")
    @RequiresPermission("tenancy:support:consent")
    fun list(): List<SupportSessionDto> = support.list()

    @PostMapping("/support-access/requests")
    @RequiresPermission("platform:support:request")
    @ResponseStatus(HttpStatus.CREATED)
    fun request(@RequestBody b: SupportRequestBody): SupportSessionDto = support.request(b)

    @PostMapping("/support-access/requests/{id}/decision")
    @RequiresPermission("tenancy:support:consent")
    fun decide(@PathVariable id: UUID, @RequestBody b: SupportDecision): SupportSessionDto = support.decide(id, b)

    @PostMapping("/support-access/requests/{id}/revoke")
    @RequiresPermission("tenancy:support:consent")
    fun revoke(@PathVariable id: UUID): SupportSessionDto = support.revoke(id)

    @PostMapping("/support-access/requests/{id}/token")
    @RequiresPermission("platform:support:request")
    fun open(@PathVariable id: UUID) = support.open(id)
}
