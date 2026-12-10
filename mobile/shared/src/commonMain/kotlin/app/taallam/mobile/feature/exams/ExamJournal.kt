package app.taallam.mobile.feature.exams

import app.taallam.mobile.api.AnswerSave
import app.taallam.mobile.api.AttemptPaper
import app.taallam.mobile.offline.LocalStore
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject

/**
 * The exam's local journal (M14, AT-7.3 "no lost answers"): every answer is written here first with an increasing
 * sequence number, so it survives the app being killed, a reboot or hours offline, and is sent when the connection
 * allows. The server keeps the newest answer per question by sequence, so replaying old entries is harmless.
 */
@Serializable
data class Journal(
    val attemptId: String,
    val seq: Long = 0,
    val entries: Map<String, Entry> = emptyMap(),
    val acked: Map<String, Long> = emptyMap(),
) {
    @Serializable
    data class Entry(val seq: Long, val response: JsonObject, val savedAt: String)

    fun record(examQuestionId: String, response: JsonObject, at: String): Journal {
        val next = seq + 1
        return copy(seq = next, entries = entries + (examQuestionId to Entry(next, response, at)))
    }

    /** Entries the server has not confirmed, oldest first. */
    fun pending(): List<AnswerSave> = entries.entries
        .filter { (id, e) -> (acked[id] ?: 0) < e.seq }
        .sortedBy { it.value.seq }
        .map { (id, e) -> AnswerSave(id, e.seq, e.savedAt, e.response) }

    /** Merges the server's acknowledgements; an older one never lowers what is already confirmed. */
    fun acknowledge(server: Map<String, Long>): Journal =
        copy(acked = acked + server.mapValues { (id, s) -> maxOf(s, acked[id] ?: 0) })

    /** Takes what the server already holds (resume on this or another device) unless the journal has something newer. */
    fun seed(paper: AttemptPaper, at: String): Journal {
        var out = this
        paper.sections.flatMap { it.questions }.forEach { q ->
            val server = q.savedSeq ?: 0
            if (server > 0) {
                out = out.acknowledge(mapOf(q.examQuestionId to server))
                val local = out.entries[q.examQuestionId]
                if (local == null || local.seq < server) {
                    out = out.copy(entries = out.entries + (q.examQuestionId to Entry(server, q.savedResponse ?: JsonObject(emptyMap()), at)))
                }
            }
            out = out.copy(seq = maxOf(out.seq, server))
        }
        return out
    }
}

/** Keeps journals in the device's private store (encrypted at rest by the OS; cleared on sign-out). */
class JournalRepository(private val store: LocalStore) {
    private val json = Json { ignoreUnknownKeys = true }
    private fun key(attemptId: String) = "exam.journal.$attemptId"

    fun load(attemptId: String): Journal =
        store.read(key(attemptId))?.let { runCatching { json.decodeFromString(Journal.serializer(), it) }.getOrNull() }
            ?.takeIf { it.attemptId == attemptId } ?: Journal(attemptId)

    fun save(journal: Journal) = store.write(key(journal.attemptId), json.encodeToString(Journal.serializer(), journal))

    fun clear(attemptId: String) = store.delete(key(attemptId))
}
