package app.taallam.support.internal

import app.taallam.files.FileAccessResolver
import app.taallam.files.FilesApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.Authz
import app.taallam.platform.security.RequiresPermission
import org.springframework.http.HttpHeaders
import org.springframework.http.HttpStatus
import org.springframework.http.ResponseEntity
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PatchMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestHeader
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.sql.Timestamp
import java.time.DayOfWeek
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

/** Contract schema PrivacyRequest. */
data class PrivacyRequestDto(
    val id: UUID, val kind: String, val subjectUserId: UUID, val subjectName: String?, val requestedBy: UUID, val requestedByName: String?, val details: String?,
    val status: String, val dueAt: Instant, val overdue: Boolean, val response: String?, val resultFileId: UUID?, val createdAt: Instant, val version: Long,
)

data class PrivacyRequestBody(val kind: String, val subjectUserId: UUID, val details: String? = null)

data class PrivacyAnswerBody(val status: String, val response: String? = null, val resultFileId: UUID? = null)

/**
 * Data-subject requests (Law 151/2020): anyone may ask to see, correct, delete, restrict or take away their own data, and a
 * parent their child's. The office works through them before [PrivacyRequestDto.dueAt] and answers with a text and, for a
 * copy of the data, a file that only the office and the person who asked can open.
 */
@Service
class PrivacyService(
    private val jdbc: JdbcTemplate, private val access: SupportAccess, private val identity: IdentityApi, private val files: FilesApi,
    private val notifications: NotificationApi, private val audit: AuditTrail,
) {
    private fun handles() = Authz.has("common:privacy:view")

    @Transactional(readOnly = true)
    fun list(): List<PrivacyRequestDto> =
        if (handles()) query("true order by case when status in ('COMPLETED', 'REJECTED') then 1 else 0 end, due_at, id limit 500")
        else query("requested_by = ? order by created_at desc, id desc", access.me())

    @Transactional
    fun create(b: PrivacyRequestBody): PrivacyRequestDto {
        if (b.kind !in KINDS) throw DomainException("invalid-kind", "Unknown kind of request")
        val details = b.details?.trim()?.ifEmpty { null }
        if (details != null && details.length > 2000) throw DomainException("details-too-long", "At most 2000 characters")
        if (details == null && b.kind == "CORRECTION") throw DomainException("details-required", "Say what is wrong and what it should be")
        val me = access.me()
        val mine = b.subjectUserId == me || access.callerStudents()?.let { b.subjectUserId in identity.usersOfPersons(it).values.flatten() } == true
        if (!mine) throw NotFoundException("User", b.subjectUserId)
        val open = jdbc.queryForObject(
            "select count(*) from support.privacy_request where subject_user_id = ? and requested_by = ? and kind = ? and status not in ('COMPLETED', 'REJECTED')",
            Int::class.java, b.subjectUserId, me, b.kind,
        )!!
        if (open > 0) throw ConflictException("request-open", "The same request is still being handled")
        val id = Ids.newId()
        val now = Timestamp.from(access.now())
        val due = dueBy(access.today())
        jdbc.update(
            "insert into support.privacy_request (id, tenant_id, kind, subject_user_id, requested_by, details, due_at, created_at, updated_at) values (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            id, access.tenant(), b.kind, b.subjectUserId, me, details, Timestamp.from(due.atTime(23, 59).atZone(access.zone()).toInstant()), now, now,
        )
        audit.record("common.privacy-request.create", "PrivacyRequest", id, after = mapOf("kind" to b.kind, "subject" to b.subjectUserId))
        val created = query("id = ?", id).single()
        notifications.notify(
            NotificationRequest(
                identity.usersWithRoles(setOf("owner"), null), "privacy.request-created", NotificationCategory.SYSTEM,
                mapOf("name" to created.requestedByName.orEmpty(), "dueOn" to due.toString()), dedupKey = "privacy:$id", deepLink = "taallam://privacy/$id",
            ),
        )
        return created
    }

    @Transactional
    fun answer(id: UUID, b: PrivacyAnswerBody, ifMatch: String?): PrivacyRequestDto {
        val r = query("id = ?", id).firstOrNull() ?: throw NotFoundException("PrivacyRequest", id)
        if (r.status in CLOSED) throw ConflictException("request-closed", "This request is already answered")
        if (b.status !in STATUSES) throw DomainException("invalid-status", "Unknown status")
        val response = b.response?.trim()?.ifEmpty { null } ?: r.response
        if (b.status in CLOSED && response == null) throw DomainException("response-required", "Write the answer for the person who asked")
        if (response != null && response.length > 4000) throw DomainException("response-too-long", "At most 4000 characters")
        b.resultFileId?.let { files.requireOwnReadyFile(it) }
        val changed = jdbc.update(
            "update support.privacy_request set status = ?, response = ?, result_file_id = coalesce(?::uuid, result_file_id), updated_at = ?, version = version + 1 where id = ? and version = ?",
            b.status, response, b.resultFileId, Timestamp.from(access.now()), id, ifMatch?.trim('"')?.toLongOrNull() ?: r.version,
        )
        if (changed == 0) throw ConflictException("stale", "Someone else changed this request; open it again")
        audit.record("common.privacy-request.update", "PrivacyRequest", id, before = mapOf("status" to r.status), after = mapOf("status" to b.status))
        if (b.status in CLOSED) {
            notifications.notify(
                NotificationRequest(
                    listOf(r.requestedBy), "privacy.request-answered", NotificationCategory.SYSTEM, mapOf("response" to response!!), dedupKey = "privacy-answer:$id", deepLink = "taallam://privacy/$id",
                ),
            )
        }
        return query("id = ?", id).single()
    }

    @Transactional(readOnly = true)
    fun canReadFile(fileId: UUID): Boolean? {
        val by = jdbc.queryForList("select requested_by from support.privacy_request where result_file_id = ?", UUID::class.java, fileId)
        return if (by.isEmpty()) null else handles() || TaallamContext.current()?.userId in by
    }

    private fun query(where: String, vararg args: Any?): List<PrivacyRequestDto> {
        val now = access.now()
        val rows = jdbc.query("select * from support.privacy_request where $where", { rs, _ ->
            val status = rs.getString("status")
            val due = rs.getTimestamp("due_at").toInstant()
            PrivacyRequestDto(
                rs.getObject("id", UUID::class.java), rs.getString("kind"), rs.getObject("subject_user_id", UUID::class.java), null, rs.getObject("requested_by", UUID::class.java), null,
                rs.getString("details"), status, due, status !in CLOSED && due < now, rs.getString("response"), rs.getObject("result_file_id", UUID::class.java),
                rs.getTimestamp("created_at").toInstant(), rs.getLong("version"),
            )
        }, *args)
        val names = access.names(rows.flatMap { listOf(it.subjectUserId, it.requestedBy) })
        return rows.map { it.copy(subjectName = names[it.subjectUserId], requestedByName = names[it.requestedBy]) }
    }

    companion object {
        private val KINDS = setOf("ACCESS", "CORRECTION", "DELETION", "RESTRICTION", "PORTABILITY")
        private val CLOSED = setOf("COMPLETED", "REJECTED")
        private val STATUSES = CLOSED + setOf("VERIFYING", "IN_PROGRESS")

        /** Six working days (Sunday to Thursday) after [day]. */
        fun dueBy(day: LocalDate): LocalDate =
            generateSequence(day.plusDays(1)) { it.plusDays(1) }.filter { it.dayOfWeek != DayOfWeek.FRIDAY && it.dayOfWeek != DayOfWeek.SATURDAY }.elementAt(5)
    }
}

@Component
class PrivacyFileAccess(private val privacy: PrivacyService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = privacy.canReadFile(fileId)
}

/** Not behind the support feature: these rights do not depend on the institution's plan. */
@RestController
@RequestMapping("/api/v1/privacy/requests")
class PrivacyController(private val service: PrivacyService) {
    @GetMapping
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun list(): List<PrivacyRequestDto> = service.list()

    @PostMapping
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    @ResponseStatus(HttpStatus.CREATED)
    fun create(@RequestBody b: PrivacyRequestBody): PrivacyRequestDto = service.create(b)

    @PatchMapping("/{id}")
    @RequiresPermission("common:privacy:manage")
    fun answer(@PathVariable id: UUID, @RequestBody b: PrivacyAnswerBody, @RequestHeader(HttpHeaders.IF_MATCH, required = false) ifMatch: String?): ResponseEntity<PrivacyRequestDto> =
        service.answer(id, b, ifMatch).let { ResponseEntity.ok().eTag(it.version.toString()).body(it) }
}
