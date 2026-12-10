package app.taallam.platform.crypto

import java.security.SecureRandom
import java.util.Base64
import javax.crypto.Cipher
import javax.crypto.spec.GCMParameterSpec
import javax.crypto.spec.SecretKeySpec

/**
 * AES-256-GCM encryption for sensitive columns (national IDs, medical notes, TOTP secrets).
 * Output format: base64(version byte | 12-byte IV | ciphertext+tag). The key comes from configuration, never from the repository.
 */
class FieldEncryptor(private val base64Key: String) {
    /** A stream cipher for [label] (e.g. "files") under a key derived from this one. */
    fun streamEncryptor(label: String): StreamEncryptor = StreamEncryptor(SecretKeySpec(derivedKey(label), "AES"))

    /** 32 bytes derived from this key for [label] (HMAC-SHA256), for purposes such as signing download links. */
    fun derivedKey(label: String): ByteArray {
        val mac = javax.crypto.Mac.getInstance("HmacSHA256")
        mac.init(SecretKeySpec(Base64.getDecoder().decode(base64Key), "HmacSHA256"))
        return mac.doFinal(label.toByteArray(Charsets.UTF_8))
    }

    private val key = SecretKeySpec(Base64.getDecoder().decode(base64Key).also { require(it.size == 32) { "Field key must be 32 bytes" } }, "AES")
    private val random = SecureRandom()

    fun encrypt(plain: String?): String? {
        if (plain == null) return null
        val iv = ByteArray(12).also(random::nextBytes)
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.ENCRYPT_MODE, key, GCMParameterSpec(128, iv)) }
        val ct = cipher.doFinal(plain.toByteArray(Charsets.UTF_8))
        return Base64.getEncoder().encodeToString(byteArrayOf(1) + iv + ct)
    }

    fun decrypt(encoded: String?): String? {
        if (encoded == null) return null
        val bytes = Base64.getDecoder().decode(encoded)
        require(bytes[0] == 1.toByte()) { "Unknown ciphertext version" }
        val iv = bytes.copyOfRange(1, 13)
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, iv)) }
        return String(cipher.doFinal(bytes, 13, bytes.size - 13), Charsets.UTF_8)
    }

    companion object {
        fun generateKey(): String = Base64.getEncoder().encodeToString(ByteArray(32).also(SecureRandom()::nextBytes))
    }
}

/**
 * Streaming AES-256-GCM for stored files. Format: version byte | 12-byte IV | ciphertext+tag.
 * Obtain one from [FieldEncryptor.streamEncryptor]: its key is derived per purpose, so file and field ciphertexts never share a key.
 */
class StreamEncryptor(private val key: SecretKeySpec) {
    private val random = SecureRandom()

    fun encrypting(out: java.io.OutputStream): java.io.OutputStream {
        val iv = ByteArray(12).also(random::nextBytes)
        out.write(1)
        out.write(iv)
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.ENCRYPT_MODE, key, GCMParameterSpec(128, iv)) }
        return javax.crypto.CipherOutputStream(out, cipher)
    }

    fun decrypting(input: java.io.InputStream): java.io.InputStream {
        require(input.read() == 1) { "Unknown ciphertext version" }
        val iv = input.readNBytes(12)
        require(iv.size == 12) { "Truncated ciphertext" }
        val cipher = Cipher.getInstance("AES/GCM/NoPadding").apply { init(Cipher.DECRYPT_MODE, key, GCMParameterSpec(128, iv)) }
        return javax.crypto.CipherInputStream(input, cipher)
    }

}
