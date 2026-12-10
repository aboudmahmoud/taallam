package app.taallam.platform.persistence

import app.taallam.kernel.Ids
import app.taallam.platform.context.TaallamContext
import jakarta.persistence.Column
import jakarta.persistence.Id
import jakarta.persistence.MappedSuperclass
import jakarta.persistence.PrePersist
import jakarta.persistence.PreUpdate
import jakarta.persistence.Version
import org.hibernate.annotations.TenantId
import java.time.Instant
import java.util.UUID

/** Common columns of every aggregate (docs/03-domain-model.md §1), without tenant. */
@MappedSuperclass
abstract class AuditedEntity(
    @Id
    @Column(name = "id", nullable = false, updatable = false)
    var id: UUID = Ids.newId(),
) {
    @Version
    @Column(name = "version", nullable = false)
    var version: Long = 0

    @Column(name = "created_at", nullable = false, updatable = false)
    var createdAt: Instant = Instant.now()

    @Column(name = "created_by", updatable = false)
    var createdBy: UUID? = null

    @Column(name = "updated_at", nullable = false)
    var updatedAt: Instant = Instant.now()

    @Column(name = "updated_by")
    var updatedBy: UUID? = null

    @Column(name = "deleted_at")
    var deletedAt: Instant? = null

    val isDeleted: Boolean get() = deletedAt != null

    fun softDelete() {
        deletedAt = Instant.now()
    }

    @PrePersist
    fun onCreate() {
        val now = Instant.now()
        createdAt = now
        updatedAt = now
        createdBy = createdBy ?: TaallamContext.current()?.userId
        updatedBy = createdBy
    }

    @PreUpdate
    fun onUpdate() {
        updatedAt = Instant.now()
        updatedBy = TaallamContext.current()?.userId
    }

    override fun equals(other: Any?): Boolean = other is AuditedEntity && other.javaClass == javaClass && other.id == id

    override fun hashCode(): Int = id.hashCode()
}

/** Tenant-scoped aggregate. Hibernate sets and filters [tenantId] from the current tenant; RLS enforces it again. */
@MappedSuperclass
abstract class TenantEntity(id: UUID = Ids.newId()) : AuditedEntity(id) {
    @TenantId
    @Column(name = "tenant_id", nullable = false, updatable = false)
    var tenantId: UUID? = null
}
