package app.taallam.communication.internal

import app.taallam.kernel.DomainException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.persistence.Versioning
import org.postgresql.PGConnection
import org.slf4j.LoggerFactory
import org.springframework.context.SmartLifecycle
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.RowCallbackHandler
import org.springframework.messaging.simp.SimpMessagingTemplate
import org.springframework.messaging.simp.user.SimpUserRegistry
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.Timestamp
import java.time.Clock
import java.time.Duration
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap
import javax.sql.DataSource

/** The tenant's chat policy (R24.1): stored document, or the defaults until the owner saves one. */
@Component
class PolicyStore(private val jdbc: JdbcTemplate, private val json: JsonMapper, private val audit: AuditTrail, private val clock: Clock) {

    @Transactional(readOnly = true)
    fun current(): ChatPolicyDto = jdbc.query("select doc::text, version from communication.policy", { rs, _ ->
        json.readValue<ChatPolicyDto>(rs.getString(1)).copy(version = rs.getLong(2))
    }).firstOrNull() ?: PolicyEngine.defaults()

    @Transactional
    fun save(p: ChatPolicyDto, ifMatch: String?): ChatPolicyDto {
        val problems = PolicyEngine.problems(p)
        if (problems.isNotEmpty()) throw DomainException("invalid-policy", "The chat policy has errors", mapOf("errors" to problems))
        val before = current()
        Versioning.parse(ifMatch)?.let { if (it != before.version) throw org.springframework.dao.OptimisticLockingFailureException("stale chat policy") }
        val doc = json.writeValueAsString(p.copy(version = 0, profanityTerms = p.profanityTerms.map { it.trim() }.filter { it.isNotEmpty() }.distinct()))
        val now = Timestamp.from(clock.instant())
        jdbc.update(
            """insert into communication.policy (tenant_id, doc, version, updated_at, updated_by) values (?, ?::jsonb, 1, ?, ?)
               on conflict (tenant_id) do update set doc = excluded.doc, version = communication.policy.version + 1, updated_at = excluded.updated_at, updated_by = excluded.updated_by""",
            TaallamContext.require().requireTenant(), doc, now, TaallamContext.require().userId,
        )
        audit.record("chat.policy.update", "ChatPolicy", TaallamContext.require().requireTenant(), mapOf("version" to before.version), mapOf("rules" to p.rules.size, "retentionDays" to p.retentionDays))
        return current()
    }
}

/**
 * Hands chat events to every API instance through PostgreSQL `NOTIFY` (ADR-0019). The notification is sent by the
 * database when the transaction commits, so nobody hears of a message that was rolled back, and every instance —
 * the sender's included — delivers to the clients connected to it. Payloads carry ids only; listeners load the rest.
 */
@Component
class ChatFanout(private val jdbc: JdbcTemplate, private val json: JsonMapper) {
    fun message(tenantId: UUID, conversationId: UUID, messageId: UUID) = send(tenantId, "message", conversationId, mapOf("m" to messageId))
    fun update(tenantId: UUID, conversationId: UUID, messageId: UUID) = send(tenantId, "update", conversationId, mapOf("m" to messageId))
    fun read(tenantId: UUID, conversationId: UUID, userId: UUID, seq: Long) = send(tenantId, "read", conversationId, mapOf("u" to userId, "s" to seq))
    fun typing(tenantId: UUID, conversationId: UUID, userId: UUID) = send(tenantId, "typing", conversationId, mapOf("u" to userId))
    fun conversation(tenantId: UUID, conversationId: UUID) = send(tenantId, "conversation", conversationId, emptyMap())

    private fun send(tenantId: UUID, type: String, conversationId: UUID, extra: Map<String, Any>) {
        val payload = json.writeValueAsString(mapOf("t" to tenantId, "type" to type, "c" to conversationId) + extra)
        jdbc.query("select pg_notify(?, ?)", RowCallbackHandler { }, CHANNEL, payload)
    }

    companion object {
        const val CHANNEL = "taallam_chat"
    }
}

/**
 * Listens on [ChatFanout.CHANNEL] with one dedicated connection and delivers each event to the members connected to
 * this instance, on their own queue (`/user/queue/chat`): a removed member stops receiving at once, and nobody can
 * subscribe to a conversation they do not belong to. Reconnects after a database outage.
 */
@Component
class ChatListener(
    private val dataSource: DataSource,
    private val json: JsonMapper,
    private val tx: TenantTransactions,
    private val chat: ChatService,
    private val messaging: SimpMessagingTemplate,
    private val users: SimpUserRegistry,
) : SmartLifecycle {
    private val log = LoggerFactory.getLogger(javaClass)

    @Volatile private var running = false
    private var thread: Thread? = null

    override fun start() {
        running = true
        thread = Thread.ofVirtual().name("chat-listener").start { loop() }
    }

    override fun stop() {
        running = false
        thread?.join(Duration.ofSeconds(3))
    }

    override fun isRunning() = running

    private fun loop() {
        while (running) {
            try {
                dataSource.connection.use { c ->
                    c.autoCommit = true
                    c.createStatement().use { it.execute("LISTEN ${ChatFanout.CHANNEL}") }
                    val pg = c.unwrap(PGConnection::class.java)
                    while (running) {
                        pg.getNotifications(500)?.forEach { n -> deliver(n.parameter) }
                    }
                    c.createStatement().use { it.execute("UNLISTEN *") }
                }
            } catch (e: Exception) {
                if (running) {
                    log.warn("Chat listener lost its connection; retrying", e)
                    Thread.sleep(1_000)
                }
            }
        }
    }

    internal fun deliver(payload: String) {
        try {
            val p = json.readValue<Map<String, Any?>>(payload)
            val tenant = UUID.fromString(p["t"] as String)
            val conversation = UUID.fromString(p["c"] as String)
            val type = p["type"] as String
            val members = tx.asSystem(tenant) { chat.members(conversation) }.filter { users.getUser(it.toString()) != null }
            if (members.isEmpty()) return
            val event = when (type) {
                "message", "update" -> {
                    val m = tx.asSystem(tenant) { chat.messageForDelivery(UUID.fromString(p["m"] as String)) } ?: return
                    ChatEvent(type, conversation, message = m)
                }
                "read" -> ChatEvent("read", conversation, userId = UUID.fromString(p["u"] as String), seq = (p["s"] as Number).toLong())
                "typing" -> {
                    val u = UUID.fromString(p["u"] as String)
                    ChatEvent("typing", conversation, userId = u, displayName = tx.asSystem(tenant) { chat.displayName(u) })
                }
                else -> ChatEvent("conversation", conversation)
            }
            members.filter { type != "typing" || it != event.userId }.forEach { messaging.convertAndSendToUser(it.toString(), "/queue/chat", event) }
        } catch (e: Exception) {
            log.error("Could not deliver chat event {}", payload.take(200), e)
        }
    }
}

/**
 * Who is connected (R23.3): one row per WebSocket session, refreshed every 30 s; a user counts as online while a session
 * was seen within 90 s, so a crashed instance's rows expire by themselves. Offline members get a push instead.
 */
@Component
class PresenceRegistry(private val jdbc: JdbcTemplate, private val tx: TenantTransactions, private val clock: Clock) {
    private val instance = UUID.randomUUID().toString()
    private val sessions = ConcurrentHashMap<String, Pair<UUID, UUID>>() // session → tenant, user

    fun connected(sessionId: String, tenantId: UUID, userId: UUID) {
        sessions[sessionId] = tenantId to userId
        tx.asSystem(tenantId) {
            jdbc.update(
                """insert into communication.presence (session_id, tenant_id, user_id, instance_id, last_seen) values (?, ?, ?, ?, ?)
                   on conflict (session_id) do update set last_seen = excluded.last_seen""",
                sessionId, tenantId, userId, instance, Timestamp.from(clock.instant()),
            )
        }
    }

    fun disconnected(sessionId: String) {
        val (tenant, _) = sessions.remove(sessionId) ?: return
        tx.asSystem(tenant) { jdbc.update("delete from communication.presence where session_id = ?", sessionId) }
    }

    /** Of [userIds], those online now (call inside a tenant transaction). */
    fun online(userIds: Collection<UUID>): Set<UUID> {
        if (userIds.isEmpty()) return emptySet()
        val ids = userIds.toList()
        return jdbc.queryForList(
            "select distinct user_id from communication.presence where last_seen > ? and user_id in (${ids.joinToString(",") { "?" }})",
            UUID::class.java, Timestamp.from(clock.instant().minusSeconds(90)), *ids.toTypedArray(),
        ).filterNotNull().toSet()
    }

    @Scheduled(fixedDelayString = "\${taallam.chat.presence-interval-ms:30000}")
    fun heartbeat() {
        val now = Timestamp.from(clock.instant())
        sessions.entries.groupBy({ it.value.first }, { it.key }).forEach { (tenant, ids) ->
            try {
                tx.asSystem(tenant) {
                    jdbc.update("update communication.presence set last_seen = ? where session_id in (${ids.joinToString(",") { "?" }})", now, *ids.toTypedArray())
                    jdbc.update("delete from communication.presence where last_seen < ?", Timestamp.from(clock.instant().minus(Duration.ofDays(1))))
                }
            } catch (e: Exception) {
                LoggerFactory.getLogger(javaClass).warn("Presence heartbeat failed for tenant {}", tenant, e)
            }
        }
    }
}
