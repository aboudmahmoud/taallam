package app.taallam.files.internal

import app.taallam.files.FileAccessResolver
import app.taallam.files.FilePurpose
import app.taallam.files.FileStatus
import app.taallam.files.FilesApi
import app.taallam.files.StoredFile
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.NotFoundException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.PermissionMatcher
import org.slf4j.LoggerFactory
import java.io.ByteArrayInputStream
import java.io.InputStream
import java.security.DigestInputStream
import java.security.MessageDigest
import java.time.Clock
import java.time.Duration
import java.time.ZoneOffset
import java.util.HexFormat
import java.util.UUID
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

data class UploadRequest(val fileName: String, val mime: String, val size: Long, val purpose: FilePurpose, val sha256: String?)

class FilesService(
    private val repo: FileObjectRepository,
    private val storage: FileStorage,
    private val scanner: MalwareScanner?,
    private val tx: TenantTransactions,
    private val resolvers: () -> List<FileAccessResolver>,
    private val signingKey: ByteArray,
    private val clock: Clock,
) : FilesApi {
    private val log = LoggerFactory.getLogger(javaClass)

    fun createUpload(req: UploadRequest): FileObject {
        val ctx = TaallamContext.require()
        require(req.fileName.isNotBlank() && req.fileName.length <= 255) { "fileName must be 1-255 characters" }
        require(req.size in 1..MAX_SIZE) { "size must be between 1 byte and 100 MiB" }
        require(req.purpose != FilePurpose.GENERATED) { "GENERATED files are created by the server" }
        val accepted = acceptedTypes(req.purpose)
        if (req.mime !in accepted) throw DomainException("file-type-not-allowed", "Type ${req.mime} is not accepted for ${req.purpose}")
        req.sha256?.let { require(Regex("^[0-9a-fA-F]{64}$").matches(it)) { "sha256 must be 64 hex characters" } }
        val now = clock.instant()
        val id = app.taallam.kernel.Ids.newId()
        val date = now.atOffset(ZoneOffset.UTC)
        val key = "tenants/${ctx.requireTenant()}/${req.purpose.name.lowercase()}/${date.year}/${"%02d".format(date.monthValue)}/$id"
        return tx.newTransaction {
            repo.save(
                FileObject(ctx.requireUser(), req.purpose, sanitize(req.fileName), req.mime, req.size, req.sha256?.lowercase(), key, now.plus(UPLOAD_TTL))
                    .also { it.id = id },
            )
        }
    }

    /** Receives the bytes of a pending upload, verifies type, size and checksum, scans it and makes it READY. */
    fun receive(fileId: UUID, body: InputStream): FileObject {
        val user = TaallamContext.require().requireUser()
        val file = tx.newTransaction { repo.findById(fileId).orElse(null) }
        if (file == null || file.ownerUserId != user) throw NotFoundException("File", fileId)
        if (file.status != FileStatus.PENDING_UPLOAD) throw ConflictException("upload-closed", "Content was already uploaded")
        if (clock.instant().isAfter(file.uploadExpiresAt)) throw DomainException("upload-expired", "The upload ticket expired; request a new one")

        val buffered = body.buffered(64 * 1024)
        buffered.mark(HEAD_BYTES + 1)
        val head = buffered.readNBytes(HEAD_BYTES)
        buffered.reset()
        ContentSniffer.check(file.mime, head)?.let { return reject(file, it) }

        val digest = MessageDigest.getInstance("SHA-256")
        val written = try {
            storage.put(file.storageKey, DigestInputStream(buffered, digest), file.declaredSize)
        } catch (_: TooLargeException) {
            return reject(file, "content is larger than declared")
        }
        val sha = HexFormat.of().formatHex(digest.digest())
        if (file.sha256 != null && file.sha256 != sha) return reject(file, "checksum mismatch")

        update(fileId) { it.status = FileStatus.SCANNING; it.size = written; it.sha256 = sha }
        val result = scanner?.let { s -> storage.get(file.storageKey).use { s.scan(it) } } ?: ScanResult.Clean
        return when (result) {
            ScanResult.Clean -> update(fileId) { it.status = FileStatus.READY }
            is ScanResult.Infected -> {
                log.warn("Rejected file {}: malware signature {}", fileId, result.signature)
                reject(file, "malware detected")
            }
        }
    }

    private fun reject(file: FileObject, reason: String): Nothing {
        storage.delete(file.storageKey)
        update(file.id) { it.status = FileStatus.REJECTED; it.rejectReason = reason }
        throw DomainException("file-rejected", "The file was rejected: $reason")
    }

    private fun update(id: UUID, change: (FileObject) -> Unit): FileObject = tx.newTransaction {
        repo.findById(id).orElseThrow { NotFoundException("File", id) }.also(change).let(repo::save)
    }

    /** Metadata plus a short-lived signed download link, when the caller may read the file. */
    fun describe(fileId: UUID, baseUrl: String): Pair<FileObject, SignedLink?> {
        val file = tx.newTransaction { repo.findById(fileId).orElse(null) } ?: throw NotFoundException("File", fileId)
        if (!canRead(file)) throw NotFoundException("File", fileId)
        val link = if (file.status == FileStatus.READY) sign(file, baseUrl) else null
        return file to link
    }

    private fun canRead(file: FileObject): Boolean {
        val ctx = TaallamContext.require()
        if (file.ownerUserId != null && file.ownerUserId == ctx.userId) return true
        if (PermissionMatcher.anyMatches(ctx.permissions, "common:file:view-any")) return true
        return resolvers().any { it.canRead(file.id) == true }
    }

    data class SignedLink(val url: String, val expiresAt: java.time.Instant)

    private fun sign(file: FileObject, baseUrl: String): SignedLink {
        val exp = clock.instant().plus(LINK_TTL).epochSecond
        val tenant = TaallamContext.require().requireTenant()
        val sig = mac("${file.id}|$tenant|$exp")
        return SignedLink("$baseUrl/api/v1/files/${file.id}/content?t=$tenant&exp=$exp&sig=$sig", java.time.Instant.ofEpochSecond(exp))
    }

    /** Streams a file for a signed link; the signature, not a bearer token, authorizes it (links are used by img tags and downloads). */
    fun openSigned(fileId: UUID, tenantId: UUID, exp: Long, sig: String): Pair<FileObject, InputStream> {
        val expected = mac("$fileId|$tenantId|$exp")
        if (!MessageDigest.isEqual(expected.toByteArray(), sig.toByteArray()) || clock.instant().epochSecond > exp) {
            throw NotFoundException("File", fileId)
        }
        val file = tx.asSystem(tenantId) { repo.findById(fileId).orElse(null) }
        if (file == null || file.status != FileStatus.READY) throw NotFoundException("File", fileId)
        return file to storage.get(file.storageKey)
    }

    private fun mac(data: String): String {
        val m = Mac.getInstance("HmacSHA256").apply { init(SecretKeySpec(signingKey, "HmacSHA256")) }
        return java.util.Base64.getUrlEncoder().withoutPadding().encodeToString(m.doFinal(data.toByteArray(Charsets.UTF_8)))
    }

    override fun info(fileId: UUID): StoredFile = (tx.newTransaction { repo.findById(fileId).orElse(null) } ?: throw NotFoundException("File", fileId)).toStored()

    override fun open(fileId: UUID): InputStream {
        val file = tx.newTransaction { repo.findById(fileId).orElse(null) } ?: throw NotFoundException("File", fileId)
        if (file.status != FileStatus.READY) throw DomainException("file-not-ready", "File $fileId is not ready")
        return storage.get(file.storageKey)
    }

    override fun store(fileName: String, mime: String, purpose: FilePurpose, content: ByteArray): StoredFile {
        val ctx = TaallamContext.require()
        val now = clock.instant()
        val id = app.taallam.kernel.Ids.newId()
        val date = now.atOffset(ZoneOffset.UTC)
        val key = "tenants/${ctx.requireTenant()}/${purpose.name.lowercase()}/${date.year}/${"%02d".format(date.monthValue)}/$id"
        val sha = HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(content))
        storage.put(key, ByteArrayInputStream(content), content.size.toLong())
        return tx.newTransaction {
            repo.save(
                FileObject(ctx.userId, purpose, sanitize(fileName), mime, content.size.toLong(), sha, key, now).also {
                    it.id = id
                    it.size = content.size.toLong()
                    it.status = FileStatus.READY
                },
            )
        }.toStored()
    }

    override fun signedUrl(fileId: UUID): String? = signedLink(fileId)?.url

    override fun signedLink(fileId: UUID): app.taallam.files.SignedFileLink? {
        val file = tx.newTransaction { repo.findById(fileId).orElse(null) } ?: return null
        if (file.status != FileStatus.READY) return null
        val base = runCatching { org.springframework.web.servlet.support.ServletUriComponentsBuilder.fromCurrentContextPath().build().toUriString() }.getOrDefault("")
        return sign(file, base).let { app.taallam.files.SignedFileLink(it.url, it.expiresAt) }
    }

    override fun infos(fileIds: Collection<UUID>): Map<UUID, StoredFile> =
        if (fileIds.isEmpty()) emptyMap() else tx.newTransaction { repo.findAllById(fileIds.toSet()) }.associate { it.id to it.toStored() }

    override fun requireOwnReadyFile(fileId: UUID, purpose: FilePurpose?): StoredFile {
        val user = TaallamContext.require().userId
        val file = tx.newTransaction { repo.findById(fileId).orElse(null) }
        if (file == null || file.ownerUserId != user) throw NotFoundException("File", fileId)
        if (file.status != FileStatus.READY) throw DomainException("file-not-ready", "File $fileId is not ready")
        if (purpose != null && file.purpose != purpose) throw DomainException("file-purpose-mismatch", "File $fileId was not uploaded for $purpose")
        return file.toStored()
    }

    companion object {
        const val MAX_SIZE = 104_857_600L
        const val HEAD_BYTES = 512
        val UPLOAD_TTL: Duration = Duration.ofMinutes(15)
        val LINK_TTL: Duration = Duration.ofMinutes(5)

        private val images = setOf("image/png", "image/jpeg", "image/webp")
        private val office = setOf(
            "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            "application/vnd.openxmlformats-officedocument.presentationml.presentation",
        )

        fun acceptedTypes(purpose: FilePurpose): Set<String> = when (purpose) {
            FilePurpose.IMPORT -> setOf("application/vnd.openxmlformats-officedocument.spreadsheetml.sheet", "text/csv", "application/vnd.openxmlformats-officedocument.wordprocessingml.document")
            FilePurpose.AVATAR, FilePurpose.NURSERY_PHOTO -> images
            FilePurpose.DOCUMENT, FilePurpose.RECEIPT_ATTACHMENT, FilePurpose.SCAN -> images + "application/pdf"
            FilePurpose.CONTENT, FilePurpose.SUBMISSION, FilePurpose.CHAT -> ContentSniffer.allowed - "application/zip"
            FilePurpose.GENERATED -> images + office + "application/pdf" + "text/csv"
        }

        /** Keeps the display name safe for Content-Disposition: no path parts or control characters. */
        fun sanitize(name: String): String =
            name.substringAfterLast('/').substringAfterLast('\\').filterNot { it.isISOControl() || it == '"' }.trim().ifEmpty { "file" }.take(255)
    }
}
