package app.taallam.platform.persistence

import app.taallam.kernel.Ids
import app.taallam.platform.context.TaallamContext
import org.hibernate.context.spi.CurrentTenantIdentifierResolver
import java.util.UUID

/** Supplies the current tenant to Hibernate's @TenantId filter. Missing tenant → NIL UUID → no rows. */
class TenantResolver : CurrentTenantIdentifierResolver<UUID> {
    override fun resolveCurrentTenantIdentifier(): UUID = TaallamContext.tenantIdOrNull() ?: Ids.NIL

    override fun validateExistingCurrentSessions(): Boolean = false
}
