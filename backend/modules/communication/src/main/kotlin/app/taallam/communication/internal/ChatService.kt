package app.taallam.communication.internal

import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.files.FileAccessResolver
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.identity.ChatIdentity
import app.taallam.identity.IdentityApi
import app.taallam.identity.domain.PersonType
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.ForbiddenException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.notification.NotificationApi
import app.taallam.notification.NotificationCategory
import app.taallam.notification.NotificationRequest
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.TaallamContext
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.jdbc.core.RowMapper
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
import java.time.LocalTime
import java.time.ZoneId
import java.util.UUID

/**
 * Chat (M23) with its safety rules (M24). Every send is checked against the tenant's policy at the moment of sending
 * (hours change), blocks and the profanity filter; messages get the conversation's next sequence number, so all clients
 * order them the same way; a resent `clientMsgId` returns the first message. Delivery is done by [ChatFanout] after
 * commit; people who are offline and have not muted the conversation get a push through the notification module.
 */
@Service
class ChatService(
    private val jdbc: JdbcTemplate,
    private val json: JsonMapper,
    private val identity: IdentityApi,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val academic: AcademicApi,
    private val tenancy: TenancyApi,
    private val files: FilesApi,
    private val notifications: NotificationApi,
    private val policies: PolicyStore,
    private val fanout: ChatFanout,
    private val presence: PresenceRegistry,
    private val audit: AuditTrail,
    private val clock: Clock,
) {
    private fun me(): UUID = TaallamContext.require().requireUser()
    private fun tenant(): UUID = TaallamContext.require().requireTenant()

    // ─────────────── conversations ───────────────

    @Transactional(readOnly = true)
    fun list(cursor: String?, limit: Int?): ConversationPageDto {
        val size = (limit ?: 50).coerceIn(1, 200)
        val offset = cursor?.toIntOrNull()?.coerceAtLeast(0) ?: 0
        val ids = jdbc.queryForList(
            """select c.id from communication.conversation c join communication.participant p on p.conversation_id = c.id
               where p.user_id = ? and p.left_at is null and c.deleted_at is null
               order by coalesce(c.last_message_at, c.created_at) desc, c.id desc limit ? offset ?""",
            UUID::class.java, me(), size + 1, offset,
        )
        val page = ids.take(size).map { view(it!!, me()) }
        return ConversationPageDto(page, if (ids.size > size) (offset + size).toString() else null)
    }

    @Transactional(readOnly = true)
    fun get(id: UUID): ConversationDto {
        requireMember(id)
        return view(id, me())
    }

    @Transactional
    fun create(c: ConversationCreateDto): ConversationDto {
        val sender = senderRole()
        val policy = policies.current()
        val now = localNow()
        return when (c.kind) {
            ConversationKind.DIRECT -> direct(c, sender, policy, now)
            ConversationKind.GROUP, ConversationKind.STAFF -> group(c, sender, policy, now)
            ConversationKind.CLASS, ConversationKind.PARENTS, ConversationKind.SUBJECT -> contextGroup(c, sender)
            ConversationKind.ANNOUNCEMENT -> announcement(c, sender)
        }
    }

    private fun direct(c: ConversationCreateDto, sender: String, policy: ChatPolicyDto, now: LocalTime): ConversationDto {
        val other = c.memberIds.distinct().singleOrNull { it != me() } ?: throw DomainException("one-member-required", "A direct conversation is with exactly one other person")
        val ids = identity.chatIdentities(listOf(me(), other))
        val them = ids[other] ?: throw NotFoundException("User", other)
        if (blocked(me(), other)) throw ForbiddenException("chat-blocked", "One of you has blocked the other")
        val decision = PolicyEngine.direct(policy, sender, them.roleKeys, now)
        if (!decision.allowed) throw ForbiddenException(decision.reason!!, "The chat policy does not allow this conversation now")
        val key = listOf(me(), other).sorted().joinToString(":")
        jdbc.queryForList("select id from communication.conversation where direct_key = ? and deleted_at is null", UUID::class.java, key).firstOrNull()?.let { existing ->
            return view(existing, me())
        }
        val branch = studentBranch(listOfNotNull(ids[me()], them))
        val id = insertConversation(ConversationKind.DIRECT, null, null, branch, readOnly = false, supervised = decision.supervised, directKey = key)
        addParticipant(id, me(), ParticipantRole.MEMBER)
        addParticipant(id, other, ParticipantRole.MEMBER)
        if (decision.supervised) addObservers(id, branch, policy)
        audit.record("chat.conversation.create", "Conversation", id, null, mapOf("kind" to "DIRECT", "supervised" to decision.supervised))
        fanout.conversation(tenant(), id)
        return view(id, me())
    }

    private fun group(c: ConversationCreateDto, sender: String, policy: ChatPolicyDto, now: LocalTime): ConversationDto {
        val title = c.title?.takeIf { it.ar.isNotBlank() } ?: throw DomainException("title-required", "A group needs a name")
        val members = c.memberIds.distinct().filter { it != me() }
        if (members.isEmpty()) throw DomainException("members-required", "Add at least one member")
        if (members.size > 500) throw DomainException("too-many-members", "At most 500 members")
        val ids = identity.chatIdentities(members)
        members.forEach { m ->
            val who = ids[m] ?: throw NotFoundException("User", m)
            if (c.kind == ConversationKind.STAFF && who.roleKeys.none { it in PolicyEngine.STAFF }) throw DomainException("staff-only", "Staff groups are for staff")
            val d = PolicyEngine.group(policy, sender, who.roleKeys, now)
            if (!d.allowed) throw ForbiddenException(d.reason!!, "The chat policy does not allow ${who.displayName} in this group", mapOf("userId" to m))
        }
        if (c.kind == ConversationKind.STAFF && sender !in PolicyEngine.STAFF) throw ForbiddenException("staff-only", "Staff groups are for staff")
        val id = insertConversation(c.kind, title, null, null, readOnly = false, supervised = false, directKey = null)
        addParticipant(id, me(), ParticipantRole.OWNER)
        members.forEach { addParticipant(id, it, ParticipantRole.MEMBER) }
        audit.record("chat.conversation.create", "Conversation", id, null, mapOf("kind" to c.kind.name, "members" to members.size + 1))
        fanout.conversation(tenant(), id)
        return view(id, me())
    }

    /** Class, parents' and subject groups: members come from the roster and the teachers, and are kept in step on reuse. */
    private fun contextGroup(c: ConversationCreateDto, sender: String): ConversationDto {
        if (sender !in PolicyEngine.STAFF) throw ForbiddenException("staff-only", "Class groups are created by staff")
        val ref = c.contextRef ?: throw DomainException("context-required", "Choose the class or teaching assignment")
        val today = today()
        val (classId, branch, students, teachers) = when (c.kind) {
            ConversationKind.SUBJECT -> {
                val a = curriculum.assignment(ref) ?: throw NotFoundException("TeachingAssignment", ref)
                val cls = a.classSectionId
                Quad(cls, cls?.let { academic.classInfo(it)?.branchId }, curriculum.roster(ref, today), listOf(a.teacherId))
            }
            else -> {
                val info = academic.classInfo(ref) ?: throw NotFoundException("Class", ref)
                val teachers = curriculum.activeAssignments(today).filter { it.classSectionId == ref }.map { it.teacherId }.distinct()
                Quad(ref, info.branchId, people.rosters(listOf(ref), today)[ref].orEmpty(), teachers)
            }
        }
        if (!seesGroup(branch, teachers)) throw NotFoundException("Class", ref)
        val teacherUsers = identity.usersOfPersons(teachers).values.flatten()
        val learnerUsers = if (c.kind == ConversationKind.PARENTS) people.guardianUsers(students).values.flatten() else identity.usersOfPersons(students).values.flatten()
        val title = c.title ?: classId?.let { academic.classInfo(it)?.name }
        val existing = jdbc.queryForList(
            "select id from communication.conversation where kind = ? and context_ref = ? and deleted_at is null", UUID::class.java, c.kind.name, ref,
        ).firstOrNull()
        val id = existing ?: insertConversation(c.kind, title, ref, branch, readOnly = false, supervised = false, directKey = null)
        addParticipant(id, me(), ParticipantRole.OWNER)
        teacherUsers.forEach { addParticipant(id, it, ParticipantRole.ADMIN) }
        learnerUsers.distinct().forEach { addParticipant(id, it, ParticipantRole.MEMBER) }
        if (existing == null) audit.record("chat.conversation.create", "Conversation", id, null, mapOf("kind" to c.kind.name, "contextRef" to ref))
        fanout.conversation(tenant(), id)
        return view(id, me())
    }

    private fun announcement(c: ConversationCreateDto, sender: String): ConversationDto {
        if (sender !in PolicyEngine.STAFF) throw ForbiddenException("staff-only", "Announcements are sent by staff")
        val title = c.title?.takeIf { it.ar.isNotBlank() } ?: throw DomainException("title-required", "An announcement channel needs a name")
        val fromClass = c.contextRef?.let { cls ->
            val info = academic.classInfo(cls) ?: throw NotFoundException("Class", cls)
            if (!seesGroup(info.branchId, emptyList())) throw NotFoundException("Class", cls)
            val students = people.rosters(listOf(cls), today())[cls].orEmpty()
            identity.usersOfPersons(students).values.flatten() + people.guardianUsers(students).values.flatten()
        }.orEmpty()
        val members = (c.memberIds + fromClass).distinct().filter { it != me() }
        if (members.isEmpty()) throw DomainException("members-required", "Add members or a class")
        val id = insertConversation(ConversationKind.ANNOUNCEMENT, title, c.contextRef, c.contextRef?.let { academic.classInfo(it)?.branchId }, readOnly = true, supervised = false, directKey = null)
        addParticipant(id, me(), ParticipantRole.OWNER)
        members.forEach { addParticipant(id, it, ParticipantRole.MEMBER) }
        audit.record("chat.conversation.create", "Conversation", id, null, mapOf("kind" to "ANNOUNCEMENT", "members" to members.size + 1))
        fanout.conversation(tenant(), id)
        return view(id, me())
    }

    @Transactional
    fun addMembers(id: UUID, userIds: List<UUID>) {
        val conv = conversation(id)
        val mine = requireMember(id)
        if (conv.kind == ConversationKind.DIRECT) throw DomainException("direct-fixed", "A direct conversation has exactly two people")
        if (mine.role !in setOf(ParticipantRole.OWNER, ParticipantRole.ADMIN)) throw ForbiddenException("not-conversation-admin", "Only the group's admins add members")
        val ids = identity.chatIdentities(userIds.distinct())
        val sender = senderRole()
        val policy = policies.current()
        userIds.distinct().forEach { u ->
            val who = ids[u] ?: throw NotFoundException("User", u)
            if (conv.kind == ConversationKind.GROUP || conv.kind == ConversationKind.STAFF) {
                val d = PolicyEngine.group(policy, sender, who.roleKeys, localNow())
                if (!d.allowed) throw ForbiddenException(d.reason!!, "The chat policy does not allow ${who.displayName} here", mapOf("userId" to u))
            }
            addParticipant(id, u, ParticipantRole.MEMBER)
        }
        audit.record("chat.conversation.members-add", "Conversation", id, null, mapOf("userIds" to userIds))
        fanout.conversation(tenant(), id)
    }

    @Transactional
    fun settings(id: UUID, s: SettingsDto) {
        requireMember(id)
        val until = when {
            s.muted == false -> null
            s.mutedUntil != null -> s.mutedUntil
            s.muted == true -> FOREVER
            else -> return
        }
        jdbc.update("update communication.participant set muted_until = ? where conversation_id = ? and user_id = ?", until?.let(Timestamp::from), id, me())
    }

    // ─────────────── messages ───────────────

    @Transactional(readOnly = true)
    fun messages(id: UUID, beforeSeq: Long?, afterSeq: Long?, limit: Int?): List<MessageDto> {
        requireMember(id)
        val size = (limit ?: 50).coerceIn(1, 200)
        val rows = if (afterSeq != null) {
            query("where m.conversation_id = ? and m.seq > ? order by m.seq asc limit ?", id, afterSeq, size)
        } else {
            query("where m.conversation_id = ? and m.seq < ? order by m.seq desc limit ?", id, beforeSeq ?: Long.MAX_VALUE, size).reversed()
        }
        return withReadCounts(id, rows)
    }

    @Transactional
    fun send(conversationId: UUID, s: MessageSendDto): MessageDto {
        val conv = conversation(conversationId)
        val mine = requireMember(conversationId)
        val clientMsgId = s.clientMsgId.trim().take(64).ifEmpty { throw DomainException("client-msg-id-required", "clientMsgId is required") }
        // A resend after a lost acknowledgement returns the first message (offline clients retry).
        query("where m.conversation_id = ? and m.sender_id = ? and m.client_msg_id = ?", conversationId, me(), clientMsgId).firstOrNull()?.let { return it }
        if (mine.role == ParticipantRole.OBSERVER) throw ForbiddenException("observer-read-only", "Supervisors read this conversation but do not write in it")
        if (conv.readOnly && mine.role !in setOf(ParticipantRole.OWNER, ParticipantRole.ADMIN)) throw ForbiddenException("conversation-read-only", "Only the channel's admins post here")
        checkPolicy(conv)
        val kind = s.kind.uppercase()
        if (kind !in setOf("TEXT", "IMAGE", "FILE", "VOICE")) throw DomainException("invalid-kind", "Unknown message kind")
        val policy = policies.current()
        var body = s.body?.trim()?.takeIf { it.isNotEmpty() }
        if ((body?.length ?: 0) > 4000) throw DomainException("message-too-long", "At most 4000 characters")
        if (kind == "TEXT" && body == null) throw DomainException("message-empty", "Write a message")
        val attachments = attach(kind, s.fileIds)
        var flagged = false
        if (body != null) {
            val found = Profanity.find(body, policy.profanityTerms)
            if (found.isNotEmpty()) when (policy.profanityAction) {
                "BLOCK" -> throw DomainException("message-blocked", "The message contains words that are not allowed")
                "MASK" -> body = Profanity.mask(body, policy.profanityTerms)
                else -> flagged = true
            }
        }
        s.replyToId?.let { r ->
            if (jdbc.queryForList("select 1 from communication.message where id = ? and conversation_id = ?", Int::class.java, r, conversationId).isEmpty()) {
                throw DomainException("invalid-reply", "The reply must be to a message of this conversation")
            }
        }
        val members = activeMembers(conversationId)
        val mentions = s.mentionIds.distinct().filter { it in members.keys && it != me() }
        val now = clock.instant()
        val seq = jdbc.queryForObject(
            "update communication.conversation set next_seq = next_seq + 1, last_message_at = ?, updated_at = ? where id = ? returning next_seq",
            Long::class.java, Timestamp.from(now), Timestamp.from(now), conversationId,
        )!!
        val id = Ids.newId()
        jdbc.update(
            """insert into communication.message (id, tenant_id, conversation_id, seq, client_msg_id, sender_id, kind, body, attachments, reply_to_id, mention_ids, flagged, sent_at)
               values (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?::uuid[], ?, ?)""",
            id, tenant(), conversationId, seq, clientMsgId, me(), kind, body, json.writeValueAsString(attachments), s.replyToId,
            mentions.joinToString(",", "{", "}"), flagged, Timestamp.from(now),
        )
        jdbc.update("update communication.participant set last_read_seq = greatest(last_read_seq, ?) where conversation_id = ? and user_id = ?", seq, conversationId, me())
        if (flagged) {
            jdbc.update(
                "insert into communication.message_report (id, tenant_id, message_id, conversation_id, reporter_id, reason, note, created_at) values (?, ?, ?, ?, null, 'PROFANITY', null, ?)",
                Ids.newId(), tenant(), id, conversationId, Timestamp.from(now),
            )
        }
        fanout.message(tenant(), conversationId, id)
        pushOffline(conv, members, id, body, kind, mentions, now)
        return query("where m.id = ?", id).single()
    }

    @Transactional
    fun read(conversationId: UUID, lastReadSeq: Long) {
        requireMember(conversationId)
        val updated = jdbc.update(
            """update communication.participant set last_read_seq = least(?, (select next_seq from communication.conversation where id = ?))
               where conversation_id = ? and user_id = ? and last_read_seq < ?""",
            lastReadSeq, conversationId, conversationId, me(), lastReadSeq,
        )
        if (updated > 0) fanout.read(tenant(), conversationId, me(), lastReadSeq)
    }

    @Transactional
    fun edit(messageId: UUID, p: MessagePatchDto): MessageDto {
        val m = query("where m.id = ?", messageId).firstOrNull() ?: throw NotFoundException("Message", messageId)
        val mine = requireMember(m.conversationId)
        if (m.deleted) throw ConflictException("message-deleted", "The message was deleted")
        p.body?.let { text ->
            if (m.senderId != me()) throw ForbiddenException("not-sender", "Only the sender edits a message")
            val body = text.trim().ifEmpty { throw DomainException("message-empty", "Write a message") }
            if (body.length > 4000) throw DomainException("message-too-long", "At most 4000 characters")
            val policy = policies.current()
            val clean = if (Profanity.find(body, policy.profanityTerms).isEmpty()) body else when (policy.profanityAction) {
                "BLOCK" -> throw DomainException("message-blocked", "The message contains words that are not allowed")
                "MASK" -> Profanity.mask(body, policy.profanityTerms)
                else -> body.also { jdbc.update("update communication.message set flagged = true where id = ?", messageId) }
            }
            jdbc.update("update communication.message set body = ?, edited_at = ? where id = ?", clean, Timestamp.from(clock.instant()), messageId)
        }
        p.pinned?.let { pin ->
            val conv = conversation(m.conversationId)
            if (conv.kind != ConversationKind.DIRECT && mine.role !in setOf(ParticipantRole.OWNER, ParticipantRole.ADMIN)) {
                throw ForbiddenException("not-conversation-admin", "Only the group's admins pin messages")
            }
            jdbc.update("update communication.message set pinned = ? where id = ?", pin, messageId)
        }
        fanout.update(tenant(), m.conversationId, messageId)
        return query("where m.id = ?", messageId).single()
    }

    /** Deletes for everyone; the row stays (body included) for moderation and retention rules. */
    @Transactional
    fun delete(messageId: UUID) {
        val m = query("where m.id = ?", messageId).firstOrNull() ?: throw NotFoundException("Message", messageId)
        val mine = requireMember(m.conversationId)
        if (m.senderId != me() && mine.role !in setOf(ParticipantRole.OWNER, ParticipantRole.ADMIN)) throw ForbiddenException("not-sender", "Only the sender or the group's admins delete a message")
        if (m.deleted) return
        jdbc.update("update communication.message set deleted_at = ?, pinned = false where id = ?", Timestamp.from(clock.instant()), messageId)
        audit.record("chat.message.delete", "Message", messageId, null, mapOf("conversationId" to m.conversationId, "bySender" to (m.senderId == me())))
        fanout.update(tenant(), m.conversationId, messageId)
    }

    @Transactional
    fun report(messageId: UUID, r: ReportDto) {
        if (r.reason !in setOf("HARASSMENT", "INAPPROPRIATE", "SPAM", "SAFETY", "OTHER")) throw DomainException("invalid-reason", "Unknown reason")
        val m = query("where m.id = ?", messageId).firstOrNull() ?: throw NotFoundException("Message", messageId)
        requireMember(m.conversationId)
        val id = Ids.newId()
        jdbc.update(
            "insert into communication.message_report (id, tenant_id, message_id, conversation_id, reporter_id, reason, note, created_at) values (?, ?, ?, ?, ?, ?, ?, ?)",
            id, tenant(), messageId, m.conversationId, me(), r.reason, r.note?.trim()?.take(1000), Timestamp.from(clock.instant()),
        )
        audit.record("chat.message.report", "MessageReport", id, null, mapOf("messageId" to messageId, "reason" to r.reason))
    }

    @Transactional
    fun block(userId: UUID) {
        if (userId == me()) throw DomainException("cannot-block-self", "You cannot block yourself")
        identity.chatIdentities(listOf(userId))[userId] ?: throw NotFoundException("User", userId)
        jdbc.update(
            "insert into communication.block (tenant_id, user_id, blocked_user_id, created_at) values (?, ?, ?, ?) on conflict do nothing",
            tenant(), me(), userId, Timestamp.from(clock.instant()),
        )
        audit.record("chat.user.block", "User", userId, null, null)
    }

    @Transactional
    fun unblock(userId: UUID) {
        jdbc.update("delete from communication.block where user_id = ? and blocked_user_id = ?", me(), userId)
    }

    /** Messages of my conversations matching [q] after Arabic normalization (tashkeel, alef forms, ى/ي, ة/ه). */
    @Transactional(readOnly = true)
    fun search(q: String, conversationId: UUID?, limit: Int?): List<MessageDto> {
        val text = q.trim()
        if (text.length < 2) throw DomainException("query-too-short", "Type at least two letters")
        conversationId?.let { requireMember(it) }
        val args = listOfNotNull(text, me(), conversationId, (limit ?: 50).coerceIn(1, 200))
        return query(
            """where m.search @@ plainto_tsquery('simple', communication.normalize(?)) and m.deleted_at is null
               and m.conversation_id in (select conversation_id from communication.participant where user_id = ? and left_at is null)
               ${if (conversationId != null) "and m.conversation_id = ?" else ""}
               order by m.sent_at desc limit ?""",
            *args.toTypedArray<Any>(),
        )
    }

    /**
     * People the caller may write to directly, matching [q]: for staff any account of the school; for students and
     * parents the teachers of their (children's) classes and the office of their branch. Each says whether the policy
     * allows a message now, or why not (outside the hours, quiet hours), so the app can explain before sending.
     */
    @Transactional(readOnly = true)
    fun contacts(q: String?): List<ContactDto> {
        val sender = senderRole()
        val text = q?.trim().orEmpty()
        val students: Set<UUID>? = when (val s = TaallamContext.require().scope) {
            is AccessScope.Self -> setOfNotNull(s.personId)
            is AccessScope.Children -> s.studentIds
            else -> null
        }
        val candidates: Collection<UUID> = if (students == null) {
            if (text.length < 2) return emptyList()
            identity.findUsers(text, 50)
        } else {
            val day = today()
            val classes = people.currentClasses(students).values.toSet()
            val teachers = curriculum.activeAssignments(day).filter { it.classSectionId in classes }.map { it.teacherId }.toSet()
            val branches = people.studentBranches(students).values.toSet()
            identity.usersOfPersons(teachers).values.flatten() +
                branches.flatMap { identity.usersWithRoles(setOf("owner", "branch-manager", "supervisor", "registrar", "accountant"), it) }
        }
        val policy = policies.current()
        val now = localNow()
        val who = identity.chatIdentities(candidates.toSet() - me())
        return who.values
            .filter { text.isEmpty() || students == null || Profanity.normalize(it.displayName).contains(Profanity.normalize(text)) }
            .mapNotNull { c ->
                val d = PolicyEngine.direct(policy, sender, c.roleKeys, now)
                if (!d.allowed && d.reason !in setOf("chat-outside-hours", "chat-quiet-hours")) null
                else ContactDto(c.userId, c.displayName, c.roleKeys.sorted(), d.allowed, d.reason)
            }
            .sortedBy { it.displayName }
            .take(100)
    }

    // ─────────────── typing (no storage) ───────────────

    fun typing(conversationId: UUID) {
        val mine = participant(conversationId, me()) ?: throw NotFoundException("Conversation", conversationId)
        if (mine.role == ParticipantRole.OBSERVER) return
        fanout.typing(tenant(), conversationId, me())
    }

    /** Whether the current user may subscribe to a conversation's topic (any role, observers included). */
    @Transactional(readOnly = true)
    fun canSubscribe(conversationId: UUID): Boolean = participant(conversationId, me()) != null

    // ─────────────── internals ───────────────

    internal data class Conv(val id: UUID, val kind: ConversationKind, val readOnly: Boolean, val supervised: Boolean, val branchId: UUID?)

    internal data class Participant(val role: ParticipantRole, val lastReadSeq: Long, val mutedUntil: Instant?)

    private data class Quad(val classId: UUID?, val branch: UUID?, val students: List<UUID>, val teachers: List<UUID>)

    private fun conversation(id: UUID): Conv = jdbc.query(
        "select id, kind, read_only, supervised, branch_id from communication.conversation where id = ? and deleted_at is null", { rs, _ ->
            Conv(rs.getObject("id", UUID::class.java), ConversationKind.valueOf(rs.getString("kind")), rs.getBoolean("read_only"), rs.getBoolean("supervised"), rs.getObject("branch_id", UUID::class.java))
        }, id,
    ).firstOrNull() ?: throw NotFoundException("Conversation", id)

    private fun participant(conversationId: UUID, userId: UUID): Participant? = jdbc.query(
        "select role, last_read_seq, muted_until from communication.participant where conversation_id = ? and user_id = ? and left_at is null", { rs, _ ->
            Participant(ParticipantRole.valueOf(rs.getString("role")), rs.getLong("last_read_seq"), rs.getTimestamp("muted_until")?.toInstant())
        }, conversationId, userId,
    ).firstOrNull()

    /** Non-members get 404, so conversation ids reveal nothing. */
    private fun requireMember(conversationId: UUID): Participant = participant(conversationId, me()) ?: throw NotFoundException("Conversation", conversationId)

    private fun activeMembers(conversationId: UUID): Map<UUID, Participant> = jdbc.query(
        "select user_id, role, last_read_seq, muted_until from communication.participant where conversation_id = ? and left_at is null", { rs, _ ->
            rs.getObject("user_id", UUID::class.java) to Participant(ParticipantRole.valueOf(rs.getString("role")), rs.getLong("last_read_seq"), rs.getTimestamp("muted_until")?.toInstant())
        }, conversationId,
    ).toMap()

    private fun insertConversation(kind: ConversationKind, title: LocalizedText?, ref: UUID?, branch: UUID?, readOnly: Boolean, supervised: Boolean, directKey: String?): UUID {
        val id = Ids.newId()
        val now = Timestamp.from(clock.instant())
        jdbc.update(
            """insert into communication.conversation (id, tenant_id, kind, title, context_ref, branch_id, read_only, supervised, direct_key, created_at, created_by, updated_at, updated_by)
               values (?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
            id, tenant(), kind.name, title?.let { json.writeValueAsString(it) }, ref, branch, readOnly, supervised, directKey, now, me(), now, me(),
        )
        return id
    }

    /** Adds or re-activates a member; an existing member keeps their read position and the higher role. */
    private fun addParticipant(conversationId: UUID, userId: UUID, role: ParticipantRole) {
        jdbc.update(
            """insert into communication.participant (conversation_id, user_id, tenant_id, role, joined_at) values (?, ?, ?, ?, ?)
               on conflict (conversation_id, user_id) do update set left_at = null,
                 role = case when communication.participant.role in ('OWNER', 'ADMIN') then communication.participant.role else excluded.role end""",
            conversationId, userId, tenant(), role.name, Timestamp.from(clock.instant()),
        )
    }

    /** Supervisors of the student's branch (or of the whole school) watch the conversation read-only (R24.2). */
    private fun addObservers(conversationId: UUID, branch: UUID?, policy: ChatPolicyDto) {
        identity.usersWithRoles(policy.supervisorRoles.toSet(), branch).forEach { u ->
            jdbc.update(
                "insert into communication.participant (conversation_id, user_id, tenant_id, role, joined_at) values (?, ?, ?, 'OBSERVER', ?) on conflict do nothing",
                conversationId, u, tenant(), Timestamp.from(clock.instant()),
            )
        }
    }

    private fun studentBranch(ids: List<ChatIdentity>): UUID? {
        val students = ids.filter { it.personType == PersonType.STUDENT || it.personType == PersonType.EXTERNAL_LEARNER }.mapNotNull { it.personId }
        return people.studentBranches(students).values.firstOrNull()
    }

    private fun blocked(a: UUID, b: UUID): Boolean = jdbc.queryForList(
        "select 1 from communication.block where (user_id = ? and blocked_user_id = ?) or (user_id = ? and blocked_user_id = ?)", Int::class.java, a, b, b, a,
    ).isNotEmpty()

    /** Rules apply at the time of sending: a direct chat follows the pair's rule (hours included), groups the quiet hours. */
    private fun checkPolicy(conv: Conv) {
        val policy = policies.current()
        val sender = senderRole()
        val now = localNow()
        val decision = if (conv.kind == ConversationKind.DIRECT) {
            val other = activeMembers(conv.id).filter { it.value.role != ParticipantRole.OBSERVER }.keys.firstOrNull { it != me() }
                ?: throw ConflictException("conversation-closed", "The other person has left")
            if (blocked(me(), other)) throw ForbiddenException("chat-blocked", "One of you has blocked the other")
            PolicyEngine.direct(policy, sender, identity.chatIdentities(listOf(other))[other]?.roleKeys.orEmpty(), now)
        } else {
            PolicyEngine.canPostNow(policy, sender, now)
        }
        if (!decision.allowed) throw ForbiddenException(decision.reason!!, "The chat policy does not allow sending now")
    }

    private fun attach(kind: String, fileIds: List<UUID>): List<AttachmentDto> {
        if (kind != "TEXT" && fileIds.isEmpty()) throw DomainException("file-required", "Attach the file")
        if (fileIds.size > 10) throw DomainException("too-many-files", "At most 10 files")
        return fileIds.distinct().map { id ->
            val f = files.requireOwnReadyFile(id, FilePurpose.CHAT)
            if (kind == "IMAGE" && !f.mime.startsWith("image/")) throw DomainException("not-an-image", "The file is not an image")
            if (kind == "VOICE" && !f.mime.startsWith("audio/")) throw DomainException("not-audio", "The file is not a voice note")
            AttachmentDto(f.id, f.mime, f.size, fileName = f.fileName)
        }
    }

    private fun pushOffline(conv: Conv, members: Map<UUID, Participant>, messageId: UUID, body: String?, kind: String, mentions: List<UUID>, now: Instant) {
        val recipients = members.filter { (u, p) ->
            u != me() && p.role != ParticipantRole.OBSERVER && (p.mutedUntil == null || p.mutedUntil.isBefore(now) || u in mentions)
        }.keys
        if (recipients.isEmpty()) return
        val offline = recipients - presence.online(recipients)
        if (offline.isEmpty()) return
        val sender = identity.chatIdentities(listOf(me()))[me()]?.displayName.orEmpty()
        val preview = when (kind) {
            "TEXT" -> body.orEmpty().take(120)
            "IMAGE" -> "📷"
            "VOICE" -> "🎤"
            else -> "📎"
        }
        notifications.notify(
            NotificationRequest(
                offline, "chat.message", NotificationCategory.CHAT, mapOf("sender.name" to sender, "message.preview" to preview),
                dedupKey = "chat:$messageId", deepLink = "/chat/${conv.id}", payload = mapOf("conversationId" to conv.id.toString()),
            ),
        )
    }

    /** The role the sender acts in now (their active context), else their first role. */
    private fun senderRole(): String {
        val ctx = TaallamContext.require()
        return ctx.assignmentId?.let { identity.roleKeyOf(it) } ?: identity.chatIdentities(listOf(me()))[me()]?.roleKeys?.firstOrNull()
            ?: throw ForbiddenException("chat-policy-denied", "No role to chat in")
    }

    private fun seesGroup(branch: UUID?, teachers: List<UUID>): Boolean = when (val s = TaallamContext.require().scope) {
        AccessScope.Tenant, AccessScope.Platform -> true
        is AccessScope.Branches -> branch != null && branch in s.branchIds
        is AccessScope.Department -> branch != null && branch in s.branchIds
        is AccessScope.Assignments -> s.teacherId in teachers
        else -> false
    }

    private fun zone(): ZoneId = runCatching { ZoneId.of(tenancy.tenantInfo(tenant())?.settings?.timeZone ?: "Africa/Cairo") }.getOrDefault(ZoneId.of("Africa/Cairo"))
    private fun localNow(): LocalTime = LocalTime.ofInstant(clock.instant(), zone())
    private fun today(): LocalDate = LocalDate.ofInstant(clock.instant(), zone())

    private fun view(id: UUID, user: UUID): ConversationDto = jdbc.query(
        """select c.id, c.kind, c.title::text as title, c.read_only, c.supervised, c.next_seq, p.role, p.last_read_seq, p.muted_until,
                  (select count(*) from communication.participant x where x.conversation_id = c.id and x.left_at is null and x.role <> 'OBSERVER') as members,
                  (select count(*) from communication.message m where m.conversation_id = c.id and m.seq > p.last_read_seq and m.sender_id <> p.user_id and m.deleted_at is null) as unread
           from communication.conversation c join communication.participant p on p.conversation_id = c.id and p.user_id = ?
           where c.id = ?""", { rs, _ -> rs.toConversation(user) }, user, id,
    ).firstOrNull() ?: throw NotFoundException("Conversation", id)

    private fun ResultSet.toConversation(user: UUID): ConversationDto {
        val id = getObject("id", UUID::class.java)
        val muted = getTimestamp("muted_until")?.toInstant()?.isAfter(clock.instant()) == true
        val last = query("where m.conversation_id = ? order by m.seq desc limit 1", id).firstOrNull()
        val pinned = jdbc.queryForList("select id from communication.message where conversation_id = ? and pinned and deleted_at is null order by seq", UUID::class.java, id)
        val memberRows = jdbc.query(
            "select user_id, role, last_read_seq from communication.participant where conversation_id = ? and left_at is null order by joined_at limit 60", { r, _ ->
                Triple(r.getObject("user_id", UUID::class.java), ParticipantRole.valueOf(r.getString("role")), r.getLong("last_read_seq"))
            }, id,
        )
        val names = identity.chatIdentities(memberRows.map { it.first })
        val kind = ConversationKind.valueOf(getString("kind"))
        val title = getString("title")?.let { json.readValue<LocalizedText>(it) }
            ?: if (kind == ConversationKind.DIRECT) memberRows.firstOrNull { it.first != user && it.second != ParticipantRole.OBSERVER }?.let { names[it.first]?.displayName }?.let { LocalizedText(it, it) } else null
        return ConversationDto(
            id, kind, title, getBoolean("read_only"), getBoolean("supervised"), getInt("members"), last, getInt("unread"), muted,
            ParticipantRole.valueOf(getString("role")), pinned.filterNotNull(), getLong("last_read_seq"),
            memberRows.map { (u, r, s) -> MemberDto(u, names[u]?.displayName.orEmpty(), r, s) },
        )
    }

    private fun query(where: String, vararg args: Any?): List<MessageDto> {
        val rows = jdbc.query(
            """select m.id, m.conversation_id, m.seq, m.client_msg_id, m.sender_id, m.kind, m.body, m.attachments::text as attachments, m.reply_to_id,
                      array_to_string(m.mention_ids, ',') as mentions, m.pinned, m.deleted_at, m.edited_at, m.sent_at
               from communication.message m $where""", RowMapper { rs, _ -> rs.toMessage() }, *args,
        )
        val names = identity.chatIdentities(rows.map { it.senderId }.toSet())
        return rows.map { it.copy(senderName = names[it.senderId]?.displayName) }
    }

    private fun ResultSet.toMessage(): MessageDto {
        val deleted = getTimestamp("deleted_at") != null
        return MessageDto(
            getObject("id", UUID::class.java), getObject("conversation_id", UUID::class.java), getLong("seq"), getString("client_msg_id"),
            getObject("sender_id", UUID::class.java), null, getString("kind"), if (deleted) null else getString("body"),
            if (deleted) emptyList() else json.readValue<List<AttachmentDto>>(getString("attachments")), getObject("reply_to_id", UUID::class.java),
            getString("mentions")?.takeIf { it.isNotEmpty() }?.split(',')?.map(UUID::fromString).orEmpty(), getBoolean("pinned"), deleted,
            getTimestamp("edited_at")?.toInstant(), getTimestamp("sent_at").toInstant(), null,
        )
    }

    /** Read counts per message for groups of at most 50 members (R23.2); larger groups show none. */
    private fun withReadCounts(conversationId: UUID, rows: List<MessageDto>): List<MessageDto> {
        val reads = activeMembers(conversationId).filter { it.value.role != ParticipantRole.OBSERVER }
        if (reads.size > 50) return rows
        return rows.map { m -> m.copy(readCount = reads.count { (u, p) -> u != m.senderId && p.lastReadSeq >= m.seq }) }
    }

    /** Used by the fanout to deliver one message as members see it. */
    @Transactional(readOnly = true)
    fun messageForDelivery(messageId: UUID): MessageDto? = query("where m.id = ?", messageId).firstOrNull()

    @Transactional(readOnly = true)
    fun members(conversationId: UUID): Set<UUID> = activeMembers(conversationId).keys

    @Transactional(readOnly = true)
    fun displayName(userId: UUID): String? = identity.chatIdentities(listOf(userId))[userId]?.displayName

    /** A file attached to a message is readable by the conversation's members (R23.2). */
    @Transactional(readOnly = true)
    fun canReadFile(fileId: UUID): Boolean? {
        val conversations = jdbc.queryForList(
            "select conversation_id from communication.message where deleted_at is null and attachments @> ?::jsonb", UUID::class.java,
            json.writeValueAsString(listOf(mapOf("fileId" to fileId.toString()))),
        )
        if (conversations.isEmpty()) return null
        val user = TaallamContext.current()?.userId ?: return false
        return conversations.any { it != null && participant(it, user) != null }
    }

    companion object {
        val FOREVER: Instant = Instant.parse("9999-12-31T00:00:00Z")
    }
}

@Component
class ChatFileAccess(private val chat: ChatService) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? = chat.canReadFile(fileId)
}
