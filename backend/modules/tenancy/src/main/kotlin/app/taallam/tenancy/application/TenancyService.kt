package app.taallam.tenancy.application

import app.taallam.kernel.ConflictException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.FeatureFlags
import app.taallam.platform.security.TenantCodeResolver
import app.taallam.tenancy.ProvisionTenant
import app.taallam.tenancy.TenancyApi
import app.taallam.tenancy.TenantAdministration
import app.taallam.tenancy.TenantSummary
import app.taallam.tenancy.TenantInfo
import app.taallam.tenancy.domain.Branch
import app.taallam.tenancy.domain.FeatureFlag
import app.taallam.tenancy.domain.Features
import app.taallam.tenancy.domain.Tenant
import app.taallam.tenancy.domain.TenantProvisioned
import app.taallam.tenancy.domain.TenantSettings
import app.taallam.tenancy.domain.TenantStatus
import app.taallam.tenancy.infrastructure.BranchRepository
import app.taallam.tenancy.infrastructure.FeatureFlagRepository
import app.taallam.tenancy.infrastructure.TenantRepository
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap

@Service
class TenancyService(
    private val tenants: TenantRepository,
    private val branches: BranchRepository,
    private val flags: FeatureFlagRepository,
    private val outbox: OutboxWriter,
    private val audit: AuditTrail,
    private val tx: TenantTransactions,
) : TenancyApi, TenantAdministration, FeatureFlags, TenantCodeResolver {

    private val codeCache = ConcurrentHashMap<String, UUID>()

    override fun findTenantIdByCode(code: String): UUID? =
        codeCache[code] ?: tenants.findByCode(code.lowercase())?.id?.also { codeCache[code] = it }

    override fun tenantIdFor(code: String): UUID? = findTenantIdByCode(code)

    @Transactional(readOnly = true)
    override fun activeTenantIds(): List<UUID> = tenants.findAll().filter { it.deletedAt == null && it.status.name == "ACTIVE" }.map { it.id }

    @Transactional(readOnly = true)
    override fun tenantInfo(tenantId: UUID): TenantInfo? = tenants.findById(tenantId).orElse(null)?.toInfo()

    @Transactional(readOnly = true)
    override fun branchIds(): List<UUID> = branches.findAllByDeletedAtIsNullOrderByCode().map { it.id }

    override fun branches(): List<app.taallam.tenancy.BranchInfo> =
        branches.findAllByDeletedAtIsNullOrderByCode().map { app.taallam.tenancy.BranchInfo(it.id, it.code, it.name) }

    /**
     * Two transactions, because Hibernate fixes the tenant of a session when it opens: the tenant row is created
     * first (status PROVISIONING), then branch, flags, activation and the TenantProvisioned event in the new tenant.
     * If the second step fails the tenant stays PROVISIONING and [provision] can be called again with the same code.
     */
    override fun provision(request: ProvisionTenant): TenantInfo {
        val tenantId = tx.newTransaction {
            val existing = tenants.findByCode(request.code)
            when {
                existing == null -> tenants.save(
                    Tenant(code = request.code, name = request.name, institutionType = request.institutionType, settings = request.settings, planKey = request.planKey),
                ).id
                existing.status == TenantStatus.PROVISIONING -> existing.id
                else -> throw ConflictException("tenant-code-taken", "Tenant code ${request.code} is taken")
            }
        }
        return tx.asSystem(tenantId, TaallamContext.current()?.userId) {
            val tenant = tenants.findById(tenantId).orElseThrow()
            val branch = branches.findAllByDeletedAtIsNullOrderByCode().firstOrNull { it.code == "main" }
                ?: branches.save(Branch(code = "main", name = request.firstBranchName))
            val existingFlags = flags.findAllByOrderByFlagKey().map { it.flagKey }.toSet()
            Features.defaultsFor(request.institutionType).filterKeys { it !in existingFlags }.forEach { (k, v) -> flags.save(FeatureFlag(k, v)) }
            tenant.activate()
            tenants.save(tenant)
            outbox.append(
                TenantProvisioned(
                    tenantId = tenant.id, code = tenant.code, institutionType = tenant.institutionType,
                    ownerName = request.ownerName, ownerPhone = request.ownerPhone, ownerEmail = request.ownerEmail, firstBranchId = branch.id,
                ),
            )
            audit.record("tenant.provisioned", "Tenant", tenant.id, after = mapOf("code" to tenant.code, "type" to tenant.institutionType.name))
            tenant.toInfo()
        }
    }

    @Transactional(readOnly = true)
    fun currentTenant(): Tenant = tenants.findById(TaallamContext.require().requireTenant()).orElseThrow { NotFoundException("Tenant", "current") }

    @Transactional
    fun updateSettings(name: LocalizedText?, settings: TenantSettings, expectedVersion: Long?): Tenant {
        val tenant = currentTenant()
        if (expectedVersion != null && expectedVersion != tenant.version) throw org.springframework.dao.OptimisticLockingFailureException("stale")
        val before = tenant.settings
        name?.let { tenant.name = it }
        tenant.settings = settings
        audit.record("tenant.settings-updated", "Tenant", tenant.id, before = mapOf("settings" to before.toString()), after = mapOf("settings" to settings.toString()))
        return tenants.saveAndFlush(tenant)
    }

    @Transactional(readOnly = true)
    fun listBranches(): List<Branch> = branches.findAllByDeletedAtIsNullOrderByCode()

    @Transactional
    fun createBranch(code: String, name: LocalizedText, address: LocalizedText?, phone: String?): Branch {
        if (branches.existsByCodeAndDeletedAtIsNull(code)) throw ConflictException("branch-code-taken", "Branch code $code already exists")
        val b = branches.save(Branch(code, name, address, phone))
        audit.record("branch.created", "Branch", b.id, after = mapOf("code" to code))
        return b
    }

    @Transactional
    fun updateBranch(id: UUID, code: String, name: LocalizedText, address: LocalizedText?, phone: String?, expectedVersion: Long?): Branch {
        val b = branches.findById(id).filter { !it.isDeleted }.orElseThrow { NotFoundException("Branch", id) }
        if (expectedVersion != null && expectedVersion != b.version) throw org.springframework.dao.OptimisticLockingFailureException("stale")
        b.code = code; b.name = name; b.address = address; b.phone = phone
        return branches.saveAndFlush(b)
    }

    @Transactional(readOnly = true)
    override fun featureFlags(): Map<String, Boolean> = effectiveFlags()

    @Transactional(readOnly = true)
    fun effectiveFlags(): Map<String, Boolean> {
        val stored = flags.findAllByOrderByFlagKey().associate { it.flagKey to it.enabled }
        return Features.ALL.associateWith { stored[it] ?: false }
    }

    @Transactional
    fun setFlags(values: Map<String, Boolean>) {
        values.forEach { (k, v) ->
            require(k in Features.ALL) { "Unknown feature $k" }
            val flag = flags.findByFlagKey(k) ?: FeatureFlag(k, v)
            flag.enabled = v
            flags.save(flag)
        }
        audit.record("tenant.flags-updated", "Tenant", TaallamContext.require().tenantId, after = values)
    }

    override fun isEnabled(feature: String): Boolean {
        if (TaallamContext.tenantIdOrNull() == null) return true
        return effectiveFlags()[feature] ?: true
    }

    // ---- platform console ----

    @Transactional(readOnly = true)
    override fun list(q: String?, cursor: UUID?, limit: Int): List<TenantSummary> {
        val needle = q?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }
        // Ids are time-ordered (UUIDv7), so newest first is by id. A platform has thousands of institutions at most.
        return tenants.findAll().asSequence()
            .filter { it.deletedAt == null && it.code != TenancyApi.PLATFORM_CODE && (cursor == null || it.id.toString() < cursor.toString()) }
            .filter { t -> needle == null || needle in t.code || needle in t.name.ar.lowercase() || t.name.en?.lowercase()?.contains(needle) == true }
            .sortedByDescending { it.id.toString() }.take(limit).map { it.summary() }.toList()
    }

    @Transactional(readOnly = true)
    override fun summary(tenantId: UUID): TenantSummary? = tenants.findById(tenantId).orElse(null)?.takeIf { it.deletedAt == null && it.code != TenancyApi.PLATFORM_CODE }?.summary()

    private fun institution(id: UUID) = tenants.findById(id).orElse(null)?.takeIf { it.deletedAt == null && it.code != TenancyApi.PLATFORM_CODE } ?: throw NotFoundException("Tenant", id)

    override fun setStatus(tenantId: UUID, status: String) {
        val to = listOf(TenantStatus.ACTIVE, TenantStatus.SUSPENDED, TenantStatus.ARCHIVED).firstOrNull { it.name == status }
            ?: throw app.taallam.kernel.DomainException("invalid-status", "Status must be ACTIVE, SUSPENDED or ARCHIVED")
        tx.asSystem(tenantId, TaallamContext.current()?.userId) {
            val t = institution(tenantId)
            if (t.status == TenantStatus.PROVISIONING) throw ConflictException("tenant-provisioning", "The institution is still being set up")
            val from = t.status
            t.status = to
            tenants.save(t)
            audit.record("tenant.status-changed", "Tenant", tenantId, before = mapOf("status" to from.name), after = mapOf("status" to to.name))
        }
    }

    override fun setPlan(tenantId: UUID, planKey: String) {
        tx.asSystem(tenantId, TaallamContext.current()?.userId) {
            val t = institution(tenantId)
            val from = t.planKey
            t.planKey = planKey
            tenants.save(t)
            audit.record("tenant.plan-changed", "Tenant", tenantId, before = mapOf("plan" to from), after = mapOf("plan" to planKey))
        }
    }

    override fun setFlags(tenantId: UUID, values: Map<String, Boolean>) {
        values.keys.firstOrNull { it !in Features.ALL }?.let { throw app.taallam.kernel.DomainException("unknown-feature", "Unknown feature $it") }
        tx.asSystem(tenantId, TaallamContext.current()?.userId) {
            institution(tenantId)
            setFlags(values)
        }
    }

    override fun flags(tenantId: UUID): Map<String, Boolean> = tx.asSystem(tenantId) { institution(tenantId); effectiveFlags() }

    override fun features(): List<String> = Features.ALL

    private fun Tenant.summary() = TenantSummary(id, code, name, institutionType, status.name, deployment.name, planKey, createdAt, version)

    private fun Tenant.toInfo() = TenantInfo(id, code, name, institutionType, status.name, settings)
}
