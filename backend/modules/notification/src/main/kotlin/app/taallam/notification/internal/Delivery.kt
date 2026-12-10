package app.taallam.notification.internal

import app.taallam.identity.IdentityApi
import app.taallam.notification.PushGateway
import app.taallam.notification.PushMessage
import app.taallam.notification.SendResult
import app.taallam.notification.SmsGateway
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import java.sql.Timestamp
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.util.UUID
import java.util.concurrent.ExecutorService

/**
 * Sends queued push/SMS deliveries. Rows are claimed (SENDING) in a short transaction, sent outside it, then finalized,
 * so a slow provider never holds database locks. A claim older than five minutes (crashed node) is taken over.
 */
open class DeliveryDispatcher(
    private val jdbc: JdbcTemplate,
    private val tx: TenantTransactions,
    private val push: PushGateway,
    private val sms: SmsGateway,
    private val identity: IdentityApi,
    private val tenancy: TenancyApi,
    private val executor: ExecutorService,
    private val clock: Clock,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    private data class Claimed(
        val id: UUID, val channel: String, val deviceId: UUID?, val content: String?, val attempts: Int, val userId: UUID,
        val notificationId: UUID, val title: String, val body: String, val eventKey: String, val deepLink: String?, val critical: Boolean,
    )

    /** Sends what is due for [tenantId] in the background (called after the notifying transaction commits). */
    fun dispatchSoon(tenantId: UUID) {
        executor.execute {
            try {
                sendDue(tenantId, Instant.now(clock))
            } catch (e: Exception) {
                log.error("Notification dispatch failed for tenant {}", tenantId, e)
            }
        }
    }

    /** Retries and deferred (quiet-hours) deliveries of every tenant. */
    @Scheduled(fixedDelayString = "\${taallam.notification.sweep-interval-ms:30000}")
    open fun sweep() {
        val now = Instant.now(clock)
        for (tenant in tenancy.activeTenantIds()) {
            try {
                sendDue(tenant, now)
            } catch (e: Exception) {
                log.error("Notification sweep failed for tenant {}", tenant, e)
            }
        }
    }

    /** Sends every delivery of [tenantId] due at [now]; returns how many were attempted. */
    fun sendDue(tenantId: UUID, now: Instant): Int {
        var total = 0
        while (true) {
            val batch = claim(tenantId, now)
            if (batch.isEmpty()) return total
            batch.forEach { finish(tenantId, it, send(tenantId, it), now) }
            total += batch.size
        }
    }

    private fun claim(tenantId: UUID, now: Instant): List<Claimed> = tx.asSystem(tenantId) {
        val rows = jdbc.query(
            """select d.id, d.channel, d.device_id, d.content, d.attempts, n.user_id, n.id as notification_id, n.title, n.body, n.event_key, n.deep_link, n.priority
               from notification.delivery d join notification.notification n on n.id = d.notification_id
               where (d.status = 'QUEUED' and d.not_before <= ?) or (d.status = 'SENDING' and d.updated_at < ?)
               order by d.not_before limit 100 for update of d skip locked""",
            { rs, _ ->
                Claimed(
                    rs.getObject("id", UUID::class.java), rs.getString("channel"), rs.getObject("device_id", UUID::class.java), rs.getString("content"),
                    rs.getInt("attempts"), rs.getObject("user_id", UUID::class.java), rs.getObject("notification_id", UUID::class.java), rs.getString("title"),
                    rs.getString("body"), rs.getString("event_key"), rs.getString("deep_link"), rs.getString("priority") == "CRITICAL",
                )
            },
            Timestamp.from(now), Timestamp.from(now.minus(Duration.ofMinutes(5))),
        )
        rows.forEach { jdbc.update("update notification.delivery set status = 'SENDING', attempts = attempts + 1, updated_at = ? where id = ?", Timestamp.from(now), it.id) }
        rows
    }

    private fun send(tenantId: UUID, d: Claimed): SendResult? = try {
        when (d.channel) {
            "PUSH" -> tx.asSystem(tenantId) {
                d.deviceId?.let { jdbc.queryForList("select push_token from notification.device where id = ?", String::class.java, it).firstOrNull() }
            }?.let { token ->
                val data = mapOfNotNull("eventKey" to d.eventKey, "notificationId" to d.notificationId.toString(), d.deepLink?.let { "deepLink" to it })
                push.send(PushMessage(token, d.title, d.body, data, d.critical))
            }
            "SMS" -> tx.asSystem(tenantId) { identity.contacts(listOf(d.userId))[d.userId]?.phone }?.let { phone -> sms.send(phone, d.content ?: d.body) }
            else -> SendResult.InvalidDestination("Channel ${d.channel} is not sent by this dispatcher")
        }
    } catch (e: Exception) {
        log.warn("Sending {} delivery {} failed: {}", d.channel, d.id, e.toString())
        SendResult.Failed(e.javaClass.simpleName)
    }

    private fun finish(tenantId: UUID, d: Claimed, result: SendResult?, now: Instant) = tx.asSystem(tenantId) {
        val ts = Timestamp.from(Instant.now(clock))
        when (result) {
            // The device was removed or the user has no phone any more: nothing to send to.
            null -> jdbc.update("update notification.delivery set status = 'SUPPRESSED', error = 'no destination', updated_at = ? where id = ?", ts, d.id)
            is SendResult.Sent -> jdbc.update(
                "update notification.delivery set status = 'SENT', provider = ?, provider_msg_id = ?, error = null, updated_at = ? where id = ?",
                result.provider, result.providerMessageId, ts, d.id,
            )
            is SendResult.InvalidDestination -> {
                jdbc.update("update notification.delivery set status = 'FAILED', error = ?, updated_at = ? where id = ?", result.reason.take(500), ts, d.id)
                if (d.channel == "PUSH" && d.deviceId != null) jdbc.update("delete from notification.device where id = ?", d.deviceId)
            }
            is SendResult.Failed -> {
                val attempts = d.attempts + 1
                if (attempts >= MAX_ATTEMPTS) {
                    jdbc.update("update notification.delivery set status = 'FAILED', error = ?, updated_at = ? where id = ?", result.reason.take(500), ts, d.id)
                } else {
                    val retryAt = now.plus(Duration.ofSeconds(30L shl (attempts - 1))) // 30 s, 1 min, 2 min, 4 min
                    jdbc.update(
                        "update notification.delivery set status = 'QUEUED', not_before = ?, error = ?, updated_at = ? where id = ?",
                        Timestamp.from(retryAt), result.reason.take(500), ts, d.id,
                    )
                }
            }
        }
    }

    private fun mapOfNotNull(vararg pairs: Pair<String, String>?): Map<String, String> = pairs.filterNotNull().toMap()

    companion object {
        const val MAX_ATTEMPTS = 5
    }
}
