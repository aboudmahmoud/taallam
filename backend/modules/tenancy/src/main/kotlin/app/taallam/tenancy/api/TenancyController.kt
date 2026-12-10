package app.taallam.tenancy.api

import app.taallam.kernel.LocalizedText
import app.taallam.platform.security.RequiresPermission
import app.taallam.tenancy.application.TenancyService
import app.taallam.tenancy.domain.Branch
import app.taallam.tenancy.domain.Tenant
import app.taallam.tenancy.domain.TenantSettings
import jakarta.validation.Valid
import jakarta.validation.constraints.NotBlank
import jakarta.validation.constraints.Pattern
import org.springframework.http.HttpStatus
import org.springframework.http.ResponseEntity
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PatchMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.util.UUID

data class TenantView(
    val id: UUID, val code: String, val name: LocalizedText, val institutionType: String, val status: String,
    val deployment: String, val settings: TenantSettings, val planKey: String?, val version: Long,
)

data class TenantUpdate(val name: LocalizedText?, val settings: TenantSettings)

data class BrandingView(
    val tenantCode: String, val name: LocalizedText, val primaryColor: String, val secondaryColor: String,
    val defaultLocale: String, val loginMethods: List<String>, val logoFileId: UUID?, val timeZone: String,
)

data class BranchWrite(
    @field:NotBlank @field:Pattern(regexp = "^[A-Za-z0-9_-]{1,20}$") val code: String,
    val name: LocalizedText,
    val address: LocalizedText? = null,
    val phone: String? = null,
)

data class BranchView(val id: UUID, val code: String, val name: LocalizedText, val address: LocalizedText?, val phone: String?, val version: Long)

/** Parses `If-Match: "3"` or `3` into a version. */
fun parseIfMatch(value: String?): Long? = value?.trim()?.removePrefix("W/")?.trim('"')?.toLongOrNull()

@RestController
@RequestMapping("/api/v1")
class TenancyController(private val service: TenancyService) {

    @GetMapping("/tenant")
    @RequiresPermission("tenancy:settings:view")
    fun getTenant(): ResponseEntity<TenantView> = service.currentTenant().toView().let { ResponseEntity.ok().eTag("\"${it.version}\"").body(it) }

    @PatchMapping("/tenant")
    @RequiresPermission("tenancy:settings:update")
    fun updateTenant(@RequestHeader("If-Match", required = false) ifMatch: String?, @RequestBody body: TenantUpdate): TenantView =
        service.updateSettings(body.name, body.settings, parseIfMatch(ifMatch)).toView()

    @GetMapping("/public/tenants/{code}/branding")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun branding(@PathVariable code: String): BrandingView {
        val id = service.findTenantIdByCode(code) ?: throw app.taallam.kernel.NotFoundException("Tenant", code)
        val t = service.tenantInfo(id)!!
        return BrandingView(t.code, t.name, t.settings.primaryColor, t.settings.secondaryColor, t.settings.defaultLocale, t.settings.loginMethods, t.settings.logoFileId, t.settings.timeZone)
    }

    @GetMapping("/branches")
    @RequiresPermission("tenancy:branch:view")
    fun branches(): List<BranchView> = service.listBranches().map { it.toView() }

    @PostMapping("/branches")
    @ResponseStatus(HttpStatus.CREATED)
    @RequiresPermission("tenancy:branch:create")
    fun createBranch(@Valid @RequestBody body: BranchWrite): BranchView =
        service.createBranch(body.code, body.name, body.address, body.phone).toView()

    @PutMapping("/branches/{id}")
    @RequiresPermission("tenancy:branch:update")
    fun updateBranch(@PathVariable id: UUID, @RequestHeader("If-Match", required = false) ifMatch: String?, @Valid @RequestBody body: BranchWrite): BranchView =
        service.updateBranch(id, body.code, body.name, body.address, body.phone, parseIfMatch(ifMatch)).toView()

    @GetMapping("/feature-flags")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun featureFlags(): Map<String, Boolean> = service.effectiveFlags()

    private fun Tenant.toView() = TenantView(id, code, name, institutionType.name, status.name, deployment.name, settings, planKey, version)
    private fun Branch.toView() = BranchView(id, code, name, address, phone, version)
}
