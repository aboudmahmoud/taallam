package app.taallam.mobile.api

import kotlinx.serialization.Serializable

/** Contract schema Attachment (a CHAT file; the download link comes from GET /files/{id}). */
@Serializable
data class ChatAttachment(val fileId: String, val mime: String? = null, val size: Long? = null, val durationMs: Int? = null, val fileName: String? = null)

/** Contract schema Message. */
@Serializable
data class ChatMessage(
    val id: String,
    val conversationId: String,
    val seq: Long,
    val clientMsgId: String,
    val senderId: String,
    val senderName: String? = null,
    val kind: String = "TEXT",
    val body: String? = null,
    val attachments: List<ChatAttachment> = emptyList(),
    val pinned: Boolean = false,
    val deleted: Boolean = false,
    val editedAt: String? = null,
    val sentAt: String,
    val readCount: Int? = null,
)

@Serializable
data class ChatMember(val userId: String, val displayName: String = "", val role: String = "MEMBER", val lastReadSeq: Long = 0)

/** Contract schema Conversation. */
@Serializable
data class Conversation(
    val id: String,
    val kind: String,
    val title: LocalizedText? = null,
    val readOnly: Boolean = false,
    val supervised: Boolean = false,
    val memberCount: Int = 0,
    val lastMessage: ChatMessage? = null,
    val unreadCount: Int = 0,
    val muted: Boolean = false,
    val myRole: String = "MEMBER",
    val lastReadSeq: Long = 0,
    val members: List<ChatMember> = emptyList(),
)

@Serializable
data class ConversationPage(val items: List<Conversation> = emptyList(), val nextCursor: String? = null)

/** Contract schema MessageSend; over STOMP it also names the conversation. */
@Serializable
data class MessageSend(
    val clientMsgId: String,
    val kind: String = "TEXT",
    val body: String? = null,
    val fileIds: List<String> = emptyList(),
    val conversationId: String? = null,
)

@Serializable
data class ReadReceipt(val lastReadSeq: Long, val conversationId: String? = null)

@Serializable
data class ConversationCreate(val kind: String, val memberIds: List<String> = emptyList(), val title: LocalizedText? = null, val contextRef: String? = null)

/** Contract schema ChatContact: someone I may message directly, and why not right now. */
@Serializable
data class ChatContact(val userId: String, val displayName: String, val roleKeys: List<String> = emptyList(), val allowedNow: Boolean = true, val reason: String? = null)

/** Contract schema ChatEvent: a new or changed message, a read receipt, someone typing, or a conversation change. */
@Serializable
data class ChatEvent(
    val type: String,
    val conversationId: String,
    val message: ChatMessage? = null,
    val userId: String? = null,
    val displayName: String? = null,
    val seq: Long? = null,
)

/** Contract schema SendAck: the answer to a STOMP send (with [code] on the errors queue). */
@Serializable
data class SendAck(val clientMsgId: String, val conversationId: String, val id: String? = null, val seq: Long? = null, val code: String? = null)

@Serializable
data class ReportBody(val reason: String, val note: String? = null)

/** Contract schema FileInfo. */
@Serializable
data class FileInfo(val id: String, val fileName: String? = null, val mime: String? = null, val size: Long? = null, val status: String? = null, val downloadUrl: String? = null)

/** Contract schema TicketComment. */
@Serializable
data class TicketComment(val id: String, val authorId: String? = null, val authorName: String? = null, val body: String, val internal: Boolean = false, val createdAt: String)

/** Contract schema Ticket. */
@Serializable
data class Ticket(
    val id: String,
    val number: String,
    val kind: String,
    val category: String = "",
    val subject: String,
    val body: String,
    val studentId: String? = null,
    val studentName: String? = null,
    val raisedBy: String,
    val raisedByName: String? = null,
    val status: String,
    val priority: String,
    val assigneeId: String? = null,
    val assigneeName: String? = null,
    val slaDueAt: String,
    val overdue: Boolean = false,
    val satisfaction: Int? = null,
    val createdAt: String,
    val version: Long,
    val comments: List<TicketComment>? = null,
)

@Serializable
data class TicketPage(val items: List<Ticket> = emptyList(), val nextCursor: String? = null)

/** Create and merge-patch body for a ticket. */
@Serializable
data class TicketWrite(
    val kind: String? = null,
    val category: String? = null,
    val subject: String? = null,
    val body: String? = null,
    val studentId: String? = null,
    val status: String? = null,
    val satisfaction: Int? = null,
)

@Serializable
data class CommentWrite(val body: String, val internal: Boolean = false)
