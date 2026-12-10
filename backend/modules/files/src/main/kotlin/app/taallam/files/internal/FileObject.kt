package app.taallam.files.internal

import app.taallam.files.FilePurpose
import app.taallam.files.FileStatus
import app.taallam.files.StoredFile
import app.taallam.platform.persistence.TenantEntity
import jakarta.persistence.Column
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.springframework.data.jpa.repository.JpaRepository
import java.time.Instant
import java.util.UUID

@Entity
@Table(name = "file_object", schema = "files")
class FileObject(
    @Column(name = "owner_user_id", updatable = false)
    val ownerUserId: UUID?,

    @Enumerated(EnumType.STRING)
    @Column(nullable = false, updatable = false)
    val purpose: FilePurpose,

    @Column(name = "file_name", nullable = false)
    val fileName: String,

    @Column(nullable = false)
    val mime: String,

    @Column(name = "declared_size", nullable = false)
    val declaredSize: Long,

    @Column(name = "sha256")
    var sha256: String?,

    @Column(name = "storage_key", nullable = false, updatable = false)
    val storageKey: String,

    @Column(name = "upload_expires_at", nullable = false)
    val uploadExpiresAt: Instant,
) : TenantEntity() {
    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    var status: FileStatus = FileStatus.PENDING_UPLOAD

    @Column(name = "size")
    var size: Long? = null

    @Column(name = "reject_reason")
    var rejectReason: String? = null

    fun toStored() = StoredFile(id, fileName, mime, size, status, purpose, ownerUserId, sha256)
}

interface FileObjectRepository : JpaRepository<FileObject, UUID>
