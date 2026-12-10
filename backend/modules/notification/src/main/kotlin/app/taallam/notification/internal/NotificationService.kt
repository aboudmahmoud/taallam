package app.taallam.notification.internal

import app.taallam.identity.IdentityApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationChannel
import app.taallam.notification.NotificationPriority
import app.taallam.notification.NotificationRequest
import app.taallam.platform.context.TaallamContext
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import org.springframework.transaction.support.TransactionSynchronization
import org.springframework.transaction.support.TransactionSynchronizationManager
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.nio.charset.StandardCharsets
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZonedDateTime
import java.util.Base64
import java.util.UUID

/** Contract schema Notification. */
data class NotificationDto(
    val id: UUID, val eventKey: String, val category: String, val title: String, val body: String, val deepLink: String?,
    val priority: String, val createdAt: Instant, val readAt: Instant?,
)

data class NotificationPage(val items: List<NotificationDto>, val nextCursor: String?, val unreadCount: Int)

data class QuietHours(val from: String? = null, val to: String? = null)

/** Contract schema NotificationPreferences: channels per category; quiet hours in the institution's time zone. */
data class PreferencesDto(val quietHours: QuietHours? = null, val categories: Map<String, List<NotificationChannel>> = emptyMap())

/** Contract schema DeviceRegistration. */
data class DeviceDto(val deviceId: String, val platform: String, val pushToken: String, val appVersion: String? = null, val locale: String? = null)

@Service
@Transactional
class NotificationService(
    private val jdbc: JdbcTemplate,
    private val templates: TemplateStore,
    private val identity: IdentityApi,
    private val tenancy: TenancyApi,
    private val dispatcher: DeliveryDispatcher,
    private val json: JsonMapper,
    private val clock: Clock,
) : NotificationApi {

    override fun notify(request: NotificationRequest): Int {
        val tenant = TaallamContext.require().requireTenant()
        val now = Instant.now(clock)
        val zone = zone(tenant)
        var created = 0
        for (contact in identity.contacts(request.userIds.distinct()).values) {
            val locale = contact.locale.takeIf { it == "en" } ?: "ar"
            val inApp = templates.find(request.eventKey, NotificationChannel.IN_APP, locale)
                ?: throw IllegalStateException("No in-app template for ${request.eventKey}")
            val title = TemplateRenderer.render(inApp.subject ?: request.eventKey, request.variables)
            val body = TemplateRenderer.render(inApp.body, request.variables)
            val id = Ids.newId()
            val inserted = jdbc.update(
                """insert into notification.notification(id, tenant_id, user_id, event_key, category, title, body, deep_link, priority, payload, dedup_key, created_at)
                   values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?) on conflict (tenant_id, user_id, dedup_key) do nothing""",
                id, tenant, contact.userId, request.eventKey, request.category.name, title, body, request.deepLink, request.priority.name,
                json.writeValueAsString(request.payload), request.dedupKey, Timestamp.from(now),
            )
            if (inserted == 0) continue
            created++

            val prefs = preferencesOf(contact.userId)
            val channels = (prefs.categories[request.category.name]?.toSet() ?: defaultChannels(request.category)) + request.extraChannels
            val notBefore = if (request.priority == NotificationPriority.CRITICAL) now else afterQuietHours(prefs.quietHours, now, zone)
            val devices = jdbc.queryForList("select id from notification.device where user_id = ?", UUID::class.java, contact.userId)
            if (NotificationChannel.PUSH in channels) devices.forEach { queue(tenant, id, NotificationChannel.PUSH, it, null, notBefore, now) }
            // SMS costs money: it reaches parents who have not installed the app (no push device) yet.
            if (NotificationChannel.SMS in channels && devices.isEmpty() && contact.phone != null) {
                templates.find(request.eventKey, NotificationChannel.SMS, locale)?.let { sms ->
                    queue(tenant, id, NotificationChannel.SMS, null, TemplateRenderer.render(sms.body, request.variables), notBefore, now)
                }
            }
        }
        if (created > 0) afterCommit { dispatcher.dispatchSoon(tenant) }
        return created
    }

    private fun queue(tenant: UUID, notificationId: UUID, channel: NotificationChannel, deviceId: UUID?, content: String?, notBefore: Instant, now: Instant) {
        jdbc.update(
            """insert into notification.delivery(id, tenant_id, notification_id, channel, device_id, content, status, not_before, created_at, updated_at)
               values (?, ?, ?, ?, ?, ?, 'QUEUED', ?, ?, ?)""",
            Ids.newId(), tenant, notificationId, channel.name, deviceId, content, Timestamp.from(notBefore), Timestamp.from(now), Timestamp.from(now),
        )
    }

    private fun afterCommit(action: () -> Unit) {
        if (TransactionSynchronizationManager.isSynchronizationActive()) {
            TransactionSynchronizationManager.registerSynchronization(object : TransactionSynchronization {
                override fun afterCommit() = action()
            })
        } else {
            action()
        }
    }

    // ---- inbox

    @Transactional(readOnly = true)
    fun list(cursor: String?, limit: Int, unreadOnly: Boolean): NotificationPage {
        val user = TaallamContext.require().requireUser()
        val after = cursor?.let(::decodeCursor)
        val size = limit.coerceIn(1, 100)
        val rows = jdbc.query(
            """select id, event_key, category, title, body, deep_link, priority, created_at, read_at from notification.notification
               where user_id = ? and (? = false or read_at is null)
                 and (?::timestamptz is null or (created_at, id) < (?::timestamptz, ?::uuid))
               order by created_at desc, id desc limit ?""",
            { rs, _ ->
                NotificationDto(
                    rs.getObject("id", UUID::class.java), rs.getString("event_key"), rs.getString("category"), rs.getString("title"), rs.getString("body"),
                    rs.getString("deep_link"), rs.getString("priority"), rs.getTimestamp("created_at").toInstant(), rs.getTimestamp("read_at")?.toInstant(),
                )
            },
            user, unreadOnly, after?.first?.let(Timestamp::from), after?.first?.let(Timestamp::from), after?.second, size + 1,
        )
        val unread = jdbc.queryForObject("select count(*) from notification.notification where user_id = ? and read_at is null", Int::class.java, user)!!
        val page = rows.take(size)
        return NotificationPage(page, if (rows.size > size) page.last().let { encodeCursor(it.createdAt, it.id) } else null, unread)
    }

    fun markRead(ids: List<UUID>?, all: Boolean) {
        val user = TaallamContext.require().requireUser()
        val now = Timestamp.from(Instant.now(clock))
        if (all) {
            jdbc.update("update notification.notification set read_at = ? where user_id = ? and read_at is null", now, user)
        } else if (!ids.isNullOrEmpty()) {
            jdbc.batchUpdate(
                "update notification.notification set read_at = ? where user_id = ? and read_at is null and id = ?",
                ids.distinct().take(500).map { arrayOf<Any>(now, user, it) },
            )
        }
    }

    // ---- preferences and devices

    @Transactional(readOnly = true)
    fun preferences(): PreferencesDto = preferencesOf(TaallamContext.require().requireUser())

    fun savePreferences(p: PreferencesDto): PreferencesDto {
        val from = p.quietHours?.from?.let(::parseTime)
        val to = p.quietHours?.to?.let(::parseTime)
        if ((from == null) != (to == null)) throw DomainException("invalid-quiet-hours", "Give both the start and the end of quiet hours")
        val unknown = p.categories.keys - NotificationCategory.entries.map { it.name }.toSet()
        if (unknown.isNotEmpty()) throw DomainException("invalid-category", "Unknown categories: ${unknown.joinToString()}")
        val tenant = TaallamContext.require().requireTenant()
        val user = TaallamContext.require().requireUser()
        jdbc.update(
            """insert into notification.preference(tenant_id, user_id, quiet_from, quiet_to, categories, updated_at) values (?, ?, ?, ?, ?::jsonb, ?)
               on conflict (tenant_id, user_id) do update set quiet_from = excluded.quiet_from, quiet_to = excluded.quiet_to,
               categories = excluded.categories, updated_at = excluded.updated_at""",
            tenant, user, from?.let(java.sql.Time::valueOf), to?.let(java.sql.Time::valueOf),
            json.writeValueAsString(p.categories.mapValues { (_, v) -> v.distinct().map { it.name } }), Timestamp.from(Instant.now(clock)),
        )
        return preferencesOf(user)
    }

    /** A push token belongs to one account: when a shared phone signs in as someone else, the old registration goes. */
    fun registerDevice(d: DeviceDto) {
        if (d.platform !in setOf("ANDROID", "IOS", "WEB", "DESKTOP")) throw DomainException("invalid-platform", "Unknown platform ${d.platform}")
        if (d.pushToken.isBlank() || d.pushToken.length > 4096 || d.deviceId.isBlank() || d.deviceId.length > 200) {
            throw DomainException("invalid-device", "deviceId and pushToken are required")
        }
        val tenant = TaallamContext.require().requireTenant()
        val user = TaallamContext.require().requireUser()
        val now = Timestamp.from(Instant.now(clock))
        jdbc.update("delete from notification.delivery where device_id in (select id from notification.device where push_token = ? and user_id <> ?) and status = 'QUEUED'", d.pushToken, user)
        jdbc.update("delete from notification.device where push_token = ? and user_id <> ?", d.pushToken, user)
        jdbc.update(
            """insert into notification.device(id, tenant_id, user_id, device_key, platform, push_token, app_version, locale, last_seen_at)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?)
               on conflict (tenant_id, user_id, device_key) do update set platform = excluded.platform, push_token = excluded.push_token,
               app_version = excluded.app_version, locale = excluded.locale, last_seen_at = excluded.last_seen_at""",
            Ids.newId(), tenant, user, d.deviceId.trim(), d.platform, d.pushToken.trim(), d.appVersion, d.locale, now,
        )
    }

    private fun preferencesOf(user: UUID): PreferencesDto = jdbc.query(
        "select quiet_from, quiet_to, categories::text as categories from notification.preference where user_id = ?",
        { rs, _ ->
            PreferencesDto(
                rs.getTime("quiet_from")?.let { QuietHours(it.toLocalTime().toString(), rs.getTime("quiet_to")?.toLocalTime()?.toString()) },
                json.readValue<Map<String, List<NotificationChannel>>>(rs.getString("categories")),
            )
        },
        user,
    ).firstOrNull() ?: PreferencesDto()

    private fun zone(tenant: UUID): ZoneId = tenancy.tenantInfo(tenant)?.settings?.timeZone?.let { runCatching { ZoneId.of(it) }.getOrNull() } ?: ZoneId.of("Africa/Cairo")

    private fun parseTime(s: String): LocalTime = runCatching { LocalTime.parse(s) }.getOrNull()
        ?: throw DomainException("invalid-quiet-hours", "Times look like 21:00")

    private fun encodeCursor(at: Instant, id: UUID) =
        Base64.getUrlEncoder().withoutPadding().encodeToString("${at.toEpochMilli()}:${at.nano}:$id".toByteArray(StandardCharsets.UTF_8))

    private fun decodeCursor(c: String): Pair<Instant, UUID> = runCatching {
        val (ms, nanos, id) = String(Base64.getUrlDecoder().decode(c), StandardCharsets.UTF_8).split(':')
        Instant.ofEpochSecond(ms.toLong() / 1000, nanos.toLong()) to UUID.fromString(id)
    }.getOrElse { throw DomainException("invalid-cursor", "The cursor is not valid") }

    companion object {
        /** In-app is always kept (it is the inbox); push for everything; SMS also for attendance, whose alerts are time-critical. */
        fun defaultChannels(category: NotificationCategory): Set<NotificationChannel> =
            if (category == NotificationCategory.ATTENDANCE) setOf(NotificationChannel.IN_APP, NotificationChannel.PUSH, NotificationChannel.SMS)
            else setOf(NotificationChannel.IN_APP, NotificationChannel.PUSH)

        /** Push and SMS wait for the end of the user's quiet hours (which may span midnight); critical messages do not wait. */
        fun afterQuietHours(q: QuietHours?, now: Instant, zone: ZoneId): Instant {
            val from = q?.from?.let { LocalTime.parse(it) } ?: return now
            val to = q.to?.let { LocalTime.parse(it) } ?: return now
            if (from == to) return now
            val local = ZonedDateTime.ofInstant(now, zone)
            val t = local.toLocalTime()
            val inside = if (from < to) t >= from && t < to else t >= from || t < to
            if (!inside) return now
            val end = local.with(to).let { if (!it.isAfter(local)) it.plusDays(1) else it }
            return end.toInstant()
        }
    }
}
