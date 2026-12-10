package app.taallam.tenancy

import app.taallam.kernel.LocalizedText
import app.taallam.tenancy.domain.InstitutionType
import app.taallam.tenancy.domain.TenantSettings
import java.util.UUID

/** Public interface of the tenancy module for other modules. */
interface TenancyApi {
    fun findTenantIdByCode(code: String): UUID?
    fun tenantInfo(tenantId: UUID): TenantInfo?

    /** Every tenant that is not suspended or deleted, for background workers that sweep tenant data. */
    fun activeTenantIds(): List<UUID>
    fun branchIds(): List<UUID>
    fun branches(): List<BranchInfo>
    fun featureFlags(): Map<String, Boolean>
    fun provision(request: ProvisionTenant): TenantInfo

    companion object {
        /** The reserved tenant whose users are the platform's operators. No institution can take this code. */
        const val PLATFORM_CODE = "taallam-platform"
    }
}

/** A tenant as the platform console lists it. */
data class TenantSummary(
    val id: UUID, val code: String, val name: LocalizedText, val institutionType: InstitutionType, val status: String, val deployment: String,
    val planKey: String?, val createdAt: java.time.Instant, val version: Long,
)

/** Changes a platform operator makes to institutions (M33). The caller checks the operator's permissions. */
interface TenantAdministration {
    /** Institutions by creation, newest first, after [cursor] (a tenant id); the platform's own tenant is left out. */
    fun list(q: String?, cursor: UUID?, limit: Int): List<TenantSummary>
    fun summary(tenantId: UUID): TenantSummary?

    /** ACTIVE, SUSPENDED (nobody can sign in) or ARCHIVED. */
    fun setStatus(tenantId: UUID, status: String)
    fun setPlan(tenantId: UUID, planKey: String)
    fun setFlags(tenantId: UUID, values: Map<String, Boolean>)
    fun flags(tenantId: UUID): Map<String, Boolean>

    /** Every module key a plan can include. */
    fun features(): List<String>
}

/**
 * Fills a newly onboarded institution from its type's template (R33.1). Each module seeds its own part from its
 * [section] of the template, in [order], inside one transaction of the tenant. Must skip what already exists.
 */
interface InstitutionSeeder {
    val section: String
    val order: Int
    fun seed(part: tools.jackson.databind.JsonNode, branchId: UUID)
}

enum class UsageMetric { ACTIVE_STUDENTS, ACTIVE_USERS, STORAGE_BYTES, SMS_SENT, PDF_RENDERED }

/** A module's part of a tenant's daily usage (R33.2). Called in the tenant's context; counts only, never personal data. */
fun interface UsageMeter {
    fun measure(day: java.time.LocalDate): Map<UsageMetric, Long>
}

data class BranchInfo(val id: UUID, val code: String, val name: LocalizedText)

data class TenantInfo(
    val id: UUID,
    val code: String,
    val name: LocalizedText,
    val institutionType: InstitutionType,
    val status: String,
    val settings: TenantSettings,
)

data class ProvisionTenant(
    val code: String,
    val name: LocalizedText,
    val institutionType: InstitutionType,
    val ownerName: String,
    val ownerPhone: String,
    val ownerEmail: String?,
    val firstBranchName: LocalizedText,
    val settings: TenantSettings = TenantSettings(),
    val planKey: String? = null,
)
