package app.taallam.communication.internal

import app.taallam.documents.DocumentsApi
import app.taallam.documents.Html
import app.taallam.files.FileAccessResolver
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.identity.IdentityApi
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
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
import java.sql.Timestamp
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.util.UUID

/**
 * Chat moderation (R24.2–R24.3): reports, their decisions, and exports for investigation. Moderators see reports of the
 * conversations of their branch (the whole school for school-wide roles). An export is a job that writes the selected
 * conversations, deleted messages included, as JSON and (when the PDF renderer is available) as PDF; only the person
 * who asked can download it, and every export is audited with its reason. Open reports and running exports hold their
 * messages back from retention.
 */
@Service
class ModerationService(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val identity: IdentityApi,
    private val files: FilesApi,
    private val documents: DocumentsApi,
    private val jobs: JobService,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
    private val clock: Clock,
) {
    @Transactional(readOnly = true)
    fun reports(status: String?): List<MessageReportDto> {
        val (filter, args) = scopeFilter()
        val rows = jdbc.query(
            """select r.id, r.message_id, r.conversation_id, r.reporter_id, r.reason, r.note, r.status, r.created_at,
                      m.seq, m.client_msg_id, m.sender_id, m.kind, m.body, m.sent_at, m.deleted_at, m.edited_at
               from communication.message_report r
               join communication.conversation c on c.id = r.conversation_id
               left join communication.message m on m.id = r.message_id
               where ($filter) ${if (status != null) "and r.status = ?" else ""}
               order by r.created_at desc limit 500""", { rs, _ ->
                val message = rs.getObject("message_id", UUID::class.java).let { mid ->
                    if (rs.getTimestamp("sent_at") == null) null
                    else MessageDto(
                        mid, rs.getObject("conversation_id", UUID::class.java), rs.getLong("seq"), rs.getString("client_msg_id"),
                        rs.getObject("sender_id", UUID::class.java), null, rs.getString("kind"), rs.getString("body"), emptyList(), null, emptyList(),
                        false, rs.getTimestamp("deleted_at") != null, rs.getTimestamp("edited_at")?.toInstant(), rs.getTimestamp("sent_at").toInstant(), null,
                    )
                }
                MessageReportDto(
                    rs.getObject("id", UUID::class.java), rs.getObject("message_id", UUID::class.java), rs.getObject("conversation_id", UUID::class.java),
                    rs.getObject("reporter_id", UUID::class.java), rs.getString("reason"), rs.getString("note"), rs.getString("status"),
                    rs.getTimestamp("created_at").toInstant(), message,
                )
            }, *(args + listOfNotNull(status)).toTypedArray(),
        )
        val names = identity.chatIdentities(rows.flatMap { listOfNotNull(it.message?.senderId, it.reporterId) }.toSet())
        return rows.map { r -> r.copy(message = r.message?.copy(senderName = names[r.message.senderId]?.displayName), reporterName = names[r.reporterId]?.displayName) }
    }

    /** ACTIONED hides the message from members (a tombstone); DISMISSED closes the report. */
    @Transactional
    fun decide(id: UUID, status: String): MessageReportDto {
        if (status !in setOf("ACTIONED", "DISMISSED")) throw DomainException("invalid-status", "Choose ACTIONED or DISMISSED")
        val report = reports(null).firstOrNull { it.id == id } ?: throw NotFoundException("MessageReport", id)
        if (report.status != "OPEN") throw DomainException("report-closed", "This report was already decided")
        val now = Timestamp.from(clock.instant())
        jdbc.update("update communication.message_report set status = ?, resolved_by = ?, resolved_at = ? where id = ?", status, TaallamContext.require().userId, now, id)
        if (status == "ACTIONED") jdbc.update("update communication.message set deleted_at = coalesce(deleted_at, ?), pinned = false where id = ?", now, report.messageId)
        audit.record("chat.report.decide", "MessageReport", id, mapOf("status" to "OPEN"), mapOf("status" to status, "messageId" to report.messageId))
        return reports(null).first { it.id == id }
    }

    fun export(r: ExportRequestDto): JobView {
        val reason = r.reason.trim()
        if (reason.length < 10) throw DomainException("reason-too-short", "Explain the reason (at least 10 characters)")
        if (r.conversationIds.isEmpty() && r.userId == null) throw DomainException("criteria-required", "Choose conversations or a user")
        val exportId = Ids.newId()
        val requester = TaallamContext.require().requireUser()
        val conversations = tx.newTransaction {
            val (filter, args) = scopeFilter()
            val ids = if (r.conversationIds.isNotEmpty()) r.conversationIds.distinct() else jdbc.queryForList(
                "select conversation_id from communication.participant where user_id = ?", UUID::class.java, r.userId,
            ).filterNotNull()
            val visible: List<UUID> = if (ids.isEmpty()) emptyList() else jdbc.queryForList(
                "select c.id from communication.conversation c where c.id in (${ids.joinToString(",") { "?" }}) and ($filter)",
                UUID::class.java, *(ids + args).toTypedArray<Any>(),
            ).filterNotNull()
            if (r.conversationIds.isNotEmpty() && visible.size != ids.size) throw NotFoundException("Conversation", (ids - visible.toSet()).first())
            jdbc.update(
                "insert into communication.export (id, tenant_id, requested_by, reason, criteria, created_at) values (?, ?, ?, ?, ?::jsonb, ?)",
                exportId, TaallamContext.require().requireTenant(), requester, reason,
                json.writeValueAsString(mapOf("conversationIds" to visible, "userId" to r.userId, "from" to r.from, "to" to r.to)), Timestamp.from(clock.instant()),
            )
            audit.record("chat.export", "ChatExport", exportId, null, mapOf("reason" to reason, "conversations" to visible.size, "userId" to r.userId))
            visible
        }
        return jobs.start("chat.export") { progress ->
            try {
                val doc = tx.newTransaction { collect(conversations, r.from, r.to) }
                progress.update(50)
                val stamp = DateTimeFormatter.ofPattern("yyyyMMdd-HHmm").withZone(ZoneId.of("UTC")).format(clock.instant())
                val jsonFile = files.store("chat-export-$stamp.json", "application/json", FilePurpose.GENERATED, json.writeValueAsBytes(doc + ("reason" to reason)))
                val pdfFile = if (documents.available) files.store("chat-export-$stamp.pdf", "application/pdf", FilePurpose.GENERATED, documents.renderPdf(pdf(doc, reason))) else null
                tx.newTransaction {
                    jdbc.update("update communication.export set json_file_id = ?, pdf_file_id = ?, status = 'DONE' where id = ?", jsonFile.id, pdfFile?.id, exportId)
                }
                JobOutcome(resultFileId = pdfFile?.id ?: jsonFile.id, result = mapOf("exportId" to exportId, "jsonFileId" to jsonFile.id, "pdfFileId" to pdfFile?.id, "conversations" to conversations.size))
            } catch (e: Exception) {
                tx.newTransaction { jdbc.update("update communication.export set status = 'FAILED' where id = ?", exportId) }
                throw e
            }
        }
    }

    private fun collect(conversations: List<UUID>, from: Instant?, to: Instant?): Map<String, Any?> {
        val out = conversations.map { c ->
            val head = jdbc.queryForMap("select id, kind, title::text as title, supervised, created_at from communication.conversation where id = ?", c)
            val members = jdbc.queryForList("select user_id, role, joined_at, left_at from communication.participant where conversation_id = ?", c)
            val messages = jdbc.queryForList(
                """select id, seq, sender_id, kind, body, attachments::text as attachments, sent_at, edited_at, deleted_at, flagged
                   from communication.message where conversation_id = ? and sent_at >= ? and sent_at <= ? order by seq""",
                c, Timestamp.from(from ?: Instant.EPOCH), Timestamp.from(to ?: Instant.parse("9999-12-31T00:00:00Z")),
            )
            mapOf("conversation" to head, "members" to members, "messages" to messages)
        }
        val users = out.flatMap { (it["members"] as List<*>).map { m -> (m as Map<*, *>)["user_id"] as UUID } + (it["messages"] as List<*>).map { m -> (m as Map<*, *>)["sender_id"] as UUID } }.toSet()
        return mapOf("exportedAt" to clock.instant().toString(), "users" to identity.chatIdentities(users).mapValues { it.value.displayName }, "conversations" to out)
    }

    @Suppress("UNCHECKED_CAST")
    private fun pdf(doc: Map<String, Any?>, reason: String): String {
        val names = doc["users"] as Map<UUID, String>
        val body = StringBuilder("<h1>تصدير محادثات للتحقيق</h1><p>").append(Html.esc(reason)).append("</p>")
        (doc["conversations"] as List<Map<String, Any?>>).forEach { c ->
            val head = c["conversation"] as Map<String, Any?>
            body.append("<h2>").append(Html.esc(head["kind"].toString())).append(" — ").append(Html.esc(head["id"].toString())).append("</h2><table><tbody>")
            (c["messages"] as List<Map<String, Any?>>).forEach { m ->
                body.append("<tr><td dir=\"ltr\">").append(m["seq"]).append("</td><td dir=\"ltr\">").append(Html.esc(m["sent_at"].toString()))
                    .append("</td><td>").append(Html.esc(names[m["sender_id"]] ?: m["sender_id"].toString())).append("</td><td>")
                    .append(Html.esc(m["body"]?.toString() ?: "[${m["kind"]}]"))
                if (m["deleted_at"] != null) body.append(" <b>(محذوفة)</b>")
                body.append("</td></tr>")
            }
            body.append("</tbody></table>")
        }
        return documents.page("Chat export", "ar", body.toString(), "table{width:100%;border-collapse:collapse}td{border:0.2mm solid #999;padding:1.5mm;vertical-align:top}")
    }

    /** Moderators see conversations of their branches; school-wide roles see all. Returns an SQL condition on `c`. */
    private fun scopeFilter(): Pair<String, List<Any>> = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> "true" to emptyList()
        is AccessScope.Branches -> branchIn(s.branchIds)
        is AccessScope.Department -> branchIn(s.branchIds)
        else -> "false" to emptyList()
    }

    private fun branchIn(ids: Set<UUID>): Pair<String, List<Any>> =
        if (ids.isEmpty()) "false" to emptyList() else "c.branch_id in (${ids.joinToString(",") { "?" }})" to ids.toList()

    /** An export file is readable only by the person who asked for it. */
    @Transactional(readOnly = true)
    fun canRead(fileId: UUID): Boolean? {
        val owner = jdbc.queryForList(
            "select requested_by from communication.export where json_file_id = ? or pdf_file_id = ?", UUID::class.java, fileId, fileId,
        ).firstOrNull() ?: return null
        return owner == TaallamContext.current()?.userId
    }
}

@Component
class ChatExportFileAccess(private val moderation: ModerationService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = moderation.canRead(fileId)
}

/** Deletes messages older than the tenant's retention (R24.3) unless a report is open on them or an export is running. */
@Component
class ChatRetention(
    private val jdbc: JdbcTemplate,
    private val policies: PolicyStore,
    private val tenancy: TenancyApi,
    private val tx: TenantTransactions,
    private val clock: Clock,
) {
    private val log = LoggerFactory.getLogger(javaClass)

    @Scheduled(fixedDelayString = "\${taallam.chat.retention-interval-ms:21600000}", initialDelayString = "\${taallam.chat.retention-initial-delay-ms:600000}")
    fun sweep() {
        for (tenant in tenancy.activeTenantIds()) {
            try {
                tx.asSystem(tenant) { purge() }
            } catch (e: Exception) {
                log.error("Chat retention failed for tenant {}", tenant, e)
            }
        }
    }

    /** Runs in a tenant transaction; returns how many messages were deleted. */
    fun purge(): Int {
        val days = policies.current().retentionDays.coerceAtLeast(30)
        if (jdbc.queryForObject("select count(*) from communication.export where status = 'RUNNING'", Int::class.java)!! > 0) return 0
        return jdbc.update(
            """delete from communication.message m where m.sent_at < ?
               and not exists (select 1 from communication.message_report r where r.message_id = m.id and r.status = 'OPEN')""",
            Timestamp.from(clock.instant().minus(Duration.ofDays(days.toLong()))),
        )
    }
}
