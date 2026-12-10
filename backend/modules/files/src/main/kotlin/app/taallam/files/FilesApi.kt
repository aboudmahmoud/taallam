package app.taallam.files

import java.io.InputStream
import java.util.UUID

enum class FilePurpose { DOCUMENT, CONTENT, SUBMISSION, CHAT, AVATAR, IMPORT, SCAN, RECEIPT_ATTACHMENT, NURSERY_PHOTO, GENERATED }

enum class FileStatus { PENDING_UPLOAD, SCANNING, READY, REJECTED }

data class StoredFile(
    val id: UUID,
    val fileName: String,
    val mime: String,
    val size: Long?,
    val status: FileStatus,
    val purpose: FilePurpose,
    val ownerUserId: UUID?,
    val sha256: String? = null,
)

/** A signed download link and the moment it stops working. */
data class SignedFileLink(val url: String, val expiresAt: java.time.Instant)

/** Public interface of the files module. All calls run in the current tenant. */
interface FilesApi {
    fun info(fileId: UUID): StoredFile

    /** Opens the decrypted content of a READY file. The caller closes the stream. */
    fun open(fileId: UUID): InputStream

    /** Stores server-generated content (exports, templates, cards) as a READY file owned by the current user. */
    fun store(fileName: String, mime: String, purpose: FilePurpose, content: ByteArray): StoredFile

    /**
     * A short-lived signed download link for a READY file, or null. The calling module must already have decided that
     * the caller may see the file (e.g. a photo of a student in the caller's scope).
     */
    fun signedUrl(fileId: UUID): String?

    /** As [signedUrl], with the link's expiry (offline packages tell the device how long it has to download). */
    fun signedLink(fileId: UUID): SignedFileLink?

    /** Metadata of several files; unknown ids are skipped. */
    fun infos(fileIds: Collection<UUID>): Map<UUID, StoredFile>

    /** Throws unless the file exists, is READY and was uploaded by the current user (for attaching uploads to records). */
    fun requireOwnReadyFile(fileId: UUID, purpose: FilePurpose? = null): StoredFile
}

/**
 * Lets the module that owns a record decide who may download a file attached to it
 * ("authorization is resolved against the owning entity"). Return true to grant, null when the file is not yours.
 */
fun interface FileAccessResolver {
    fun canRead(fileId: UUID): Boolean?
}
