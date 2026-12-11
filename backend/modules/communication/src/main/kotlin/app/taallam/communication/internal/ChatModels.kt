package app.taallam.communication.internal

import app.taallam.kernel.LocalizedText
import java.time.Instant
import java.util.UUID

/** Contract enum ConversationKind. */
enum class ConversationKind { DIRECT, GROUP, CLASS, SUBJECT, STAFF, PARENTS, ANNOUNCEMENT }

enum class ParticipantRole { OWNER, ADMIN, MEMBER, OBSERVER }

/** Contract schema Message. A deleted message keeps its tombstone; its body and files are not shown to members. */
data class MessageDto(
    val id: UUID,
    val conversationId: UUID,
    val seq: Long,
    val clientMsgId: String,
    val senderId: UUID,
    val senderName: String?,
    val kind: String,
    val body: String?,
    val attachments: List<AttachmentDto>,
    val replyToId: UUID?,
    val mentionIds: List<UUID>,
    val pinned: Boolean,
    val deleted: Boolean,
    val editedAt: Instant?,
    val sentAt: Instant,
    val readCount: Int?,
)

data class AttachmentDto(val fileId: UUID, val mime: String?, val size: Long?, val durationMs: Int? = null, val fileName: String? = null)

/** Contract schema Conversation. */
data class ConversationDto(
    val id: UUID,
    val kind: ConversationKind,
    val title: LocalizedText?,
    val readOnly: Boolean,
    val supervised: Boolean,
    val memberCount: Int,
    val lastMessage: MessageDto?,
    val unreadCount: Int,
    val muted: Boolean,
    val myRole: ParticipantRole,
    val pinnedMessageIds: List<UUID>,
    val lastReadSeq: Long,
    val members: List<MemberDto>,
)

data class MemberDto(val userId: UUID, val displayName: String, val role: ParticipantRole, val lastReadSeq: Long)

/** Contract schema ConversationCreate. */
data class ConversationCreateDto(
    val kind: ConversationKind,
    val title: LocalizedText? = null,
    val memberIds: List<UUID> = emptyList(),
    val contextRef: UUID? = null,
)

/** Contract schema MessageSend; over STOMP it also names the conversation. */
data class MessageSendDto(
    val clientMsgId: String,
    val kind: String = "TEXT",
    val body: String? = null,
    val fileIds: List<UUID> = emptyList(),
    val replyToId: UUID? = null,
    val mentionIds: List<UUID> = emptyList(),
    val conversationId: UUID? = null,
)

data class ConversationPageDto(val items: List<ConversationDto>, val nextCursor: String?)

data class ReadDto(val lastReadSeq: Long, val conversationId: UUID? = null)

data class SettingsDto(val muted: Boolean? = null, val mutedUntil: Instant? = null)

data class MembersDto(val userIds: List<UUID>)

data class MessagePatchDto(val body: String? = null, val pinned: Boolean? = null)

data class ReportDto(val reason: String, val note: String? = null)

data class BlockDto(val userId: UUID)

/** Contract schema MessageReport. */
data class MessageReportDto(
    val id: UUID,
    val messageId: UUID,
    val conversationId: UUID,
    val reporterId: UUID?,
    val reason: String,
    val note: String?,
    val status: String,
    val createdAt: Instant,
    val message: MessageDto?,
    val reporterName: String? = null,
)

data class ReportDecisionDto(val status: String)

data class ExportRequestDto(
    val conversationIds: List<UUID> = emptyList(),
    val userId: UUID? = null,
    val from: Instant? = null,
    val to: Instant? = null,
    val reason: String,
)

/** A frame on `/topic/conversation.{id}`: a new or changed message, a read receipt, or someone typing. */
data class ChatEvent(
    val type: String,
    val conversationId: UUID,
    val message: MessageDto? = null,
    val userId: UUID? = null,
    val displayName: String? = null,
    val seq: Long? = null,
)

/** Answer to a STOMP send on `/user/queue/acks` (or a problem on `/user/queue/errors`). */
data class SendAck(val clientMsgId: String, val conversationId: UUID, val id: UUID? = null, val seq: Long? = null, val code: String? = null, val message: String? = null)

/** Someone the caller may message directly; [reason] explains why not right now when [allowedNow] is false. */
data class ContactDto(val userId: UUID, val displayName: String, val roleKeys: List<String>, val allowedNow: Boolean, val reason: String?)
