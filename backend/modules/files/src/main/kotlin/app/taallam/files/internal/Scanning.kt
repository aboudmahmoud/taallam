package app.taallam.files.internal

import java.io.DataOutputStream
import java.io.InputStream
import java.net.InetSocketAddress
import java.net.Socket

sealed interface ScanResult {
    data object Clean : ScanResult
    data class Infected(val signature: String) : ScanResult
}

fun interface MalwareScanner {
    fun scan(content: InputStream): ScanResult
}

/** clamd INSTREAM protocol: "zINSTREAM\0", then chunks prefixed with a 4-byte big-endian length, then a zero length. */
class ClamAvScanner(private val host: String, private val port: Int, private val timeoutMs: Int = 30_000) : MalwareScanner {
    override fun scan(content: InputStream): ScanResult {
        Socket().use { socket ->
            socket.connect(InetSocketAddress(host, port), timeoutMs)
            socket.soTimeout = timeoutMs
            val out = DataOutputStream(socket.getOutputStream().buffered())
            out.write("zINSTREAM\u0000".toByteArray(Charsets.US_ASCII))
            val buf = ByteArray(32 * 1024)
            while (true) {
                val n = content.read(buf)
                if (n < 0) break
                out.writeInt(n)
                out.write(buf, 0, n)
            }
            out.writeInt(0)
            out.flush()
            val reply = socket.getInputStream().readAllBytes().toString(Charsets.US_ASCII).trimEnd('\u0000', '\n')
            return when {
                reply.endsWith("OK") -> ScanResult.Clean
                reply.endsWith("FOUND") -> ScanResult.Infected(reply.substringAfter(": ").removeSuffix(" FOUND"))
                else -> throw IllegalStateException("Unexpected clamd reply: $reply")
            }
        }
    }
}

/**
 * Checks that content matches its declared type by magic bytes, so a renamed executable cannot be stored as a PDF.
 * Types without a reliable signature (CSV, plain text) must be valid UTF-8 text without NUL bytes.
 */
object ContentSniffer {
    private val ZIP = byteArrayOf(0x50, 0x4B, 0x03, 0x04)
    private val signatures: Map<String, List<ByteArray>> = mapOf(
        "application/pdf" to listOf("%PDF-".toByteArray()),
        "image/png" to listOf(byteArrayOf(0x89.toByte(), 0x50, 0x4E, 0x47)),
        "image/jpeg" to listOf(byteArrayOf(0xFF.toByte(), 0xD8.toByte(), 0xFF.toByte())),
        "image/webp" to listOf("RIFF".toByteArray()),
        "image/gif" to listOf("GIF8".toByteArray()),
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" to listOf(ZIP),
        "application/vnd.openxmlformats-officedocument.wordprocessingml.document" to listOf(ZIP),
        "application/vnd.openxmlformats-officedocument.presentationml.presentation" to listOf(ZIP),
        "application/zip" to listOf(ZIP),
        "audio/mpeg" to listOf("ID3".toByteArray(), byteArrayOf(0xFF.toByte(), 0xFB.toByte())),
        "audio/mp4" to emptyList(),
        "video/mp4" to emptyList(),
    )
    private val textTypes = setOf("text/csv", "text/plain", "application/json")

    val allowed: Set<String> = signatures.keys + textTypes

    /** Returns null when [head] (the first bytes) is consistent with [mime], otherwise a reason. */
    fun check(mime: String, head: ByteArray): String? {
        if (mime in textTypes) {
            if (head.any { it == 0.toByte() }) return "binary content declared as text"
            val decoder = Charsets.UTF_8.newDecoder()
            // The head may cut a multi-byte character; ignore up to 3 trailing bytes.
            val ok = (0..3).any { cut -> head.size >= cut && runCatching { decoder.decode(java.nio.ByteBuffer.wrap(head, 0, head.size - cut)) }.isSuccess }
            return if (ok) null else "text is not UTF-8"
        }
        val sigs = signatures[mime] ?: return "type $mime is not accepted"
        if (mime == "audio/mp4" || mime == "video/mp4") {
            return if (head.size >= 8 && String(head, 4, 4, Charsets.US_ASCII) == "ftyp") null else "content is not MP4"
        }
        return if (sigs.any { sig -> head.size >= sig.size && sig.indices.all { head[it] == sig[it] } }) null else "content does not match $mime"
    }
}
