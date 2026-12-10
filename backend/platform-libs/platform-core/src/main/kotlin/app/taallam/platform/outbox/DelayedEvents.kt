package app.taallam.platform.outbox

import app.taallam.kernel.DomainEvent
import app.taallam.kernel.Ids
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.transaction.annotation.Propagation
import org.springframework.transaction.annotation.Transactional
import org.springframework.transaction.support.TransactionTemplate
import tools.jackson.databind.json.JsonMapper
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.util.UUID

/**
 * Events published only after a delay, unless cancelled first. Scheduling again with the same key replaces the pending
 * event (new due time and payload). Due events move to the outbox, so consumers see them like any other event.
 */
open class DelayedEvents(private val jdbc: JdbcTemplate, private val json: JsonMapper) {
    @Transactional(propagation = Propagation.MANDATORY)
    open fun schedule(key: String, event: DomainEvent, dueAt: Instant) {
        jdbc.update(
            """insert into platform.delayed_event(id, tenant_id, dedup_key, due_at, event_type, aggregate_type, aggregate_id, payload)
               values (?, ?, ?, ?, ?, ?, ?, ?::jsonb)
               on conflict (tenant_id, dedup_key) where status = 'PENDING'
               do update set due_at = excluded.due_at, payload = excluded.payload, event_type = excluded.event_type""",
            Ids.newId(), event.tenantId, key, Timestamp.from(dueAt), event.eventType, event.aggregateType, event.aggregateId,
            json.writeValueAsString(event),
        )
    }

    /** Cancels the pending event with [key]; returns whether one was pending. */
    @Transactional(propagation = Propagation.MANDATORY)
    open fun cancel(tenantId: UUID, key: String): Boolean =
        jdbc.update("update platform.delayed_event set status = 'CANCELLED' where tenant_id = ? and dedup_key = ? and status = 'PENDING'", tenantId, key) > 0

    @Transactional(propagation = Propagation.MANDATORY)
    open fun isPending(tenantId: UUID, key: String): Boolean =
        jdbc.queryForObject("select count(*) from platform.delayed_event where tenant_id = ? and dedup_key = ? and status = 'PENDING'", Int::class.java, tenantId, key)!! > 0
}

/** Moves due delayed events into the outbox. Several instances may run: rows are claimed with SKIP LOCKED. */
open class DelayedEventRelay(private val jdbc: JdbcTemplate, private val tx: TransactionTemplate, private val clock: Clock) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.delayed-events.poll-interval-ms:5000}")
    open fun releaseScheduled() {
        try {
            releaseDue(Instant.now(clock))
        } catch (e: Exception) {
            log.error("Releasing delayed events failed", e)
        }
    }

    /** Releases every event due at [now]; returns how many. */
    fun releaseDue(now: Instant): Int = tx.execute {
        val ids = jdbc.queryForList(
            "select id from platform.delayed_event where status = 'PENDING' and due_at <= ? order by due_at limit 500 for update skip locked",
            UUID::class.java, Timestamp.from(now),
        )
        for (id in ids) {
            jdbc.update(
                """insert into platform.outbox_event(id, tenant_id, aggregate_type, aggregate_id, event_type, payload, occurred_at)
                   select ?, tenant_id, aggregate_type, aggregate_id, event_type, payload, ? from platform.delayed_event where id = ?""",
                Ids.newId(), Timestamp.from(now), id,
            )
            jdbc.update("update platform.delayed_event set status = 'RELEASED', released_at = ? where id = ?", Timestamp.from(now), id)
        }
        ids.size
    } ?: 0
}
