package app.taallam.files.internal

import app.taallam.tenancy.UsageMeter
import app.taallam.tenancy.UsageMetric
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import java.sql.Date
import java.time.LocalDate

/** This module's part of a tenant's daily usage (R33.2): counts only. */
@Component
class FilesUsage(private val jdbc: JdbcTemplate) : UsageMeter {
    override fun measure(day: LocalDate): Map<UsageMetric, Long> = mapOf(
        UsageMetric.STORAGE_BYTES to count("select coalesce(sum(size), 0) from files.file_object where status = 'READY' and created_at < ?::date + 1", Date.valueOf(day)),
        UsageMetric.PDF_RENDERED to count("select count(*) from files.file_object where purpose = 'GENERATED' and mime = 'application/pdf' and created_at >= ?::date and created_at < ?::date + 1", Date.valueOf(day), Date.valueOf(day)),
    )

    private fun count(sql: String, vararg args: Any): Long = jdbc.queryForObject(sql, Long::class.java, *args) ?: 0L
}
