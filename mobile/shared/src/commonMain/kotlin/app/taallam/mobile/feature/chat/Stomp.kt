package app.taallam.mobile.feature.chat

import app.taallam.mobile.api.ChatEvent
import app.taallam.mobile.api.SendAck
import io.ktor.client.HttpClient
import io.ktor.client.plugins.websocket.WebSockets
import io.ktor.client.plugins.websocket.webSocket
import io.ktor.websocket.Frame
import io.ktor.websocket.readText
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharedFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.isActive
import kotlinx.coroutines.launch
import kotlinx.serialization.json.Json
import kotlin.random.Random

/** A STOMP 1.2 frame (ADR-0019). */
data class StompFrame(val command: String, val headers: Map<String, String> = emptyMap(), val body: String = "")

/** Pure STOMP frame codec, shared with the tests. */
object StompCodec {
    private const val NUL = '\u0000'

    private fun escape(v: String) = v.replace("\\", "\\\\").replace("\r", "\\r").replace("\n", "\\n").replace(":", "\\c")

    private fun unescape(v: String): String {
        val out = StringBuilder()
        var i = 0
        while (i < v.length) {
            val c = v[i]
            if (c == '\\' && i + 1 < v.length) {
                out.append(when (v[i + 1]) { 'n' -> '\n'; 'r' -> '\r'; 'c' -> ':'; else -> v[i + 1] })
                i += 2
            } else {
                out.append(c)
                i++
            }
        }
        return out.toString()
    }

    /** CONNECT headers are sent as they are (STOMP 1.2 value encoding excludes CONNECT/CONNECTED). */
    fun encode(f: StompFrame): String {
        val esc: (String) -> String = if (f.command == "CONNECT") { v -> v } else ::escape
        val head = buildString {
            append(f.command).append('\n')
            f.headers.forEach { (k, v) -> append(esc(k)).append(':').append(esc(v)).append('\n') }
            append('\n')
        }
        return head + f.body + NUL
    }

    /** Splits received text into frames, skipping heartbeats; returns the incomplete tail to prepend to the next chunk. */
    fun decode(data: String): Pair<List<StompFrame>, String> {
        val frames = mutableListOf<StompFrame>()
        var i = 0
        while (i < data.length) {
            while (i < data.length && (data[i] == '\n' || data[i] == '\r')) i++
            if (i >= data.length) break
            val headEnd = data.indexOf("\n\n", i)
            if (headEnd < 0) return frames to data.substring(i)
            val lines = data.substring(i, headEnd).replace("\r", "").split('\n')
            val headers = LinkedHashMap<String, String>()
            for (line in lines.drop(1)) {
                val at = line.indexOf(':')
                if (at < 0) continue
                val k = unescape(line.substring(0, at))
                if (k !in headers) headers[k] = unescape(line.substring(at + 1)) // the first occurrence wins
            }
            val start = headEnd + 2
            val length = headers["content-length"]?.toIntOrNull()
            val body: String
            val next: Int
            if (length != null) {
                // content-length counts UTF-8 bytes.
                val bytes = data.substring(start).encodeToByteArray()
                if (bytes.size < length + 1) return frames to data.substring(i)
                body = bytes.copyOfRange(0, length).decodeToString()
                next = start + body.length + 1
            } else {
                val end = data.indexOf(NUL, start)
                if (end < 0) return frames to data.substring(i)
                body = data.substring(start, end)
                next = end + 1
            }
            frames += StompFrame(lines.first(), headers, body)
            i = next
        }
        return frames to ""
    }
}

enum class LiveStatus { CONNECTING, CONNECTED, OFFLINE }

/** What the live connection reports to the chat store. */
sealed interface LiveEvent {
    data class Event(val event: ChatEvent) : LiveEvent
    data class Ack(val ack: SendAck) : LiveEvent
    data class Failed(val ack: SendAck) : LiveEvent
    /** Connected (again): fill any gap with REST. */
    data object Connected : LiveEvent
}

/** The live chat connection; the store falls back to REST whenever [send] returns false. */
interface ChatRealtime {
    val status: StateFlow<LiveStatus>
    val events: SharedFlow<LiveEvent>
    fun start(scope: CoroutineScope)
    fun stop()
    /** Queues a JSON frame; false when not connected. */
    fun send(destination: String, json: String): Boolean
}

/**
 * STOMP over a WebSocket to `/ws`: CONNECT carries the bearer token, the three user queues are subscribed, heartbeats
 * every 10 s, and it reconnects with jittered backoff (asking for a fresh token each time).
 */
class StompChatRealtime(
    baseUrl: String,
    private val token: suspend () -> String?,
    private val language: () -> String,
    client: HttpClient = HttpClient(),
    private val heartbeatMs: Long = 10_000,
) : ChatRealtime {
    private val url = baseUrl.trimEnd('/').replaceFirst("https://", "wss://").replaceFirst("http://", "ws://") + "/ws"
    private val http = client.config { install(WebSockets) }
    private val json = Json { ignoreUnknownKeys = true; explicitNulls = false }
    private val _status = MutableStateFlow(LiveStatus.OFFLINE)
    override val status: StateFlow<LiveStatus> = _status
    private val _events = MutableSharedFlow<LiveEvent>(extraBufferCapacity = 64)
    override val events: SharedFlow<LiveEvent> = _events
    private var outbox: Channel<String>? = null
    private var job: Job? = null

    override fun start(scope: CoroutineScope) {
        if (job?.isActive == true) return
        job = scope.launch {
            var attempt = 0
            while (isActive) {
                _status.value = LiveStatus.CONNECTING
                val bearer = token()
                if (bearer == null) {
                    _status.value = LiveStatus.OFFLINE
                    return@launch
                }
                try {
                    http.webSocket(url) {
                        val out = Channel<String>(Channel.BUFFERED)
                        send(Frame.Text(StompCodec.encode(StompFrame("CONNECT", mapOf(
                            "accept-version" to "1.2", "host" to "taallam", "heart-beat" to "$heartbeatMs,$heartbeatMs",
                            "Authorization" to "Bearer $bearer", "Accept-Language" to language(),
                        )))))
                        val writer = launch { for (text in out) send(Frame.Text(text)) }
                        var beat: Job? = null
                        var buffer = ""
                        try {
                            for (frame in incoming) {
                                if (frame !is Frame.Text) continue
                                val (frames, rest) = StompCodec.decode(buffer + frame.readText())
                                buffer = rest
                                for (f in frames) when (f.command) {
                                    "CONNECTED" -> {
                                        attempt = 0
                                        QUEUES.forEachIndexed { n, q -> send(Frame.Text(StompCodec.encode(StompFrame("SUBSCRIBE", mapOf("id" to "sub-$n", "destination" to q))))) }
                                        outbox = out
                                        beat = launch { while (isActive) { delay(heartbeatMs); out.trySend("\n") } }
                                        _status.value = LiveStatus.CONNECTED
                                        _events.emit(LiveEvent.Connected)
                                    }
                                    "MESSAGE" -> dispatch(f)
                                    "ERROR" -> return@webSocket // expired token or refused: reconnect with a fresh one
                                }
                            }
                        } finally {
                            outbox = null
                            beat?.cancel()
                            writer.cancel()
                            out.close()
                        }
                    }
                } catch (e: CancellationException) {
                    throw e
                } catch (_: Exception) {
                    // Network loss or refused handshake: retry below.
                }
                outbox = null
                _status.value = LiveStatus.OFFLINE
                val backoff = minOf(30_000L, 1000L shl minOf(attempt++, 5))
                delay((backoff * (0.75 + Random.nextDouble() * 0.5)).toLong())
            }
        }
    }

    private suspend fun dispatch(f: StompFrame) {
        val sub = f.headers["subscription"] ?: return
        val event = runCatching {
            when (sub) {
                "sub-0" -> LiveEvent.Event(json.decodeFromString(ChatEvent.serializer(), f.body))
                "sub-1" -> LiveEvent.Ack(json.decodeFromString(SendAck.serializer(), f.body))
                "sub-2" -> LiveEvent.Failed(json.decodeFromString(SendAck.serializer(), f.body))
                else -> null
            }
        }.getOrNull() ?: return
        _events.emit(event)
    }

    override fun stop() {
        job?.cancel()
        job = null
        outbox = null
        _status.value = LiveStatus.OFFLINE
    }

    override fun send(destination: String, json: String): Boolean {
        val out = outbox ?: return false
        return out.trySend(StompCodec.encode(StompFrame("SEND", mapOf("destination" to destination, "content-type" to "application/json"), json))).isSuccess
    }

    private companion object {
        val QUEUES = listOf("/user/queue/chat", "/user/queue/acks", "/user/queue/errors")
    }
}
