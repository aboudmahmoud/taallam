package app.taallam.addons.internal

import app.taallam.academic.AcademicApi
import app.taallam.booking.TutoringSessions
import app.taallam.curriculum.CurriculumApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.scheduling.SchedulingApi
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.ObjectProvider
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.dao.DuplicateKeyException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import tools.jackson.databind.json.JsonMapper
import java.net.URI
import java.net.URLEncoder
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.security.SecureRandom
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.util.Base64
import java.util.UUID

data class MeetingRequest(val title: String, val startsAt: Instant, val durationMinutes: Int, val timeZone: String)
data class Meeting(val ref: String?, val joinUrl: String, val hostUrl: String)

/** A video meeting provider (M34). Each is available only when its settings are configured on the server. */
interface MeetingProvider {
    val key: String
    fun create(request: MeetingRequest): Meeting

    /** Removes a meeting made by [create]. */
    fun cancel(ref: String)
}

class MeetingProviderException(message: String, cause: Throwable? = null) : RuntimeException(message, cause)

/** Jitsi Meet: a room exists as soon as someone opens its address, so a long random name is what keeps strangers out. */
class JitsiProvider(private val baseUrl: String) : MeetingProvider {
    override val key = "JITSI"
    private val random = SecureRandom()

    override fun create(request: MeetingRequest): Meeting {
        val room = "taallam-" + Base64.getUrlEncoder().withoutPadding().encodeToString(ByteArray(18).also(random::nextBytes))
        val url = "${baseUrl.trimEnd('/')}/$room"
        return Meeting(null, url, url)
    }

    override fun cancel(ref: String) = Unit
}

/** Zoom with a server-to-server OAuth app of the institution's Zoom account. */
class ZoomProvider(
    private val accountId: String, private val clientId: String, private val clientSecret: String, private val json: JsonMapper,
    private val oauthUrl: String = "https://zoom.us", private val apiUrl: String = "https://api.zoom.us/v2",
    private val http: HttpClient = HttpClient.newBuilder().connectTimeout(Duration.ofSeconds(10)).build(),
) : MeetingProvider {
    override val key = "ZOOM"

    private fun send(b: HttpRequest.Builder): HttpResponse<String> =
        try { http.send(b.timeout(Duration.ofSeconds(20)).build(), HttpResponse.BodyHandlers.ofString()) } catch (e: java.io.IOException) { throw MeetingProviderException("Zoom cannot be reached", e) }

    private fun token(): String {
        val basic = Base64.getEncoder().encodeToString("$clientId:$clientSecret".toByteArray())
        val r = send(
            HttpRequest.newBuilder(URI("$oauthUrl/oauth/token?grant_type=account_credentials&account_id=${URLEncoder.encode(accountId, Charsets.UTF_8)}"))
                .header("Authorization", "Basic $basic").POST(HttpRequest.BodyPublishers.noBody()),
        )
        if (r.statusCode() != 200) throw MeetingProviderException("Zoom refused the credentials (${r.statusCode()})")
        return json.readTree(r.body()).get("access_token").asString()
    }

    override fun create(request: MeetingRequest): Meeting {
        val body = mapOf(
            "topic" to request.title.take(200), "type" to 2, "start_time" to request.startsAt.toString(), "duration" to request.durationMinutes, "timezone" to request.timeZone,
            // Students wait until the teacher lets them in, and nothing is recorded to Zoom's cloud.
            "settings" to mapOf("waiting_room" to true, "join_before_host" to false, "auto_recording" to "none"),
        )
        val r = send(
            HttpRequest.newBuilder(URI("$apiUrl/users/me/meetings")).header("Authorization", "Bearer ${token()}").header("Content-Type", "application/json")
                .POST(HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body))),
        )
        if (r.statusCode() != 201) throw MeetingProviderException("Zoom did not create the meeting (${r.statusCode()})")
        val n = json.readTree(r.body())
        return Meeting(n.get("id").asString(), n.get("join_url").asString(), n.get("start_url").asString())
    }

    override fun cancel(ref: String) {
        val r = send(HttpRequest.newBuilder(URI("$apiUrl/meetings/$ref")).header("Authorization", "Bearer ${token()}").DELETE())
        if (r.statusCode() !in setOf(204, 404)) throw MeetingProviderException("Zoom did not delete the meeting (${r.statusCode()})")
    }
}

class MeetingProviders(private val list: List<MeetingProvider>) {
    val keys: List<String> get() = list.map { it.key }
    fun get(key: String): MeetingProvider? = list.firstOrNull { it.key == key }
}

@Configuration(proxyBeanMethods = false)
class MeetingProviderConfig {
    @Bean
    fun meetingProviders(
        @Value("\${taallam.liveclass.jitsi.base-url:}") jitsi: String,
        @Value("\${taallam.liveclass.zoom.account-id:}") zoomAccount: String,
        @Value("\${taallam.liveclass.zoom.client-id:}") zoomClient: String,
        @Value("\${taallam.liveclass.zoom.client-secret:}") zoomSecret: String,
        extra: ObjectProvider<MeetingProvider>,
        json: JsonMapper,
    ): MeetingProviders = MeetingProviders(
        extra.orderedStream().toList() + buildList {
            if (jitsi.isNotBlank()) add(JitsiProvider(jitsi))
            if (zoomAccount.isNotBlank() && zoomClient.isNotBlank() && zoomSecret.isNotBlank()) add(ZoomProvider(zoomAccount, zoomClient, zoomSecret, json))
        },
    )
}

data class LiveClassBody(val provider: String, val timetableEntryId: UUID? = null, val tutoringSessionId: UUID? = null, val startsAt: Instant, val durationMinutes: Int)

@com.fasterxml.jackson.annotation.JsonInclude(com.fasterxml.jackson.annotation.JsonInclude.Include.NON_NULL)
data class LiveClassDto(
    val id: UUID, val provider: String, val title: LocalizedText, val startsAt: Instant, val durationMinutes: Int, val joinUrl: String,
    /** Opens the meeting as its host: for the teacher and whoever created it only. */
    val hostUrl: String? = null, val teacherId: UUID,
)

data class LiveClassList(val providers: List<String>, val items: List<LiveClassDto>)

/** M34 live classes: an online meeting for a timetable lesson or a tutoring session. */
@Service
class LiveClassService(
    private val jdbc: JdbcTemplate, private val json: JsonMapper, private val access: AddonAccess, private val people: PeopleApi, private val academic: AcademicApi, private val curriculum: CurriculumApi,
    private val scheduling: SchedulingApi, private val tutoring: TutoringSessions, private val identity: IdentityApi, private val providers: MeetingProviders, private val notifications: NotificationApi,
    private val tx: TenantTransactions, private val audit: AuditTrail,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    private data class Target(val title: LocalizedText, val branchId: UUID, val teacherId: UUID, val classId: UUID?, val groupId: UUID?, val learners: List<UUID>)

    private data class Row(
        val id: UUID, val provider: String, val ref: String?, val title: LocalizedText, val session: UUID?, val branchId: UUID, val teacherId: UUID, val classId: UUID?, val groupId: UUID?,
        val startsAt: Instant, val minutes: Int, val joinUrl: String, val hostUrl: String, val createdBy: UUID,
    )

    private fun target(b: LiveClassBody): Target {
        if ((b.timetableEntryId == null) == (b.tutoringSessionId == null)) throw DomainException("lesson-or-session", "Choose a lesson or a tutoring session")
        if (b.tutoringSessionId != null) {
            val s = tutoring.session(b.tutoringSessionId) ?: throw NotFoundException("TutoringSession", b.tutoringSessionId)
            return Target(s.title, s.branchId, s.teacherId, null, null, s.learnerIds)
        }
        val day = LocalDate.ofInstant(b.startsAt, access.zone())
        val l = scheduling.lesson(b.timetableEntryId!!, day) ?: throw DomainException("no-lesson-that-day", "This lesson is not taught on $day")
        val subject = academic.subject(l.subjectId)?.name ?: LocalizedText("حصة", "Lesson")
        val klass = l.classSectionId?.let { academic.classInfo(it) }
        val group = l.electiveGroupId?.let { curriculum.electiveGroups(listOf(it))[it] }
        val branch = klass?.branchId ?: group?.let { academic.year(it.academicYearId)?.branchId } ?: throw NotFoundException("Lesson", b.timetableEntryId)
        val who = klass?.name ?: group!!.name
        val learners = l.classSectionId?.let { people.rosters(listOf(it), day)[it] } ?: curriculum.electiveMembers(listOf(l.electiveGroupId!!), day)[l.electiveGroupId].orEmpty()
        return Target(LocalizedText("${subject.ar} — ${who.ar}", "${subject.en ?: subject.ar} — ${who.en ?: who.ar}"), branch, l.teacherId, l.classSectionId, l.electiveGroupId, learners)
    }

    /** The provider is called outside any transaction; if saving fails afterwards, the meeting is removed again. */
    fun create(b: LiveClassBody): LiveClassDto {
        val provider = providers.get(b.provider) ?: throw DomainException("provider-not-configured", "${b.provider} is not set up on this server", mapOf("available" to providers.keys))
        if (b.durationMinutes !in 5..600) throw DomainException("invalid-duration", "The class lasts 5 to 600 minutes")
        if (b.startsAt.plusSeconds(b.durationMinutes * 60L).isBefore(access.now())) throw DomainException("starts-in-past", "The class is over")
        val t = tx.newTransaction {
            val t = target(b)
            val scope = access.scope()
            if (scope is AccessScope.Assignments && scope.teacherId != t.teacherId) throw NotFoundException("Lesson", b.timetableEntryId ?: b.tutoringSessionId!!)
            access.inBranch(t.branchId).let { if (!it) throw NotFoundException("Lesson", b.timetableEntryId ?: b.tutoringSessionId!!) }
            if (existing(b) != null) throw ConflictException("live-class-exists", "This lesson already has a live class")
            t
        }
        val meeting = try {
            provider.create(MeetingRequest(t.title.ar, b.startsAt, b.durationMinutes, access.zone().id))
        } catch (e: MeetingProviderException) {
            log.warn("Live class provider {} failed", b.provider, e)
            throw DomainException("provider-failed", "The meeting service did not answer. Try again")
        }
        return try {
            tx.newTransaction { save(b, t, meeting) }
        } catch (e: RuntimeException) {
            meeting.ref?.let { ref -> runCatching { provider.cancel(ref) }.onFailure { log.warn("Meeting {} was left at {}", ref, b.provider, it) } }
            throw e
        }
    }

    private fun existing(b: LiveClassBody): UUID? = (
        if (b.tutoringSessionId != null) jdbc.queryForList("select id from addon_liveclass.live_class where tutoring_session_id = ? and cancelled_at is null", UUID::class.java, b.tutoringSessionId)
        else jdbc.queryForList("select id from addon_liveclass.live_class where timetable_entry_id = ? and starts_at = ? and cancelled_at is null", UUID::class.java, b.timetableEntryId, ts(b.startsAt))
        ).firstOrNull()

    private fun save(b: LiveClassBody, t: Target, m: Meeting): LiveClassDto {
        val id = Ids.newId()
        try {
            jdbc.update(
                """insert into addon_liveclass.live_class (id, tenant_id, provider, provider_ref, title, timetable_entry_id, tutoring_session_id, branch_id, teacher_id, class_section_id, elective_group_id, starts_at, duration_minutes, join_url, host_url, created_at, created_by)
                   values (?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                id, tenant(), b.provider, m.ref, json.writeValueAsString(t.title), b.timetableEntryId, b.tutoringSessionId, t.branchId, t.teacherId, t.classId, t.groupId, ts(b.startsAt), b.durationMinutes,
                m.joinUrl, m.hostUrl, ts(access.now()), user(),
            )
        } catch (e: DuplicateKeyException) {
            throw ConflictException("live-class-exists", "This lesson already has a live class")
        }
        b.tutoringSessionId?.let { tutoring.setOnlineUrl(it, m.joinUrl) }
        val users = (identity.usersOfPersons(t.learners).values.flatten() + people.guardianUsers(t.learners).values.flatten()).distinct()
        if (users.isNotEmpty()) {
            notifications.notify(NotificationRequest(users, "liveclass.created", NotificationCategory.SCHEDULE, mapOf("title" to t.title.ar, "startsAt" to access.shown(b.startsAt)), dedupKey = "liveclass:$id", deepLink = "taallam://live/$id"))
        }
        audit.record("liveclass.create", "LiveClass", id, after = mapOf("provider" to b.provider, "startsAt" to b.startsAt))
        return dto(rows("where id = ?", id).single())
    }

    private fun rows(tail: String, vararg args: Any): List<Row> = jdbc.query(
        """select id, provider, provider_ref, title::text as title, tutoring_session_id, branch_id, teacher_id, class_section_id, elective_group_id, starts_at, duration_minutes, join_url, host_url, created_by
           from addon_liveclass.live_class $tail""",
        { rs, _ ->
            Row(
                rs.uuid("id")!!, rs.getString("provider"), rs.getString("provider_ref"), json.text(rs.getString("title")), rs.uuid("tutoring_session_id"), rs.uuid("branch_id")!!, rs.uuid("teacher_id")!!,
                rs.uuid("class_section_id"), rs.uuid("elective_group_id"), rs.at("starts_at")!!, rs.getInt("duration_minutes"), rs.getString("join_url"), rs.getString("host_url"), rs.uuid("created_by")!!,
            )
        },
        *args,
    )

    private fun dto(r: Row): LiveClassDto =
        LiveClassDto(r.id, r.provider, r.title, r.startsAt, r.minutes, r.joinUrl, if (r.createdBy == user() || r.teacherId == access.staffId()) r.hostUrl else null, r.teacherId)

    /** Classes not finished yet that the caller teaches, attends (or whose child does), or runs the branch of. */
    @Transactional(readOnly = true)
    fun list(): LiveClassList {
        val live = rows("where cancelled_at is null and starts_at + make_interval(mins => duration_minutes) > ? order by starts_at limit 500", ts(access.now()))
        val family = access.family()
        val seen = if (family == null) {
            val me = (access.scope() as? AccessScope.Assignments)?.teacherId
            live.filter { if (me != null) it.teacherId == me else access.inBranch(it.branchId) }
        } else {
            val classes = people.currentClasses(family).values.toSet()
            val groups = curriculum.electiveGroupsOfStudents(family, access.today()).values.flatten().toSet()
            live.filter { r -> r.classId in classes || r.groupId in groups || r.session?.let { s -> tutoring.session(s)?.learnerIds?.any { it in family } } == true }
        }
        return LiveClassList(providers.keys, seen.map(::dto))
    }

    fun cancel(id: UUID) {
        val r = tx.newTransaction {
            val r = rows("where id = ? and cancelled_at is null for update", id).firstOrNull() ?: throw NotFoundException("LiveClass", id)
            val scope = access.scope()
            if (if (scope is AccessScope.Assignments) scope.teacherId != r.teacherId else !access.inBranch(r.branchId)) throw NotFoundException("LiveClass", id)
            jdbc.update("update addon_liveclass.live_class set cancelled_at = ? where id = ?", ts(access.now()), id)
            r.session?.let { tutoring.setOnlineUrl(it, null) }
            audit.record("liveclass.cancel", "LiveClass", id)
            r
        }
        if (r.ref != null) runCatching { providers.get(r.provider)?.cancel(r.ref) }.onFailure { log.warn("Meeting {} was left at {}", r.ref, r.provider, it) }
    }
}
