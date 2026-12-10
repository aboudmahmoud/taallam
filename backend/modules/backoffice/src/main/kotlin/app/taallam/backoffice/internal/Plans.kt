package app.taallam.backoffice.internal

import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import app.taallam.tenancy.TenantAdministration
import app.taallam.tenancy.UsageMeter
import app.taallam.tenancy.UsageMetric
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Date
import java.sql.ResultSet
import java.sql.Timestamp
import java.time.Clock
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

data class MoneyDto(val amountMinor: Long, val currency: String)

data class PlanDto(
    val id: UUID? = null, val key: String, val name: LocalizedText, val pricing: String, val price: MoneyDto, val billingCycle: String = "MONTHLY",
    val modules: List<String> = emptyList(), val limits: Map<String, Int> = emptyMap(),
)

data class UsageDto(val tenantId: UUID, val day: LocalDate, val activeStudents: Long, val activeUsers: Long, val storageBytes: Long, val smsSent: Long, val pdfRendered: Long)

data class PlatformInvoiceDto(
    val id: UUID, val tenantId: UUID, val period: String, val quantity: Long, val amount: MoneyDto, val status: String, val dueOn: LocalDate,
)

/** The platform's own tenant and calendar. Every platform endpoint also goes through [requireOperator]. */
@Component
class PlatformContext(private val tenancy: TenancyApi, private val clock: Clock) {
    fun tenantId(): UUID? = tenancy.findTenantIdByCode(TenancyApi.PLATFORM_CODE)

    fun isOperator(): Boolean = TaallamContext.current()?.tenantId.let { it != null && it == tenantId() }

    /** Platform data is for operators, whatever permissions a context carries. Others get the same answer as for a missing page. */
    fun requireOperator() {
        if (!isOperator()) throw NotFoundException("Page", "platform")
    }

    fun now() = clock.instant()
    fun today(): LocalDate = LocalDate.now(clock.withZone(ZoneId.of("Africa/Cairo")))
}

/** Plans, subscriptions, usage and invoices of the platform itself (R33.2). */
@Service
class SubscriptionService(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val platform: PlatformContext,
    private val tenants: TenantAdministration,
    private val audit: AuditTrail,
) {
    private fun plan(rs: ResultSet) = PlanDto(
        rs.getObject("id", UUID::class.java), rs.getString("plan_key"), json.readValue(rs.getString("name")), rs.getString("pricing"),
        MoneyDto(rs.getLong("price_minor"), rs.getString("currency")), rs.getString("billing_cycle"), json.readValue(rs.getString("modules")), json.readValue(rs.getString("limits")),
    )

    @Transactional(readOnly = true)
    fun list(): List<PlanDto> {
        platform.requireOperator()
        return jdbc.query("select * from backoffice.plan order by price_minor, plan_key") { rs, _ -> plan(rs) }
    }

    fun byId(id: UUID): PlanDto = jdbc.query("select * from backoffice.plan where id = ?", { rs, _ -> plan(rs) }, id).firstOrNull() ?: throw NotFoundException("Plan", id)

    @Transactional
    fun create(b: PlanDto): PlanDto {
        platform.requireOperator()
        if (!Regex("^[a-z0-9-]{2,40}$").matches(b.key)) throw DomainException("invalid-key", "A plan key is 2-40 lowercase letters, digits or dashes")
        if (b.pricing !in setOf("PER_STUDENT", "PER_MODULE", "FLAT")) throw DomainException("invalid-pricing", "Unknown pricing ${b.pricing}")
        if (b.billingCycle !in CYCLE_MONTHS) throw DomainException("invalid-cycle", "Unknown billing cycle ${b.billingCycle}")
        if (b.price.amountMinor < 0 || !Regex("^[A-Z]{3}$").matches(b.price.currency)) throw DomainException("invalid-price", "Enter a price and a 3-letter currency")
        b.modules.firstOrNull { it !in tenants.features() }?.let { throw DomainException("unknown-feature", "Unknown module $it") }
        if (jdbc.queryForObject("select count(*) from backoffice.plan where plan_key = ?", Int::class.java, b.key)!! > 0) throw ConflictException("plan-exists", "Plan ${b.key} already exists")
        val id = Ids.newId()
        jdbc.update(
            "insert into backoffice.plan (id, plan_key, name, pricing, price_minor, currency, billing_cycle, modules, limits, created_at) values (?, ?, ?::jsonb, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?)",
            id, b.key, json.writeValueAsString(b.name), b.pricing, b.price.amountMinor, b.price.currency, b.billingCycle, json.writeValueAsString(b.modules.distinct()),
            json.writeValueAsString(b.limits), Timestamp.from(platform.now()),
        )
        audit.record("platform.plan.create", "Plan", id, after = mapOf("key" to b.key, "priceMinor" to b.price.amountMinor))
        return byId(id)
    }

    /** Starts (or moves) the institution's subscription; the modules of the plan limit what can be switched on. */
    @Transactional
    fun subscribe(tenantId: UUID, planId: UUID, template: String?) {
        platform.requireOperator()
        val plan = byId(planId)
        val today = platform.today()
        val open = jdbc.queryForList("select plan_id from backoffice.subscription where tenant_id = ? and ends_on is null", UUID::class.java, tenantId).firstOrNull()
        if (open == planId) return
        jdbc.update("update backoffice.subscription set ends_on = ? where tenant_id = ? and ends_on is null", Date.valueOf(today), tenantId)
        jdbc.update(
            "insert into backoffice.subscription (id, tenant_id, plan_id, starts_on, template, created_at) values (?, ?, ?, ?, ?, ?)",
            Ids.newId(), tenantId, planId, Date.valueOf(today), template, Timestamp.from(platform.now()),
        )
        audit.record("platform.subscription.start", "Tenant", tenantId, after = mapOf("plan" to plan.key))
    }

    @Transactional(readOnly = true)
    fun planOf(tenantId: UUID): PlanDto? = jdbc.query(
        "select p.* from backoffice.subscription s join backoffice.plan p on p.id = s.plan_id where s.tenant_id = ? and s.ends_on is null", { rs, _ -> plan(rs) }, tenantId,
    ).firstOrNull()

    @Transactional(readOnly = true)
    fun usage(tenantId: UUID?, from: LocalDate?, to: LocalDate?): List<UsageDto> {
        platform.requireOperator()
        val end = to ?: platform.today()
        return jdbc.query(
            "select tenant_id, day, active_students, active_users, storage_bytes, sms_sent, pdf_rendered from backoffice.usage_record where (?::uuid is null or tenant_id = ?::uuid) and day between ? and ? order by day desc, tenant_id limit 2000",
            { rs, _ -> UsageDto(rs.getObject(1, UUID::class.java), rs.getDate(2).toLocalDate(), rs.getLong(3), rs.getLong(4), rs.getLong(5), rs.getLong(6), rs.getLong(7)) },
            tenantId, tenantId, Date.valueOf(from ?: end.minusDays(30)), Date.valueOf(end),
        )
    }

    /** Operators see every institution's invoices; an institution sees its own (the row policies decide). */
    @Transactional(readOnly = true)
    fun invoices(tenantId: UUID?): List<PlatformInvoiceDto> = jdbc.query(
        "select id, tenant_id, period_from, period_to, quantity, amount_minor, currency, status, due_on from backoffice.platform_invoice where (?::uuid is null or tenant_id = ?::uuid) order by period_from desc, tenant_id limit 500",
        { rs, _ ->
            val due = rs.getDate(9).toLocalDate()
            PlatformInvoiceDto(
                rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), "${rs.getDate(3)} – ${rs.getDate(4)}", rs.getLong(5), MoneyDto(rs.getLong(6), rs.getString(7)),
                rs.getString(8).let { if (it == "ISSUED" && due.isBefore(platform.today())) "OVERDUE" else it }, due,
            )
        },
        tenantId, tenantId,
    )

    /** Records that an invoice was paid (outside the platform, by transfer) or voided. */
    @Transactional
    fun settle(id: UUID, status: String): PlatformInvoiceDto {
        platform.requireOperator()
        if (status !in setOf("PAID", "VOID")) throw DomainException("invalid-status", "An invoice is marked PAID or VOID")
        if (jdbc.update("update backoffice.platform_invoice set status = ?, settled_at = ? where id = ? and status = 'ISSUED'", status, Timestamp.from(platform.now()), id) == 0) {
            if (jdbc.queryForObject("select count(*) from backoffice.platform_invoice where id = ?", Int::class.java, id) == 0) throw NotFoundException("Invoice", id)
            throw ConflictException("invoice-settled", "The invoice is already settled")
        }
        audit.record("platform.invoice.settle", "PlatformInvoice", id, after = mapOf("status" to status))
        return invoices(null).first { it.id == id }
    }

    companion object {
        val CYCLE_MONTHS = mapOf("MONTHLY" to 1L, "TERMLY" to 4L, "YEARLY" to 12L)
    }
}

/** Nightly metering and billing. Each institution is measured in its own context; the platform keeps counts only. */
@Component
class PlatformMetering(
    private val jdbc: JdbcTemplate,
    private val tx: TenantTransactions,
    private val platform: PlatformContext,
    private val tenants: TenantAdministration,
    private val tenancy: TenancyApi,
    private val plans: SubscriptionService,
    private val meters: List<UsageMeter>,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(cron = "\${taallam.platform.metering-cron:0 30 2 * * *}", zone = "Africa/Cairo")
    fun nightly() {
        platform.tenantId() ?: return
        measure(platform.today().minusDays(1))
        bill(platform.today())
    }

    /** Measures [day] for every active institution. Running it again replaces the figures. */
    fun measure(day: LocalDate): Int {
        val operator = platform.tenantId() ?: return 0
        val ids = tenancy.activeTenantIds().filter { it != operator }
        ids.forEach { id ->
            runCatching {
                val m = tx.asSystem(id) { meters.flatMap { it.measure(day).entries }.associate { it.key to it.value } }
                tx.asSystem(operator) {
                    jdbc.update(
                        """insert into backoffice.usage_record (tenant_id, day, active_students, active_users, storage_bytes, sms_sent, pdf_rendered, measured_at) values (?, ?, ?, ?, ?, ?, ?, ?)
                           on conflict (tenant_id, day) do update set active_students = excluded.active_students, active_users = excluded.active_users,
                               storage_bytes = excluded.storage_bytes, sms_sent = excluded.sms_sent, pdf_rendered = excluded.pdf_rendered, measured_at = excluded.measured_at""",
                        id, Date.valueOf(day), m[UsageMetric.ACTIVE_STUDENTS] ?: 0, m[UsageMetric.ACTIVE_USERS] ?: 0, m[UsageMetric.STORAGE_BYTES] ?: 0,
                        m[UsageMetric.SMS_SENT] ?: 0, m[UsageMetric.PDF_RENDERED] ?: 0, Timestamp.from(platform.now()),
                    )
                }
            }.onFailure { log.error("Could not measure the usage of tenant {}", id, it) }
        }
        return ids.size
    }

    /**
     * Issues an invoice for each finished billing period, counted from the start of the subscription. Per-student plans
     * bill the highest number of active students measured in the period. One invoice per period, however often this runs.
     */
    fun bill(today: LocalDate): Int {
        val operator = platform.tenantId() ?: return 0
        return tx.asSystem(operator) {
            val open = jdbc.query(
                "select tenant_id, plan_id, starts_on from backoffice.subscription where ends_on is null",
                { rs, _ -> Triple(rs.getObject(1, UUID::class.java), rs.getObject(2, UUID::class.java), rs.getDate(3).toLocalDate()) },
            )
            open.sumOf { (tenant, planId, start) ->
                val plan = plans.byId(planId)
                val months = SubscriptionService.CYCLE_MONTHS.getValue(plan.billingCycle)
                var issued = 0
                var n = 0L
                while (!start.plusMonths((n + 1) * months).isAfter(today)) {
                    val from = start.plusMonths(n * months)
                    val to = start.plusMonths((n + 1) * months).minusDays(1)
                    n++
                    val quantity = when (plan.pricing) {
                        "PER_STUDENT" -> jdbc.queryForObject("select coalesce(max(active_students), 0) from backoffice.usage_record where tenant_id = ? and day between ? and ?", Long::class.java, tenant, Date.valueOf(from), Date.valueOf(to)) ?: 0L
                        "PER_MODULE" -> plan.modules.size.toLong()
                        else -> 1L
                    }
                    issued += jdbc.update(
                        """insert into backoffice.platform_invoice (id, tenant_id, plan_id, period_from, period_to, quantity, amount_minor, currency, status, due_on, issued_at)
                           values (?, ?, ?, ?, ?, ?, ?, ?, 'ISSUED', ?, ?) on conflict (tenant_id, period_from) do nothing""",
                        Ids.newId(), tenant, planId, Date.valueOf(from), Date.valueOf(to), quantity, Math.multiplyExact(quantity, plan.price.amountMinor), plan.price.currency,
                        Date.valueOf(to.plusDays(15)), Timestamp.from(platform.now()),
                    )
                }
                issued
            }
        }
    }
}
