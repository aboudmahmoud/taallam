package app.taallam.notification.internal

import app.taallam.tenancy.UsageMeter
import app.taallam.tenancy.UsageMetric
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import java.sql.Date
import java.time.LocalDate

/** This module's part of a tenant's daily usage (R33.2): counts only. */
@Component
class NotificationUsage(private val jdbc: JdbcTemplate) : UsageMeter {
    override fun measure(day: LocalDate): Map<UsageMetric, Long> = mapOf(
        UsageMetric.SMS_SENT to count("select count(*) from notification.delivery where channel = 'SMS' and status = 'SENT' and updated_at >= ?::date and updated_at < ?::date + 1", Date.valueOf(day), Date.valueOf(day)),
    )

    private fun count(sql: String, vararg args: Any): Long = jdbc.queryForObject(sql, Long::class.java, *args) ?: 0L
}
