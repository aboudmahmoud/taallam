package app.taallam.communication.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationChannel
import app.taallam.notification.NotificationPriority
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.jobs.JobOutcome
import app.taallam.platform.jobs.JobService
import app.taallam.platform.jobs.JobView
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.readValue
import java.sql.ResultSet
import java.sql.Timestamp
import java.time.Clock
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.util.UUID

data class AudienceDto(
    val roles: Set<String> = emptySet(), val branchIds: Set<UUID> = emptySet(), val gradeNodeIds: Set<UUID> = emptySet(),
    val classIds: Set<UUID> = emptySet(), val userIds: Set<UUID> = emptySet(),
)

/** Contract schema Announcement. */
data class AnnouncementDto(
    val title: LocalizedText, val body: LocalizedText, val audience: AudienceDto, val channels: Set<NotificationChannel> = emptySet(), val critical: Boolean = false,
    val scheduledAt: Instant? = null, val postToConversationId: UUID? = null,
    val id: UUID? = null, val sentAt: Instant? = null, val recipients: Int? = null, val createdAt: Instant? = null, val createdByName: String? = null,
)

/**
 * Announcements (R25): one message from the office to the people it chooses, by role, branch, grade or class. It arrives as a
 * notification in each reader's language and follows their channel choices; asking for SMS also texts those without the app.
 * A sender limited to some branches reaches only the people of those branches.
 */
@Service
class AnnouncementService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val people: PeopleApi, private val academic: AcademicApi, private val curriculum: CurriculumApi,
    private val identity: IdentityApi, private val tenancy: TenancyApi, private val notifications: NotificationApi, private val chat: ChatService,
    private val jobs: JobService, private val tx: TenantTransactions, private val audit: AuditTrail, private val clock: Clock,
) {
    private fun tenant() = TaallamContext.require().requireTenant()
    private fun me() = TaallamContext.require().requireUser()

    fun send(a: AnnouncementDto): JobView {
        val id = tx.newTransaction { save(a, clock.instant()) }
        return jobs.start("announcement") {
            val recipients = if (a.scheduledAt == null) tx.newTransaction { deliver(id) } else null
            JobOutcome(null, mapOf("announcementId" to id, "recipients" to recipients, "scheduledAt" to a.scheduledAt))
        }
    }

    private fun save(a: AnnouncementDto, now: Instant): UUID {
        val (title, body) = listOf(a.title to 200, a.body to 4000).map { (t, max) ->
            if (t.ar.isBlank()) throw DomainException("text-required", "Write the title and the text")
            if (t.ar.length > max || (t.en?.length ?: 0) > max) throw DomainException("text-too-long", "The title has at most 200 characters and the text 4000")
            LocalizedText(t.ar.trim(), t.en?.trim()?.ifEmpty { null })
        }
        val missing = a.channels - setOf(NotificationChannel.IN_APP, NotificationChannel.PUSH, NotificationChannel.SMS)
        if (missing.isNotEmpty()) throw DomainException("channel-not-available", "Not available yet: ${missing.joinToString()}")
        val unknown = a.audience.roles - ROLES
        if (unknown.isNotEmpty()) throw DomainException("invalid-role", "Unknown roles: ${unknown.joinToString()}")
        if (a.scheduledAt != null && (a.scheduledAt <= now || a.scheduledAt > now.plusSeconds(366L * 86_400))) {
            throw DomainException("invalid-schedule", "Choose a time within the next year")
        }
        val audience = scoped(a.audience)
        if (a.scheduledAt == null && recipients(audience).isEmpty()) throw DomainException("no-recipients", "Nobody matches this audience")
        val id = Ids.newId()
        a.postToConversationId?.let { chat.send(it, MessageSendDto(clientMsgId = "announcement-$id", body = "${title.ar}\n${body.ar}")) }
        jdbc.update(
            """insert into communication.announcement (id, tenant_id, title, body, audience, channels, critical, scheduled_at, created_by, created_at)
               values (?, ?, ?::jsonb, ?::jsonb, ?::jsonb, ?::jsonb, ?, ?, ?, ?)""",
            id, tenant(), json.writeValueAsString(title), json.writeValueAsString(body), json.writeValueAsString(audience), json.writeValueAsString(a.channels), a.critical,
            a.scheduledAt?.let(Timestamp::from), me(), Timestamp.from(now),
        )
        audit.record("notifications.announcement.create", "Announcement", id, after = mapOf("title" to title.ar, "audience" to audience, "scheduledAt" to a.scheduledAt))
        return id
    }

    /** Sends a stored announcement once; the row lock keeps two workers from sending it twice. Runs in a transaction. */
    fun deliver(id: UUID): Int {
        val a = jdbc.query("select * from communication.announcement where id = ? and sent_at is null for update", { rs, _ -> rs.toDto() }, id).firstOrNull() ?: return 0
        val sent = identity.contacts(recipients(a.audience)).values.groupBy { if (it.locale == "en") "en" else "ar" }.entries.sumOf { (locale, readers) ->
            fun pick(t: LocalizedText) = if (locale == "en") t.en ?: t.ar else t.ar
            notifications.notify(
                NotificationRequest(
                    readers.map { it.userId }, "announcement.sent", NotificationCategory.ANNOUNCEMENT, mapOf("title" to pick(a.title), "body" to pick(a.body)), dedupKey = "announcement:$id",
                    deepLink = "taallam://notifications", priority = if (a.critical) NotificationPriority.CRITICAL else NotificationPriority.NORMAL, extraChannels = a.channels,
                ),
            )
        }
        jdbc.update("update communication.announcement set sent_at = ?, recipients = ? where id = ?", Timestamp.from(clock.instant()), sent, id)
        return sent
    }

    /** What was sent and what is waiting, newest first; a branch's sender sees their own. */
    @Transactional(readOnly = true)
    fun list(): List<AnnouncementDto> {
        val mine = if (branches() == null) null else me()
        val rows = jdbc.query(
            "select * from communication.announcement where (?::uuid is null or created_by = ?::uuid) order by coalesce(scheduled_at, created_at) desc, id desc limit 200",
            { rs, _ -> rs.toDto() to rs.getObject("created_by", UUID::class.java) }, mine, mine,
        )
        val names = identity.chatIdentities(rows.map { it.second }.distinct())
        return rows.map { (a, by) -> a.copy(createdByName = names[by]?.displayName) }
    }

    // ── who ──

    /** The branches the sender covers; null = all. */
    private fun branches(): Set<UUID>? = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> null
        is AccessScope.Branches -> s.branchIds
        is AccessScope.Department -> s.branchIds
        else -> throw ForbiddenException("not-allowed", "Only the office sends announcements")
    }

    /** The audience as it is kept: whatever is outside the sender's branches does not exist for them. */
    private fun scoped(a: AudienceDto): AudienceDto {
        val mine = branches()
        val allowed = mine ?: tenancy.branchIds().toSet()
        (a.branchIds - allowed).firstOrNull()?.let { throw NotFoundException("Branch", it) }
        val classes = academic.classes(a.classIds)
        a.classIds.firstOrNull { classes[it]?.branchId !in allowed }?.let { throw NotFoundException("Class", it) }
        a.gradeNodeIds.firstOrNull { academic.gradeNode(it)?.branchId !in allowed }?.let { throw NotFoundException("Grade", it) }
        if (a.userIds.isNotEmpty()) {
            val reachable = if (mine == null) identity.contacts(a.userIds).keys else recipients(AudienceDto(branchIds = mine))
            (a.userIds - reachable).firstOrNull()?.let { throw NotFoundException("User", it) }
        }
        return if (mine != null && a.branchIds.isEmpty() && a.classIds.isEmpty() && a.gradeNodeIds.isEmpty() && a.userIds.isEmpty()) a.copy(branchIds = mine) else a
    }

    private fun recipients(a: AudienceDto): Set<UUID> {
        val narrowed = a.classIds.isNotEmpty() || a.gradeNodeIds.isNotEmpty()
        if (a.userIds.isNotEmpty() && a.roles.isEmpty() && a.branchIds.isEmpty() && !narrowed) return a.userIds
        val day = LocalDate.ofInstant(clock.instant(), zone())
        val roles = a.roles.ifEmpty { if (narrowed) setOf("student", "parent") else ROLES }
        val found = a.userIds.toMutableSet()
        if (!narrowed && a.branchIds.isEmpty()) return found + identity.usersHoldingRoles(roles)

        val years = tenancy.branchIds().mapNotNull { academic.activeYear(it)?.id }.distinct().flatMap(academic::classesOfYear)
        val classes = if (narrowed) a.classIds + years.filter { it.gradeNodeId in a.gradeNodeIds }.map { it.id } else years.filter { it.branchId in a.branchIds }.map { it.id }.toSet()
        val students = people.rosters(classes, day).values.flatten().toSet()
        if ("student" in roles) found += identity.usersOfPersons(students).values.flatten()
        if ("parent" in roles) found += people.guardianUsers(students).values.flatten()
        if ("teacher" in roles) {
            val teachers = curriculum.activeAssignments(day).filter { it.classSectionId in classes }.map { it.teacherId }.toSet()
            found += people.staff(teachers).values.mapNotNull { it.userId }
        }
        val offices = roles - setOf("student", "parent", "teacher")
        val where = a.branchIds.ifEmpty { academic.classes(classes).values.map { it.branchId }.toSet() }
        if (offices.isNotEmpty()) where.forEach { found += identity.usersWithRoles(offices, it) }
        return found
    }

    private fun zone(): ZoneId = runCatching { ZoneId.of(tenancy.tenantInfo(tenant())?.settings?.timeZone ?: "Africa/Cairo") }.getOrDefault(ZoneId.of("Africa/Cairo"))

    private fun ResultSet.toDto() = AnnouncementDto(
        json.readValue(getString("title")), json.readValue(getString("body")), json.readValue(getString("audience")), json.readValue(getString("channels")), getBoolean("critical"),
        getTimestamp("scheduled_at")?.toInstant(), null, getObject("id", UUID::class.java), getTimestamp("sent_at")?.toInstant(), getInt("recipients").takeUnless { wasNull() },
        getTimestamp("created_at").toInstant(),
    )

    companion object {
        private val ROLES = setOf("owner", "branch-manager", "supervisor", "teacher", "student", "parent", "accountant", "registrar", "external-learner")
    }
}

/** Sends scheduled announcements when their time comes. */
@Component
class AnnouncementScheduler(
    private val jdbc: JdbcTemplate, private val service: AnnouncementService, private val tenancy: TenancyApi, private val tx: TenantTransactions, private val clock: Clock,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.announcements.interval-ms:60000}", initialDelayString = "\${taallam.announcements.initial-delay-ms:60000}")
    fun sweep() {
        for (tenant in tenancy.activeTenantIds()) {
            try {
                tx.asSystem(tenant) {
                    jdbc.queryForList("select id from communication.announcement where sent_at is null and scheduled_at <= ?", UUID::class.java, Timestamp.from(clock.instant()))
                        .forEach { service.deliver(it!!) }
                }
            } catch (e: Exception) {
                log.error("Scheduled announcements failed for tenant {}", tenant, e)
            }
        }
    }
}
