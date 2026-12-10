package app.taallam.platform.audit

import java.util.UUID

/** Records sensitive actions (M35). Implemented by the audit module; append-only. */
interface AuditTrail {
    fun record(action: String, entityType: String, entityId: UUID?, before: Map<String, Any?>? = null, after: Map<String, Any?>? = null)
}
