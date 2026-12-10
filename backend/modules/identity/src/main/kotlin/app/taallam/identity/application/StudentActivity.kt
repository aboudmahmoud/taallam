package app.taallam.identity.application

import app.taallam.kernel.Ids
import app.taallam.kernel.DomainEvent
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import java.sql.Date
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

data class StudentActive(
    override val tenantId: UUID,
    val studentId: UUID,
    val onDate: LocalDate,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Student"
    override val aggregateId = studentId
    override val eventType = "identity.student-active"
}

/**
 * Notes the days on which a student used the app (R27.1). An access token lives ten minutes, so any use of the app on
 * a day passes through a sign-in or a refresh. Only the day is kept, and only for students.
 */
open class StudentActivity(private val jdbc: JdbcTemplate, private val outbox: OutboxWriter, private val tenancy: TenancyApi) {
    open fun record(tenantId: UUID, studentId: UUID, now: Instant) {
        val zone = tenancy.tenantInfo(tenantId)?.settings?.timeZone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: ZoneId.of("Africa/Cairo")
        val day = LocalDate.ofInstant(now, zone)
        val first = jdbc.update(
            "insert into identity.student_activity (tenant_id, student_id, on_date) values (?, ?, ?) on conflict do nothing",
            tenantId, studentId, Date.valueOf(day),
        )
        if (first > 0) outbox.append(StudentActive(tenantId, studentId, day, occurredAt = now))
    }
}
