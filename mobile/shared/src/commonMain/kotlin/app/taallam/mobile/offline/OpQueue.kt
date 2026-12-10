package app.taallam.mobile.offline

import app.taallam.mobile.api.ApiException
import app.taallam.mobile.api.SyncOp
import app.taallam.mobile.api.SyncOpResult
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.io.IOException
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlin.time.Clock
import kotlin.uuid.ExperimentalUuidApi
import kotlin.uuid.Uuid

/** An op the server would not apply as sent: a conflict (with the server's current value) or a rejection (problem code). */
@Serializable
data class OpIssue(val opId: String, val type: String, val status: String, val code: String? = null, val serverVersion: JsonElement? = null)

@Serializable
private data class QueueFile(val pending: List<SyncOp> = emptyList(), val issues: List<OpIssue> = emptyList())

/** What one flush did. [offline] is true when the server could not be reached and the ops stay queued. */
data class FlushResult(val applied: Int, val issues: List<OpIssue>, val remaining: Int, val offline: Boolean)

/**
 * The offline write queue (ADR-0006 §6.2). Ops are stored before anything is sent, sent in order in batches of at most
 * 100, and removed only once the server answered for them, so a lost response is retried and answered DUPLICATE.
 * Conflicts and rejections leave the queue and are kept for the user to review.
 */
class OpQueue(private val store: LocalStore, private val send: suspend (List<SyncOp>) -> List<SyncOpResult>, private val clock: Clock = Clock.System) {
    private val mutex = Mutex()
    private val json = Json { ignoreUnknownKeys = true }
    private val key = "op-queue"

    private fun load(): QueueFile = store.read(key)?.let { runCatching { json.decodeFromString(QueueFile.serializer(), it) }.getOrNull() } ?: QueueFile()

    private fun save(file: QueueFile) = store.write(key, json.encodeToString(QueueFile.serializer(), file))

    val pendingCount: Int get() = load().pending.size

    val issues: List<OpIssue> get() = load().issues

    @OptIn(ExperimentalUuidApi::class)
    suspend fun enqueue(type: String, payload: JsonElement): String = mutex.withLock {
        val op = SyncOp(Uuid.random().toString(), type, clock.now().toString(), payload)
        val file = load()
        save(file.copy(pending = file.pending + op))
        op.opId
    }

    suspend fun dismissIssues() = mutex.withLock { save(load().copy(issues = emptyList())) }

    suspend fun flush(): FlushResult = mutex.withLock { drain() }

    private suspend fun drain(): FlushResult {
        var applied = 0
        val newIssues = mutableListOf<OpIssue>()
        while (true) {
            val file = load()
            if (file.pending.isEmpty()) return FlushResult(applied, newIssues, 0, offline = false)
            val batch = file.pending.take(100)
            val results = try {
                send(batch)
            } catch (e: IOException) {
                return FlushResult(applied, newIssues, file.pending.size, offline = true)
            } catch (e: ApiException) {
                // Signed out or the server failed: keep everything for the next attempt.
                return FlushResult(applied, newIssues, file.pending.size, offline = e.status >= 500)
            }
            val byId = results.associateBy { it.opId }
            val answered = mutableSetOf<String>()
            val issues = mutableListOf<OpIssue>()
            for (op in batch) {
                val r = byId[op.opId] ?: continue
                answered += op.opId
                when (r.status) {
                    "APPLIED", "DUPLICATE" -> applied++
                    else -> issues += OpIssue(op.opId, op.type, r.status, r.problem?.code, r.serverVersion)
                }
            }
            newIssues += issues
            save(QueueFile(file.pending.filterNot { it.opId in answered }, file.issues + issues))
            if (answered.isEmpty()) return FlushResult(applied, newIssues, file.pending.size, offline = false)
        }
    }
}
