package app.taallam.files.internal

import app.taallam.platform.crypto.StreamEncryptor
import java.io.InputStream
import java.nio.file.Files
import java.nio.file.Path
import java.nio.file.StandardCopyOption

/** Blob store for file content. Keys follow `tenants/{tenantId}/{purpose}/{yyyy}/{mm}/{uuid}` (docs/04-architecture.md). */
interface FileStorage {
    /** Writes [content] under [key]; returns the number of plaintext bytes written. Fails when more than [maxBytes] arrive. */
    fun put(key: String, content: InputStream, maxBytes: Long): Long
    fun get(key: String): InputStream
    fun delete(key: String)
}

class TooLargeException : RuntimeException("Content exceeds the declared size")

/**
 * Local-disk storage, encrypted at rest with AES-256-GCM (one IV per object). Writes go to a temporary file and are
 * moved into place atomically, so a failed upload never leaves a partial object behind.
 */
class LocalEncryptedFileStorage(private val root: Path, private val crypto: StreamEncryptor) : FileStorage {
    init {
        Files.createDirectories(root)
    }

    override fun put(key: String, content: InputStream, maxBytes: Long): Long {
        val target = resolve(key)
        Files.createDirectories(target.parent)
        val tmp = Files.createTempFile(target.parent, ".upload", ".tmp")
        try {
            var total = 0L
            Files.newOutputStream(tmp).use { raw ->
                crypto.encrypting(raw).use { out ->
                    val buf = ByteArray(64 * 1024)
                    while (true) {
                        val n = content.read(buf)
                        if (n < 0) break
                        total += n
                        if (total > maxBytes) throw TooLargeException()
                        out.write(buf, 0, n)
                    }
                }
            }
            Files.move(tmp, target, StandardCopyOption.REPLACE_EXISTING, StandardCopyOption.ATOMIC_MOVE)
            return total
        } finally {
            Files.deleteIfExists(tmp)
        }
    }

    override fun get(key: String): InputStream = crypto.decrypting(Files.newInputStream(resolve(key)).buffered())

    override fun delete(key: String) {
        Files.deleteIfExists(resolve(key))
    }

    private fun resolve(key: String): Path {
        require(Regex("""^[a-z0-9/_-]+$""").matches(key) && !key.contains("..")) { "Invalid storage key" }
        val p = root.resolve(key).normalize()
        require(p.startsWith(root)) { "Invalid storage key" }
        return p
    }
}
