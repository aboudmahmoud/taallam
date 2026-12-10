package app.taallam.content.internal

import app.taallam.kernel.Ids
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.kernel.DomainEvent
import app.taallam.platform.outbox.OutboxWriter
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.util.UUID

data class ContentViewed(
    override val tenantId: UUID,
    val contentId: UUID,
    val studentId: UUID,
    val viewedAt: Instant,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = viewedAt,
) : DomainEvent {
    override val aggregateType = "ContentItem"
    override val aggregateId = contentId
    override val eventType = "content.viewed"
}

/**
 * Records that a student opened a published item, once per item (R27.1). How often or how long they read it is not
 * kept: engagement needs only whether they did (data minimisation for minors, Law 151/2020).
 */
@Service
class ContentViews(private val jdbc: JdbcTemplate, private val outbox: OutboxWriter, private val clock: Clock) {
    /** Call after the item was served to the caller, so it is known to be visible to them. */
    @Transactional
    fun record(contentId: UUID) {
        val ctx = TaallamContext.require()
        val student = (ctx.scope as? AccessScope.Self)?.personId ?: return
        val now = clock.instant()
        val first = jdbc.update(
            "insert into content.content_view (tenant_id, content_id, student_id, first_viewed_at) values (?, ?, ?, ?) on conflict do nothing",
            ctx.requireTenant(), contentId, student, Timestamp.from(now),
        )
        if (first > 0) outbox.append(ContentViewed(ctx.requireTenant(), contentId, student, now))
    }
}
