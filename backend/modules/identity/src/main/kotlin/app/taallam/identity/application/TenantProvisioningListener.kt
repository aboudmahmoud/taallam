package app.taallam.identity.application

import app.taallam.identity.EnsureUser
import app.taallam.identity.domain.PersonType
import app.taallam.identity.domain.ScopeType
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxMessage
import org.springframework.context.event.EventListener
import app.taallam.platform.persistence.TenantTransactions
import tools.jackson.databind.json.JsonMapper

/** On `tenancy.tenant-provisioned`: seeds system roles and creates the owner account (invited, logs in by OTP). */
open class TenantProvisioningListener(
    private val identity: IdentityService,
    private val consumed: ConsumedEvents,
    private val json: JsonMapper,
    private val tx: TenantTransactions,
) {
    @EventListener(condition = "#message.eventType == 'tenancy.tenant-provisioned'")
    open fun on(message: OutboxMessage) {
        val payload = json.readTree(message.payload)
        tx.asSystem(message.tenantId) {
            if (!consumed.markFirstDelivery("identity.provisioning", message.eventId)) return@asSystem
            identity.seedSystemRoles()
            val ownerId = identity.ensureUser(
                EnsureUser(
                    displayName = payload.get("ownerName").asString(),
                    phone = payload.get("ownerPhone").asString(),
                    email = payload.get("ownerEmail")?.takeIf { !it.isNull }?.asString(),
                    personType = PersonType.STAFF,
                ),
            )
            identity.grantSystemRole(ownerId, "owner", ScopeType.TENANT, null)
        }
    }
}
