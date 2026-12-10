package app.taallam.backoffice.internal

import app.taallam.analytics.PlatformFigure
import app.taallam.analytics.PlatformFigures
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.web.Page
import app.taallam.tenancy.InstitutionSeeder
import app.taallam.tenancy.ProvisionTenant
import app.taallam.tenancy.TenancyApi
import app.taallam.tenancy.TenantAdministration
import app.taallam.tenancy.TenantSummary
import app.taallam.tenancy.domain.InstitutionType
import app.taallam.tenancy.domain.TenantSettings
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.annotation.Value
import org.springframework.boot.ApplicationArguments
import org.springframework.boot.ApplicationRunner
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.util.UUID

data class TenantOnboardingDto(
    val code: String, val name: LocalizedText, val institutionType: InstitutionType, val templateKey: String? = null, val settings: TenantSettings? = null,
    val ownerName: String, val ownerPhone: String, val ownerEmail: String? = null, val planId: UUID,
)

data class TemplateDto(val key: String, val institutionType: String, val name: LocalizedText, val summary: LocalizedText)

data class TenantPatch(val status: String? = null, val planId: UUID? = null)

/** Institution templates (R33.1): one JSON document per template under `/templates`, a section per module. */
@Component
class InstitutionTemplates(json: JsonMapper) {
    private val all: Map<String, JsonNode> = KEYS.associateWith { k ->
        json.readTree(javaClass.getResource("/templates/$k.json")?.readBytes() ?: error("Template $k is missing"))
    }

    fun get(key: String): JsonNode = all[key] ?: throw DomainException("unknown-template", "Unknown template $key")

    fun defaultFor(type: InstitutionType): String = all.entries.first { it.value.get("institutionType").asString() == type.name }.key

    fun list(): List<TemplateDto> = all.map { (k, v) ->
        fun text(f: String) = v.get(f).let { LocalizedText(it.get("ar").asString(), it.get("en").asString()) }
        TemplateDto(k, v.get("institutionType").asString(), text("name"), text("summary"))
    }

    companion object {
        val KEYS = listOf("egypt-national-k12", "nursery-basic", "tutoring-center", "university-credit-hours")
    }
}

/** Institutions as the platform sees them: onboarding, status, plan and modules (R33.1, R33.3). */
@Service
class OnboardingService(
    private val platform: PlatformContext,
    private val tenancy: TenancyApi,
    private val tenants: TenantAdministration,
    private val plans: SubscriptionService,
    private val templates: InstitutionTemplates,
    private val seeders: List<InstitutionSeeder>,
    private val tx: TenantTransactions,
    private val jobs: JobService,
) : PlatformFigures {
    fun list(q: String?, cursor: UUID?, limit: Int?): Page<TenantSummary> {
        platform.requireOperator()
        val n = (limit ?: 50).coerceIn(1, 200)
        val rows = tenants.list(q, cursor, n + 1)
        return Page(rows.take(n), if (rows.size > n) rows[n - 1].id.toString() else null)
    }

    fun templates(): List<TemplateDto> { platform.requireOperator(); return templates.list() }

    /** Checks the request now and sets the institution up in a job: tenant, modules of the plan, template, subscription. */
    fun start(b: TenantOnboardingDto): JobView {
        platform.requireOperator()
        val code = b.code.trim().lowercase()
        if (!Regex("^[a-z0-9-]{3,40}$").matches(code)) throw DomainException("invalid-code", "A code is 3-40 lowercase letters, digits or dashes")
        if (code in RESERVED) throw ConflictException("tenant-code-taken", "Tenant code $code is taken")
        if (b.name.ar.isBlank()) throw DomainException("name-required", "Enter the institution's name")
        if (b.ownerName.isBlank()) throw DomainException("owner-required", "Enter the owner's name")
        if (!Regex("^\\+[1-9][0-9]{7,14}$").matches(b.ownerPhone)) throw DomainException("invalid-phone", "Use the international form, like +201001234567")
        val templateKey = b.templateKey ?: templates.defaultFor(b.institutionType)
        val template = templates.get(templateKey)
        if (template.get("institutionType").asString() != b.institutionType.name) throw DomainException("template-mismatch", "Template $templateKey is for another type of institution")
        val plan = tx.newTransaction { plans.byId(b.planId) }
        val existing = tenancy.findTenantIdByCode(code)
        // A finished institution has a subscription. Without one, an earlier attempt stopped half-way and may be resumed.
        if (existing != null && tx.newTransaction { plans.planOf(existing) } != null) throw ConflictException("tenant-code-taken", "Tenant code $code is taken")
        val operator = TaallamContext.require().requireUser()
        return jobs.start("platform.onboarding") { progress ->
            val info = existing?.let { tenancy.tenantInfo(it) }?.takeIf { it.status != "PROVISIONING" } ?: tenancy.provision(
                ProvisionTenant(
                    code = code, name = b.name, institutionType = b.institutionType, settings = b.settings ?: TenantSettings(), planKey = plan.key,
                    ownerName = b.ownerName.trim(), ownerPhone = b.ownerPhone, ownerEmail = b.ownerEmail, firstBranchName = LocalizedText("الفرع الرئيسي", "Main branch"),
                ),
            )
            progress.update(40)
            if (plan.modules.isNotEmpty()) tenants.setFlags(info.id, tenants.flags(info.id).mapValues { (k, on) -> on && k in plan.modules })
            tx.asSystem(info.id, operator) {
                val branch = tenancy.branchIds().first()
                seeders.sortedBy { it.order }.forEach { s -> template.get(s.section)?.let { s.seed(it, branch) } }
            }
            progress.update(90)
            tx.newTransaction { plans.subscribe(info.id, b.planId, templateKey) }
            JobOutcome(result = mapOf("tenantId" to info.id, "code" to code, "template" to templateKey))
        }
    }

    fun update(id: UUID, p: TenantPatch): TenantSummary {
        platform.requireOperator()
        tenants.summary(id) ?: throw NotFoundException("Tenant", id)
        p.status?.let { tenants.setStatus(id, it) }
        p.planId?.let { planId ->
            val plan = tx.newTransaction { plans.byId(planId) }
            tenants.setPlan(id, plan.key)
            if (plan.modules.isNotEmpty()) tenants.setFlags(id, tenants.flags(id).mapValues { (k, on) -> on && k in plan.modules })
            tx.newTransaction { plans.subscribe(id, planId, null) }
        }
        return tenants.summary(id)!!
    }

    fun flags(id: UUID): Map<String, Boolean> { platform.requireOperator(); return tenants.flags(id) }

    fun setFlags(id: UUID, values: Map<String, Boolean>) {
        platform.requireOperator()
        val plan = tx.newTransaction { plans.planOf(id) }
        values.entries.firstOrNull { (k, on) -> on && plan != null && plan.modules.isNotEmpty() && k !in plan.modules }
            ?.let { throw DomainException("not-in-plan", "The plan ${plan!!.key} does not include ${it.key}") }
        tenants.setFlags(id, values)
    }

    override fun figures(): List<PlatformFigure> {
        platform.requireOperator()
        val all = tenants.list(null, null, Int.MAX_VALUE)
        val latest = tx.newTransaction { plans.usage(null, platform.today().minusDays(7), null) }.groupBy { it.tenantId }.values.map { it.first() }
        val overdue = tx.newTransaction { plans.invoices(null) }.count { it.status == "OVERDUE" }
        return listOf(
            PlatformFigure("institutions", LocalizedText("المؤسسات النشطة", "Active institutions"), all.count { it.status == "ACTIVE" }.toLong(), "count"),
            PlatformFigure("suspended", LocalizedText("المؤسسات الموقوفة", "Suspended institutions"), all.count { it.status == "SUSPENDED" }.toLong(), "count"),
            PlatformFigure("students", LocalizedText("الطلاب النشطون", "Active students"), latest.sumOf { it.activeStudents }, "count"),
            PlatformFigure("users", LocalizedText("المستخدمون في آخر يوم", "Users on the last day"), latest.sumOf { it.activeUsers }, "count"),
            PlatformFigure("overdueInvoices", LocalizedText("الفواتير المتأخرة", "Overdue invoices"), overdue.toLong(), "count"),
        )
    }

    companion object {
        private val RESERVED = setOf(TenancyApi.PLATFORM_CODE, "platform", "admin", "api", "www", "support")
    }
}

/**
 * Creates the platform's own tenant and its first operator on the first start, when an operator phone is configured.
 * The operator signs in by OTP with the code `taallam-platform`.
 */
@Component
class PlatformBootstrap(
    private val tenancy: TenancyApi,
    @Value("\${taallam.platform.operator-phone:}") private val phone: String,
    @Value("\${taallam.platform.operator-name:Platform operator}") private val name: String,
) : ApplicationRunner {
    private val log = LoggerFactory.getLogger(javaClass)

    override fun run(args: ApplicationArguments) {
        if (phone.isBlank() || tenancy.findTenantIdByCode(TenancyApi.PLATFORM_CODE) != null) return
        tenancy.provision(
            ProvisionTenant(
                code = TenancyApi.PLATFORM_CODE, name = LocalizedText("منصة تعلّم", "Ta'allam platform"), institutionType = InstitutionType.SCHOOL,
                ownerName = name, ownerPhone = phone, ownerEmail = null, firstBranchName = LocalizedText("المنصة", "Platform"),
            ),
        )
        log.info("Created the platform tenant and its first operator")
    }
}
