package app.taallam.finance.internal

import app.taallam.kernel.LocalizedText
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import java.time.LocalDate
import java.util.UUID

data class DailyRunResult(val overdue: Int, val lateFees: Int, val reminders: Int, val expired: Int)

/**
 * Daily finance work per tenant (R19.6, R21.2): marks unpaid invoices OVERDUE and tells guardians once, adds the late fee
 * after the grace period (once per invoice, keyed `late:<invoice>`), and reminds guardians before an installment is due.
 * Safe to run more than once a day and on several instances (advisory lock per tenant, idempotent keys).
 */
@Component
class FinanceJobs(
    private val tenancy: TenancyApi,
    private val tx: TenantTransactions,
    private val settings: FinanceSettingRepository,
    private val invoices: InvoiceRepository,
    private val items: FeeItemRepository,
    private val billing: Billing,
    private val online: OnlinePayments,
    private val people: PeopleApi,
    private val notifications: NotificationApi,
    private val calendar: FinanceCalendar,
    private val jdbc: JdbcTemplate,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(cron = "\${taallam.finance.daily-cron:0 10 2 * * *}", zone = "Africa/Cairo")
    fun runAll() {
        tenancy.activeTenantIds().forEach { tenant ->
            runCatching { tx.asSystem(tenant) { runDaily(calendar.today()) } }
                .onFailure { log.error("Finance daily run failed for tenant {}", tenant, it) }
        }
    }

    /** Runs inside a tenant transaction. */
    fun runDaily(today: LocalDate): DailyRunResult {
        val locked = jdbc.queryForObject("select pg_try_advisory_xact_lock(hashtext('finance-daily:' || platform.current_tenant()::text))", Boolean::class.java)
        if (locked != true) return DailyRunResult(0, 0, 0, 0)
        val setting = settings.findFirstByDeletedAtIsNull()
        var overdue = 0
        var lateFees = 0
        val due = invoices.unpaidDueBefore(today)
        val guardians = people.guardianUsers(due.map { it.studentId }.distinct())
        due.forEach { inv ->
            inv.refreshStatus(today)
            if (inv.overdueNotifiedAt == null && inv.status == InvoiceStatus.OVERDUE) {
                notify(guardians[inv.studentId].orEmpty(), "finance.invoice-overdue", inv, "overdue:${inv.id}")
                inv.overdueNotifiedAt = calendar.now()
                overdue++
            }
            invoices.save(inv)
            val fee = setting?.lateFeeMinor ?: 0
            if (fee > 0 && inv.source != InvoiceSource.LATE_FEE && inv.status == InvoiceStatus.OVERDUE &&
                inv.dueOn.plusDays((setting?.lateFeeGraceDays ?: 7).toLong()).isBefore(today) && invoices.findBySourceKey("late:${inv.id}") == null
            ) {
                val item = items.findFirstByKindAndDeletedAtIsNull(FeeKind.LATE_FEE)
                    ?: items.save(FeeItem("SYS-LATE_FEE", LocalizedText(FeeKind.LATE_FEE.arabic(), "Late fee"), FeeKind.LATE_FEE, optional = true, taxable = false))
                billing.createInvoice(
                    inv.studentId, inv.branchId, today.plusDays(7),
                    listOf(NewLine(item.id, LocalizedText("غرامة تأخير ${inv.number}", "Late fee ${inv.number}"), fee)), inv.currency, InvoiceSource.LATE_FEE, "late:${inv.id}",
                    issuedOn = today,
                )
                lateFees++
            }
        }
        val remindOn = today.plusDays((setting?.reminderDaysBefore ?: 3).toLong())
        val upcoming = invoices.unremindedDueOn(remindOn)
        val upcomingGuardians = people.guardianUsers(upcoming.map { it.studentId }.distinct())
        upcoming.forEach { inv ->
            notify(upcomingGuardians[inv.studentId].orEmpty(), "finance.installment-due", inv, "due:${inv.id}")
            inv.remindedAt = calendar.now()
            invoices.save(inv)
        }
        val expired = online.expireStale(calendar.now())
        return DailyRunResult(overdue, lateFees, upcoming.size, expired)
    }

    private fun notify(users: List<UUID>, eventKey: String, inv: Invoice, dedup: String) {
        if (users.isEmpty()) return
        notifications.notify(
            NotificationRequest(
                users, eventKey, NotificationCategory.FINANCE,
                mapOf("invoiceNumber" to inv.number, "amount" to Signatures.major(inv.balanceMinor), "currency" to inv.currency, "dueOn" to inv.dueOn.toString()),
                dedup, "taallam://students/${inv.studentId}/fees",
            ),
        )
    }
}
