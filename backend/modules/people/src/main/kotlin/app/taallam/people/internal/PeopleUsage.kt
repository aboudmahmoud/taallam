package app.taallam.people.internal

import app.taallam.tenancy.UsageMeter
import app.taallam.tenancy.UsageMetric
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import java.sql.Date
import java.time.LocalDate

/** This module's part of a tenant's daily usage (R33.2): counts only. */
@Component
class PeopleUsage(private val jdbc: JdbcTemplate) : UsageMeter {
    override fun measure(day: LocalDate): Map<UsageMetric, Long> = mapOf(
        UsageMetric.ACTIVE_STUDENTS to count("select count(*) from people.student where status = 'ACTIVE' and deleted_at is null and created_at < ?::date + 1", Date.valueOf(day)),
    )

    private fun count(sql: String, vararg args: Any): Long = jdbc.queryForObject(sql, Long::class.java, *args) ?: 0L
}
