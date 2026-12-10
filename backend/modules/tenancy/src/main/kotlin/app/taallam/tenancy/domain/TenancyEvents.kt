package app.taallam.tenancy.domain

import app.taallam.kernel.DomainEvent
import app.taallam.kernel.Ids
import java.time.Instant
import java.util.UUID

data class TenantProvisioned(
    override val tenantId: UUID,
    val code: String,
    val institutionType: InstitutionType,
    val ownerName: String,
    val ownerPhone: String,
    val ownerEmail: String?,
    val firstBranchId: UUID,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "Tenant"
    override val aggregateId = tenantId
    override val eventType = "tenancy.tenant-provisioned"
}
