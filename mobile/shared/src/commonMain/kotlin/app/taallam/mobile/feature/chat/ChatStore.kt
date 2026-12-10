package app.taallam.mobile.feature.chat

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.ChatContact
import app.taallam.mobile.api.ChatEvent
import app.taallam.mobile.api.ChatMessage
import app.taallam.mobile.api.Conversation
import app.taallam.mobile.api.ConversationCreate
import app.taallam.mobile.api.MessageSend
import app.taallam.mobile.api.ReadReceipt
import app.taallam.mobile.api.SendAck
import app.taallam.mobile.api.TaallamApi
import app.taallam.mobile.feature.homework.PickedFile
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import kotlinx.io.IOException
import kotlinx.serialization.json.Json
import kotlin.random.Random
import kotlin.time.Clock

enum class LineState { SENT, SENDING, FAILED }

/** One message on screen: stored ones have a seq; ones being sent carry their state. */
data class ChatLine(
    val clientMsgId: String,
    val id: String? = null,
    val seq: Long? = null,
    val senderId: String,
    val senderName: String? = null,
    val kind: String = "TEXT",
    val body: String? = null,
    val fileIds: List<String> = emptyList(),
    val durationMs: Int? = null,
    val deleted: Boolean = false,
    val sentAt: String,
    val readCount: Int? = null,
    val state: LineState = LineState.SENT,
    val error: String? = null,
)

fun ChatMessage.toLine() = ChatLine(
    clientMsgId = clientMsgId, id = id, seq = seq, senderId = senderId, senderName = senderName, kind = kind, body = body,
    fileIds = attachments.map { it.fileId }, durationMs = attachments.firstOrNull()?.durationMs, deleted = deleted, sentAt = sentAt, readCount = readCount,
)

/** Pure list rules, shared with the tests. */
object ChatLines {
    /** One entry per stored message, ordered by seq (the server's order); a stored copy replaces its pending one; pending ones follow. */
    fun merge(list: List<ChatLine>, incoming: List<ChatLine>): List<ChatLine> {
        val stored = LinkedHashMap<String, ChatLine>()
        list.filter { it.seq != null && it.id != null }.forEach { stored[it.id!!] = it }
        incoming.filter { it.id != null }.forEach { stored[it.id!!] = it }
        val sorted = stored.values.sortedBy { it.seq }
        val storedClientIds = sorted.mapTo(HashSet()) { it.clientMsgId }
        return sorted + list.filter { it.seq == null && it.clientMsgId !in storedClientIds }
    }

    fun fail(list: List<ChatLine>, clientMsgId: String, code: String) =
        list.map { if (it.clientMsgId == clientMsgId && it.seq == null) it.copy(state = LineState.FAILED, error = code) else it }

    fun lastSeq(list: List<ChatLine>): Long = list.maxOfOrNull { it.seq ?: 0 } ?: 0

    /** In a direct chat, my message is seen once another (non-observer) member has read up to it. */
    fun seen(c: Conversation, line: ChatLine, me: String): Boolean = line.seq != null &&
        c.members.any { it.userId != me && it.role != "OBSERVER" && it.lastReadSeq >= line.seq }
}

data class ChatState(
    val loading: Boolean = false,
    val conversations: List<Conversation> = emptyList(),
    val open: Conversation? = null,
    val lines: List<ChatLine> = emptyList(),
    val typing: Map<String, String> = emptyMap(),
    val contacts: List<ChatContact>? = null,
    val live: LiveStatus = LiveStatus.OFFLINE,
    /** Downloaded attachments by file id (images to show, voice notes to play). */
    val files: Map<String, ByteArray> = emptyMap(),
    val reported: Boolean = false,
    val error: String? = null,
)

sealed interface ChatIntent {
    data object Load : ChatIntent
    data class Open(val id: String) : ChatIntent
    data object Close : ChatIntent
    data class Send(val text: String) : ChatIntent
    /** An image or a recorded voice note: uploaded as a CHAT file, then sent. */
    data class SendFile(val file: PickedFile, val kind: String, val durationMs: Int? = null) : ChatIntent
    data class Retry(val clientMsgId: String) : ChatIntent
    data object Typing : ChatIntent
    data class Delete(val id: String) : ChatIntent
    data class Report(val id: String) : ChatIntent
    data class LoadFile(val fileId: String) : ChatIntent
    data class FindContacts(val q: String) : ChatIntent
    data class StartDirect(val userId: String) : ChatIntent
}

/**
 * Chat on the phone (M23, R10.1). Live over STOMP when connected, REST otherwise; every send carries a clientMsgId so a
 * retry never doubles a message. After a reconnect the open conversation is filled from REST (`afterSeq`).
 */
class ChatStore(
    private val api: TaallamApi,
    private val me: () -> String?,
    private val scope: CoroutineScope,
    private val realtime: ChatRealtime? = null,
    private val clock: Clock = Clock.System,
) {
    private val _state = MutableStateFlow(ChatState())
    val state: StateFlow<ChatState> = _state
    private val json = Json { encodeDefaults = false; explicitNulls = false }
    /** What a pending message needs to be sent again. */
    private val outgoing = HashMap<String, Pair<MessageSend, PickedFile?>>()
    private var lastTyping = 0L

    init {
        if (realtime != null) {
            scope.launch { realtime.status.collect { s -> _state.update { it.copy(live = s) } } }
            scope.launch { realtime.events.collect(::onLive) }
            realtime.start(scope)
        }
    }

    fun dispatch(intent: ChatIntent) {
        when (intent) {
            ChatIntent.Load -> {
                _state.update { it.copy(loading = true, error = null) }
                guard { loadList() }
            }
            is ChatIntent.Open -> {
                val c = _state.value.conversations.firstOrNull { it.id == intent.id }
                _state.update { it.copy(open = c, lines = emptyList(), error = null, reported = false) }
                guard {
                    val conv = api.conversation(intent.id)
                    val page = api.messages(intent.id).map { it.toLine() }
                    _state.update { s -> s.copy(open = conv, lines = ChatLines.merge(emptyList(), page)) }
                    markRead()
                }
            }
            ChatIntent.Close -> {
                _state.update { it.copy(open = null, lines = emptyList(), contacts = null) }
                guard { loadList() }
            }
            is ChatIntent.Send -> {
                val text = intent.text.trim()
                val c = _state.value.open ?: return
                if (text.isEmpty()) return
                send(c.id, MessageSend(clientMsgId = newId(), body = text), null)
            }
            is ChatIntent.SendFile -> {
                val c = _state.value.open ?: return
                send(c.id, MessageSend(clientMsgId = newId(), kind = intent.kind), intent.file, intent.durationMs)
            }
            is ChatIntent.Retry -> {
                val c = _state.value.open ?: return
                val (msg, file) = outgoing[intent.clientMsgId] ?: return
                send(c.id, msg, file)
            }
            ChatIntent.Typing -> {
                val c = _state.value.open ?: return
                val now = clock.now().toEpochMilliseconds()
                if (now - lastTyping < 3000) return
                lastTyping = now
                realtime?.send("/app/chat.typing", """{"conversationId":"${c.id}"}""")
            }
            is ChatIntent.Delete -> guard {
                api.deleteMessage(intent.id)
                _state.update { s -> s.copy(lines = s.lines.map { if (it.id == intent.id) it.copy(deleted = true, body = null, fileIds = emptyList()) else it }) }
            }
            is ChatIntent.Report -> guard {
                api.reportMessage(intent.id, "INAPPROPRIATE")
                _state.update { it.copy(reported = true) }
            }
            is ChatIntent.LoadFile -> {
                if (intent.fileId in _state.value.files) return
                guard {
                    val info = api.fileInfo(intent.fileId)
                    val url = info.downloadUrl ?: throw ApiException(409, "file-not-ready")
                    val bytes = api.download(url)
                    _state.update { s -> s.copy(files = s.files + (intent.fileId to bytes)) }
                }
            }
            is ChatIntent.FindContacts -> guard {
                val list = api.chatContacts(intent.q)
                _state.update { it.copy(contacts = list) }
            }
            is ChatIntent.StartDirect -> guard {
                val c = api.createConversation(ConversationCreate(kind = "DIRECT", memberIds = listOf(intent.userId)))
                _state.update { s -> s.copy(contacts = null, conversations = listOf(c) + s.conversations.filter { it.id != c.id }) }
                dispatch(ChatIntent.Open(c.id))
            }
        }
    }

    private suspend fun loadList() {
        val page = api.conversations()
        _state.update { it.copy(loading = false, conversations = sortList(page.items)) }
    }

    private fun send(conversationId: String, msg: MessageSend, file: PickedFile?, durationMs: Int? = null) {
        val user = me() ?: return
        outgoing[msg.clientMsgId] = msg to file
        val pending = ChatLine(
            clientMsgId = msg.clientMsgId, senderId = user, kind = msg.kind, body = msg.body, durationMs = durationMs,
            sentAt = clock.now().toString(), state = LineState.SENDING,
        )
        _state.update { s -> s.copy(lines = s.lines.filterNot { it.clientMsgId == msg.clientMsgId && it.seq == null } + pending) }
        // Nothing to upload and connected: hand it to the live connection now, so messages leave in the order typed.
        if ((file == null || msg.fileIds.isNotEmpty()) && sendLive(conversationId, msg)) return
        scope.launch {
            try {
                var ready = msg
                if (file != null && msg.fileIds.isEmpty()) {
                    val fileId = api.upload(file.name, file.mime, file.bytes, "CHAT")
                    ready = msg.copy(fileIds = listOf(fileId))
                    outgoing[msg.clientMsgId] = ready to null // uploaded once; a retry only resends
                    _state.update { s -> s.copy(files = s.files + (fileId to file.bytes)) }
                }
                if (!sendLive(conversationId, ready)) {
                    val stored = api.sendMessage(conversationId, ready)
                    stored(conversationId, stored.toLine())
                }
            } catch (e: ApiException) {
                _state.update { s -> s.copy(lines = ChatLines.fail(s.lines, msg.clientMsgId, e.code)) }
            } catch (_: IOException) {
                _state.update { s -> s.copy(lines = ChatLines.fail(s.lines, msg.clientMsgId, "network")) }
            }
        }
    }

    private fun sendLive(conversationId: String, msg: MessageSend): Boolean =
        realtime?.send("/app/chat.send", json.encodeToString(MessageSend.serializer(), msg.copy(conversationId = conversationId))) == true

    private fun stored(conversationId: String, line: ChatLine) {
        outgoing.remove(line.clientMsgId)
        _state.update { s -> if (s.open?.id == conversationId) s.copy(lines = ChatLines.merge(s.lines, listOf(line))) else s }
        scope.launch { markRead() }
    }

    private suspend fun onLive(e: LiveEvent) {
        when (e) {
            is LiveEvent.Event -> onEvent(e.event)
            is LiveEvent.Ack -> onAck(e.ack)
            is LiveEvent.Failed -> _state.update { s -> s.copy(lines = ChatLines.fail(s.lines, e.ack.clientMsgId, e.ack.code ?: "unknown")) }
            LiveEvent.Connected -> runCatching {
                // Fill what was missed while offline.
                loadList()
                val open = _state.value.open ?: return@runCatching
                val after = ChatLines.lastSeq(_state.value.lines)
                val missed = api.messages(open.id, afterSeq = after.takeIf { it > 0 }, limit = 200).map { it.toLine() }
                _state.update { s -> s.copy(lines = ChatLines.merge(s.lines, missed)) }
                markRead()
            }
        }
    }

    private fun onAck(ack: SendAck) {
        val (msg, _) = outgoing.remove(ack.clientMsgId) ?: return
        if (ack.id == null || ack.seq == null) return
        _state.update { s ->
            if (s.open?.id != ack.conversationId) return@update s
            val pending = s.lines.firstOrNull { it.clientMsgId == ack.clientMsgId && it.seq == null } ?: return@update s
            s.copy(lines = ChatLines.merge(s.lines, listOf(pending.copy(id = ack.id, seq = ack.seq, fileIds = msg.fileIds, state = LineState.SENT))))
        }
        scope.launch { markRead() }
    }

    private fun onEvent(e: ChatEvent) {
        val mine = me()
        when (e.type) {
            "message", "update" -> {
                val m = e.message ?: return
                _state.update { s ->
                    val lines = if (s.open?.id == e.conversationId) ChatLines.merge(s.lines, listOf(m.toLine())) else s.lines
                    val list = if (e.type == "message") s.conversations.map {
                        if (it.id != e.conversationId) it
                        else it.copy(lastMessage = m, unreadCount = if (m.senderId == mine || s.open?.id == it.id) it.unreadCount else it.unreadCount + 1)
                    } else s.conversations
                    s.copy(lines = lines, conversations = sortList(list), typing = s.typing - e.conversationId)
                }
                if (e.type == "message" && _state.value.conversations.none { it.id == e.conversationId }) guard { loadList() }
                if (_state.value.open?.id == e.conversationId) scope.launch { markRead() }
            }
            "read" -> {
                val user = e.userId ?: return
                val seq = e.seq ?: return
                _state.update { s ->
                    fun Conversation.apply() = copy(members = members.map { if (it.userId == user && it.lastReadSeq < seq) it.copy(lastReadSeq = seq) else it })
                    s.copy(open = s.open?.let { if (it.id == e.conversationId) it.apply() else it })
                }
            }
            "typing" -> if (e.userId != mine) _state.update { it.copy(typing = it.typing + (e.conversationId to (e.displayName ?: ""))) }
            "conversation" -> guard { loadList() }
        }
    }

    /** Tells the others how far I have read (observers leave no receipts). */
    private suspend fun markRead() {
        val s = _state.value
        val c = s.open ?: return
        val top = ChatLines.lastSeq(s.lines)
        if (top <= c.lastReadSeq || c.myRole == "OBSERVER") return
        _state.update { st -> st.copy(open = st.open?.copy(lastReadSeq = top), conversations = st.conversations.map { if (it.id == c.id) it.copy(unreadCount = 0, lastReadSeq = top) else it }) }
        val live = realtime?.send("/app/chat.read", json.encodeToString(ReadReceipt.serializer(), ReadReceipt(top, c.id))) == true
        if (!live) runCatching { api.markConversationRead(c.id, top) }
    }

    private fun sortList(list: List<Conversation>) = list.sortedByDescending { it.lastMessage?.sentAt ?: "" }

    private fun newId(): String {
        val bytes = Random.nextBytes(16)
        bytes[6] = ((bytes[6].toInt() and 0x0f) or 0x40).toByte()
        bytes[8] = ((bytes[8].toInt() and 0x3f) or 0x80).toByte()
        val hex = bytes.joinToString("") { (it.toInt() and 0xff).toString(16).padStart(2, '0') }
        return "${hex.substring(0, 8)}-${hex.substring(8, 12)}-${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}"
    }

    private fun guard(block: suspend () -> Unit) {
        scope.launch {
            try {
                block()
            } catch (e: ApiException) {
                _state.update { it.copy(loading = false, error = e.code) }
            } catch (_: IOException) {
                _state.update { it.copy(loading = false, error = "network") }
            }
        }
    }
}
