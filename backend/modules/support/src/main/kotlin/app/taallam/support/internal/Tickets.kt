package app.taallam.support.internal

import app.taallam.identity.IdentityApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.persistence.Versioning
import app.taallam.tenancy.TenancyApi
import org.slf4j.LoggerFactory
import org.springframework.dao.OptimisticLockingFailureException
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.RowMapper
import org.springframework.scheduling.annotation.Scheduled
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.sql.ResultSet
import java.sql.Timestamp
import java.time.Duration
import java.time.Instant
import java.util.UUID

data class TicketCommentDto(val id: UUID, val authorId: UUID, val authorName: String?, val body: String, val internal: Boolean, val createdAt: Instant)

/** Contract schema Ticket. */
data class TicketDto(
    val id: UUID,
    val number: String,
    val kind: String,
    val category: String,
    val subject: String,
    val body: String,
    val studentId: UUID?,
    val studentName: String?,
    val branchId: UUID,
    val raisedBy: UUID,
    val raisedByName: String?,
    val status: String,
    val priority: String,
    val assigneeId: UUID?,
    val assigneeName: String?,
    val slaDueAt: Instant,
    val overdue: Boolean,
    val firstResponseAt: Instant?,
    val resolvedAt: Instant?,
    val satisfaction: Int?,
    val createdAt: Instant,
    val version: Long,
    val comments: List<TicketCommentDto>? = null,
)

/** Create and merge-patch body: every field optional, rules decide who may change what. */
data class TicketWriteDto(
    val kind: String? = null,
    val category: String? = null,
    val subject: String? = null,
    val body: String? = null,
    val studentId: UUID? = null,
    val status: String? = null,
    val priority: String? = null,
    val assigneeId: UUID? = null,
    val satisfaction: Int? = null,
)

data class CommentWriteDto(val body: String, val internal: Boolean = false)

data class TicketPageDto(val items: List<TicketDto>, val nextCursor: String?)

/**
 * Tickets (R10.3). Students and parents raise complaints, suggestions and requests; the office of the branch and the
 * person a ticket is assigned to work it. The SLA clock depends on the priority; overdue tickets are announced once to
 * the assignee (or the branch managers). Internal comments are never shown to the person who raised the ticket.
 */
@Service
class TicketService(
    private val jdbc: JdbcTemplate,
    private val access: SupportAccess,
    private val people: PeopleApi,
    private val identity: IdentityApi,
    private val audit: AuditTrail,
) {
    @Transactional(readOnly = true)
    fun list(status: String?, cursor: String?, limit: Int?): TicketPageDto {
        val size = (limit ?: 50).coerceIn(1, 200)
        val offset = cursor?.toIntOrNull()?.coerceAtLeast(0) ?: 0
        val (filter, args) = visibility()
        val rows = jdbc.query(
            "select * from support.ticket t where ($filter) ${if (status != null) "and t.status = ?" else ""} order by t.created_at desc limit ? offset ?",
            mapper(), *(args + listOfNotNull(status) + listOf(size + 1, offset)).toTypedArray<Any>(),
        )
        return TicketPageDto(named(rows.take(size)), if (rows.size > size) (offset + size).toString() else null)
    }

    /** Tickets raised in [from, to) that the caller may see, oldest first, for reports. */
    @Transactional(readOnly = true)
    fun between(from: Instant, to: Instant, max: Int): List<TicketDto> {
        val (filter, args) = visibility()
        return jdbc.query(
            "select * from support.ticket t where ($filter) and t.created_at >= ? and t.created_at < ? order by t.created_at limit ?",
            mapper(), *(args + listOf(Timestamp.from(from), Timestamp.from(to), max)).toTypedArray<Any>(),
        )
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): TicketDto {
        val t = load(id)
        val staffView = canManage(t)
        val comments = jdbc.query(
            "select * from support.ticket_comment where ticket_id = ? ${if (staffView) "" else "and not internal"} order by created_at", { rs, _ ->
                TicketCommentDto(rs.uuid("id"), rs.uuid("author_id"), null, rs.getString("body"), rs.getBoolean("internal"), rs.getTimestamp("created_at").toInstant())
            }, id,
        )
        val names = access.names(comments.map { it.authorId })
        return named(listOf(t)).single().copy(comments = comments.map { it.copy(authorName = names[it.authorId]) })
    }

    @Transactional
    fun create(w: TicketWriteDto): TicketDto {
        val kind = w.kind?.uppercase() ?: throw DomainException("kind-required", "Choose complaint, suggestion or request")
        if (kind !in KINDS) throw DomainException("invalid-kind", "Unknown ticket kind")
        val subject = w.subject?.trim()?.takeIf { it.isNotEmpty() }?.take(200) ?: throw DomainException("subject-required", "Write a subject")
        val body = w.body?.trim()?.takeIf { it.isNotEmpty() } ?: throw DomainException("body-required", "Describe the issue")
        if (body.length > 5000) throw DomainException("body-too-long", "At most 5000 characters")
        val category = w.category?.trim()?.takeIf { it.isNotEmpty() }?.take(60) ?: "GENERAL"
        val priority = (w.priority?.uppercase() ?: "NORMAL").also { if (it !in SLA_HOURS) throw DomainException("invalid-priority", "Unknown priority") }
        val mine = access.callerStudents()
        val student = when {
            w.studentId != null -> w.studentId.also { if (mine != null && it !in mine) throw NotFoundException("Student", it) }
            mine?.size == 1 -> mine.single()
            else -> null
        }
        val branch = student?.let { people.studentBranches(listOf(it))[it] }
            ?: access.callerStaffId()?.let { people.staff(listOf(it))[it]?.branchId }
            ?: access.officeBranches()?.singleOrNull()
            ?: throw DomainException("student-required", "Choose the student this is about")
        if (student != null && mine == null && !access.officeSees(branch) && access.callerStaffId()?.let { student in access.teacherStudents(it) } != true) {
            throw NotFoundException("Student", student)
        }
        val now = access.now()
        val id = Ids.newId()
        val year = access.today().year
        val no = jdbc.queryForObject(
            """insert into support.ticket_counter (tenant_id, year, next_no) values (?, ?, 1)
               on conflict (tenant_id, year) do update set next_no = support.ticket_counter.next_no + 1 returning next_no""",
            Int::class.java, access.tenant(), year,
        )!!
        val number = "T-$year-${no.toString().padStart(6, '0')}"
        jdbc.update(
            """insert into support.ticket (id, tenant_id, branch_id, number, raised_by, student_id, kind, category, subject, body, priority, sla_due_at, created_at, updated_at)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            id, access.tenant(), branch, number, access.me(), student, kind, category, subject, body, priority,
            Timestamp.from(now.plus(sla(priority))), Timestamp.from(now), Timestamp.from(now),
        )
        audit.record("support.ticket.create", "Ticket", id, null, mapOf("number" to number, "kind" to kind, "category" to category))
        access.notify(identity.usersWithRoles(setOf("branch-manager"), branch), "support.ticket-created", mapOf("ticket.number" to number, "ticket.subject" to subject), "ticket-created:$id", "/support/tickets/$id")
        return get(id)
    }

    @Transactional
    fun update(id: UUID, w: TicketWriteDto, ifMatch: String?): TicketDto {
        val t = load(id)
        Versioning.parse(ifMatch)?.let { if (it != t.version) throw OptimisticLockingFailureException("Ticket $id version $it is stale") }
        val manager = canManage(t)
        val raiser = t.raisedBy == access.me()
        if (!manager && !raiser) throw ForbiddenException("not-ticket-handler", "Only the office or the assignee works this ticket")
        val now = access.now()
        var status = t.status
        var priority = t.priority
        var assignee = t.assigneeId
        var satisfaction = t.satisfaction
        var category = t.category
        w.status?.uppercase()?.let { s ->
            if (s !in STATUSES) throw DomainException("invalid-status", "Unknown status")
            if (!manager) {
                // The person who raised it may close a resolved ticket or reopen it.
                val ok = (s == "CLOSED" && t.status == "RESOLVED") || (s == "OPEN" && t.status in setOf("RESOLVED", "CLOSED"))
                if (!ok) throw ForbiddenException("not-ticket-handler", "You can close a resolved ticket or reopen it")
            }
            status = s
        }
        if (manager) {
            w.priority?.uppercase()?.let { if (it !in SLA_HOURS) throw DomainException("invalid-priority", "Unknown priority"); priority = it }
            w.category?.trim()?.takeIf { it.isNotEmpty() }?.let { category = it.take(60) }
            w.assigneeId?.let { a ->
                val who = identity.chatIdentities(listOf(a))[a] ?: throw NotFoundException("User", a)
                if (who.roleKeys.none { it in STAFF_ROLES }) throw DomainException("assignee-not-staff", "Assign the ticket to a staff member")
                assignee = a
            }
        } else if (w.priority != null || w.assigneeId != null || w.category != null) {
            throw ForbiddenException("not-ticket-handler", "Only the office changes priority, category or assignee")
        }
        w.satisfaction?.let { s ->
            if (!raiser) throw ForbiddenException("not-raiser", "Only the person who raised the ticket rates it")
            if (s !in 1..5) throw DomainException("invalid-satisfaction", "Rate from 1 to 5")
            if (status !in setOf("RESOLVED", "CLOSED")) throw DomainException("ticket-not-resolved", "Rate the ticket once it is resolved")
            satisfaction = s
        }
        val resolvedAt = when {
            status in setOf("RESOLVED", "CLOSED") -> t.resolvedAt ?: now
            else -> null
        }
        val due = if (priority != t.priority) t.createdAt.plus(sla(priority)) else t.slaDueAt
        jdbc.update(
            """update support.ticket set status = ?, priority = ?, category = ?, assignee_id = ?, satisfaction = ?, resolved_at = ?, sla_due_at = ?,
               sla_notified_at = case when ? then null else sla_notified_at end, version = version + 1, updated_at = ? where id = ?""",
            status, priority, category, assignee, satisfaction, resolvedAt?.let(Timestamp::from), Timestamp.from(due), due != t.slaDueAt, Timestamp.from(now), id,
        )
        audit.record(
            "support.ticket.update", "Ticket", id,
            mapOf("status" to t.status, "priority" to t.priority, "assigneeId" to t.assigneeId, "satisfaction" to t.satisfaction),
            mapOf("status" to status, "priority" to priority, "assigneeId" to assignee, "satisfaction" to satisfaction),
        )
        val vars = mapOf("ticket.number" to t.number, "ticket.subject" to t.subject, "ticket.status" to status)
        if (assignee != null && assignee != t.assigneeId) access.notify(listOf(assignee), "support.ticket-assigned", vars, "ticket-assigned:$id:$assignee", "/support/tickets/$id")
        if (status != t.status && !raiser) access.notify(listOf(t.raisedBy), "support.ticket-updated", vars, "ticket-status:$id:$status:${now.epochSecond}", "/support/tickets/$id")
        return get(id)
    }

    @Transactional
    fun comment(id: UUID, c: CommentWriteDto): TicketCommentDto {
        val t = load(id)
        val manager = canManage(t)
        val body = c.body.trim().ifEmpty { throw DomainException("body-required", "Write a comment") }
        if (body.length > 5000) throw DomainException("body-too-long", "At most 5000 characters")
        if (c.internal && !manager) throw ForbiddenException("not-ticket-handler", "Only staff write internal notes")
        if (t.status == "CLOSED") throw DomainException("ticket-closed", "Reopen the ticket to comment")
        val now = access.now()
        val cid = Ids.newId()
        jdbc.update(
            "insert into support.ticket_comment (id, tenant_id, ticket_id, author_id, body, internal, created_at) values (?, ?, ?, ?, ?, ?, ?)",
            cid, access.tenant(), id, access.me(), body, c.internal, Timestamp.from(now),
        )
        val firstResponse = manager && !c.internal && t.firstResponseAt == null && t.raisedBy != access.me()
        jdbc.update(
            "update support.ticket set updated_at = ?, first_response_at = case when ? then ? else first_response_at end, status = case when ? and status = 'OPEN' then 'IN_PROGRESS' else status end where id = ?",
            Timestamp.from(now), firstResponse, Timestamp.from(now), firstResponse, id,
        )
        val vars = mapOf("ticket.number" to t.number, "ticket.subject" to t.subject, "ticket.status" to t.status)
        when {
            c.internal -> Unit
            access.me() == t.raisedBy -> t.assigneeId?.let { access.notify(listOf(it), "support.ticket-updated", vars, "ticket-comment:$cid", "/support/tickets/$id") }
            else -> access.notify(listOf(t.raisedBy), "support.ticket-updated", vars, "ticket-comment:$cid", "/support/tickets/$id")
        }
        return TicketCommentDto(cid, access.me(), access.names(listOf(access.me()))[access.me()], body, c.internal, now)
    }

    // ─────────────── internals ───────────────

    private fun load(id: UUID): TicketDto {
        val (filter, args) = visibility()
        return jdbc.query("select * from support.ticket t where t.id = ? and ($filter)", mapper(), *(listOf<Any>(id) + args).toTypedArray())
            .firstOrNull() ?: throw NotFoundException("Ticket", id)
    }

    /** The office of the ticket's branch and its assignee work the ticket. */
    private fun canManage(t: TicketDto): Boolean = access.officeSees(t.branchId) || t.assigneeId == access.me()

    /** SQL condition on `t` for the tickets the caller may see. */
    private fun visibility(): Pair<String, List<Any>> {
        val me = access.me()
        val branches = access.officeBranches()
        return when {
            branches == null -> "true" to emptyList()
            branches.isNotEmpty() -> "t.raised_by = ? or t.branch_id in (${branches.joinToString(",") { "?" }})" to listOf<Any>(me) + branches
            else -> "t.raised_by = ? or t.assignee_id = ?" to listOf<Any>(me, me)
        }
    }

    private fun mapper() = RowMapper { rs, _ -> rs.toTicket(access.now()) }

    private fun ResultSet.toTicket(now: Instant): TicketDto {
        val status = getString("status")
        val due = getTimestamp("sla_due_at").toInstant()
        return TicketDto(
            uuid("id"), getString("number"), getString("kind"), getString("category"), getString("subject"), getString("body"),
            getObject("student_id", UUID::class.java), null, uuid("branch_id"), uuid("raised_by"), null, status, getString("priority"),
            getObject("assignee_id", UUID::class.java), null, due, status in setOf("OPEN", "IN_PROGRESS", "WAITING") && due.isBefore(now),
            getTimestamp("first_response_at")?.toInstant(), getTimestamp("resolved_at")?.toInstant(), getObject("satisfaction") as Int?,
            getTimestamp("created_at").toInstant(), getLong("version"),
        )
    }

    private fun named(rows: List<TicketDto>): List<TicketDto> {
        val names = access.names(rows.flatMap { listOfNotNull(it.raisedBy, it.assigneeId) })
        val students = people.studentSummaries(rows.mapNotNull { it.studentId }.distinct()).associateBy { it.id }
        return rows.map { it.copy(raisedByName = names[it.raisedBy], assigneeName = it.assigneeId?.let(names::get), studentName = it.studentId?.let { s -> students[s]?.fullName?.ar }) }
    }

    companion object {
        val KINDS = setOf("COMPLAINT", "SUGGESTION", "REQUEST")
        val STATUSES = setOf("OPEN", "IN_PROGRESS", "WAITING", "RESOLVED", "CLOSED")
        /** Time to resolve by priority (R10.3). */
        val SLA_HOURS = mapOf("URGENT" to 4L, "HIGH" to 24L, "NORMAL" to 72L, "LOW" to 168L)
        val STAFF_ROLES = setOf("owner", "branch-manager", "supervisor", "department-head", "teacher", "accountant", "registrar")
        fun sla(priority: String): Duration = Duration.ofHours(SLA_HOURS.getValue(priority))
    }
}

internal fun ResultSet.uuid(column: String): UUID = getObject(column, UUID::class.java)

/** Announces overdue tickets once (R10.3) and plans whose review date has come (R10.4). */
@Component
class SupportSweeps(
    private val jdbc: JdbcTemplate,
    private val tenancy: TenancyApi,
    private val tx: TenantTransactions,
    private val identity: IdentityApi,
    private val access: SupportAccess,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.support.sweep-interval-ms:600000}", initialDelayString = "\${taallam.support.sweep-initial-delay-ms:120000}")
    fun sweep() {
        for (tenant in tenancy.activeTenantIds()) {
            try {
                tx.asSystem(tenant) { overdueTickets(); reviewsDue() }
            } catch (e: Exception) {
                log.error("Support sweep failed for tenant {}", tenant, e)
            }
        }
    }

    /** Runs in a tenant transaction; returns the tickets announced. */
    fun overdueTickets(): Int {
        val now = Timestamp.from(access.now())
        val due = jdbc.queryForList(
            "select id, number, subject, branch_id, assignee_id from support.ticket where status in ('OPEN', 'IN_PROGRESS') and sla_notified_at is null and sla_due_at < ? limit 500",
            now,
        )
        due.forEach { r ->
            val id = r["id"] as UUID
            val to = (r["assignee_id"] as UUID?)?.let { setOf(it) } ?: identity.usersWithRoles(setOf("branch-manager"), r["branch_id"] as UUID)
            access.notifySystem(to, "support.ticket-overdue", mapOf("ticket.number" to r["number"].toString(), "ticket.subject" to r["subject"].toString()), "ticket-overdue:$id", "/support/tickets/$id")
            jdbc.update("update support.ticket set sla_notified_at = ? where id = ?", now, id)
        }
        return due.size
    }

    /** Runs in a tenant transaction; reminds owners of active plans due for review. */
    fun reviewsDue(): Int {
        val today = access.today()
        val due = jdbc.queryForList(
            "select id, owner_id, reviews_on from support.improvement_plan where status = 'ACTIVE' and reviews_on <= ? and (review_notified_on is null or review_notified_on < reviews_on) limit 500",
            today,
        )
        due.forEach { r ->
            val id = r["id"] as UUID
            access.notifySystem(setOf(r["owner_id"] as UUID), "support.plan-review-due", mapOf("plan.reviewsOn" to r["reviews_on"].toString()), "plan-review:$id:${r["reviews_on"]}", "/support/plans/$id")
            jdbc.update("update support.improvement_plan set review_notified_on = ? where id = ?", today, id)
        }
        return due.size
    }

}
