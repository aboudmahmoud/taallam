package app.taallam.platform.outbox

import app.taallam.kernel.DomainEvent
import org.slf4j.LoggerFactory
import org.springframework.context.ApplicationEventPublisher
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.transaction.annotation.Propagation
import org.springframework.transaction.annotation.Transactional
import org.springframework.transaction.support.TransactionTemplate
import tools.jackson.databind.json.JsonMapper
import java.sql.Timestamp
import java.time.Instant
import java.util.UUID

/** Envelope published to consumers (ADR-0003). [payload] is the JSON of the domain event. */
data class OutboxMessage(
    val eventId: UUID,
    val eventType: String,
    val tenantId: UUID,
    val aggregateType: String,
    val aggregateId: UUID,
    val occurredAt: Instant,
    val payload: String,
)

/** Writes events in the caller's transaction. */
open class OutboxWriter(private val jdbc: JdbcTemplate, private val json: JsonMapper) {
    @Transactional(propagation = Propagation.MANDATORY)
    open fun append(event: DomainEvent) {
        jdbc.update(
            """insert into platform.outbox_event(id, tenant_id, aggregate_type, aggregate_id, event_type, payload, occurred_at)
               values (?, ?, ?, ?, ?, ?::jsonb, ?)""",
            event.eventId, event.tenantId, event.aggregateType, event.aggregateId, event.eventType,
            json.writeValueAsString(event), Timestamp.from(event.occurredAt),
        )
    }
}

/** Delivers outbox messages to a transport (in-process, RabbitMQ, …). Must be idempotent on the receiving side. */
fun interface OutboxTransport {
    fun send(message: OutboxMessage)
}

/** Default transport: Spring application events, consumed by @EventListener / @TransactionalEventListener beans. */
class InProcessTransport(private val publisher: ApplicationEventPublisher) : OutboxTransport {
    override fun send(message: OutboxMessage) = publisher.publishEvent(message)
}

/** Polls unpublished events with SKIP LOCKED so several workers can relay concurrently. */
open class OutboxRelay(
    private val jdbc: JdbcTemplate,
    private val tx: TransactionTemplate,
    private val transports: List<OutboxTransport>,
    private val batchSize: Int = 200,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.outbox.poll-interval-ms:500}")
    open fun relayScheduled() {
        relayOnce()
    }

    /** Relays one batch; returns how many were published. */
    fun relayOnce(): Int = tx.execute {
        val rows = jdbc.query(
            """select id, event_type, tenant_id, aggregate_type, aggregate_id, occurred_at, payload::text as payload
               from platform.outbox_event where published_at is null and attempts < 10
               order by occurred_at limit ? for update skip locked""",
            { rs, _ ->
                OutboxMessage(
                    eventId = rs.getObject("id", UUID::class.java),
                    eventType = rs.getString("event_type"),
                    tenantId = rs.getObject("tenant_id", UUID::class.java),
                    aggregateType = rs.getString("aggregate_type"),
                    aggregateId = rs.getObject("aggregate_id", UUID::class.java),
                    occurredAt = rs.getTimestamp("occurred_at").toInstant(),
                    payload = rs.getString("payload"),
                )
            },
            batchSize,
        )
        var published = 0
        for (m in rows) {
            try {
                transports.forEach { it.send(m) }
                jdbc.update("update platform.outbox_event set published_at = now() where id = ?", m.eventId)
                published++
            } catch (e: Exception) {
                log.error("Outbox delivery failed for {} {}", m.eventType, m.eventId, e)
                jdbc.update("update platform.outbox_event set attempts = attempts + 1, last_error = ? where id = ?", e.message?.take(500), m.eventId)
            }
        }
        published
    } ?: 0
}

/** Consumer-side de-duplication: returns true the first time a consumer sees an event. */
open class ConsumedEvents(private val jdbc: JdbcTemplate) {
    @Transactional(propagation = Propagation.MANDATORY)
    open fun markFirstDelivery(consumer: String, eventId: UUID): Boolean =
        jdbc.update("insert into platform.consumed_event(consumer, event_id) values (?, ?) on conflict do nothing", consumer, eventId) == 1
}
