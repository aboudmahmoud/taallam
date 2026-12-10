package app.taallam.kernel

import java.time.Instant
import java.util.UUID

/** Base type of every domain event. Events are immutable facts published through the outbox (ADR-0003). */
interface DomainEvent {
    val eventId: UUID
    val tenantId: UUID
    val occurredAt: Instant
    val aggregateType: String
    val aggregateId: UUID

    /** Stable name used for routing, e.g. "people.student-enrolled". */
    val eventType: String
}

/**
 * Thrown when a domain invariant is violated. Mapped to 422 with [code] as the problem code; [properties] are added to
 * the problem document (e.g. the list of scheduling conflicts).
 */
open class DomainException(val code: String, message: String, val properties: Map<String, Any?> = emptyMap()) : RuntimeException(message)

/** Thrown when an entity is missing or outside the caller's scope. Mapped to 404. */
class NotFoundException(entity: String, id: Any) : DomainException("not-found", "$entity $id not found")

/** Thrown when a state transition conflicts with current state. Mapped to 409. */
/** The caller may use the feature but this particular action is not allowed (403 with [code]), such as a chat policy rule. */
class ForbiddenException(code: String, message: String, properties: Map<String, Any?> = emptyMap()) : DomainException(code, message, properties)

class ConflictException(code: String, message: String, properties: Map<String, Any?> = emptyMap()) : DomainException(code, message, properties)

/** Authentication failed (bad credentials, expired grant). Mapped to 401; messages never reveal whether an account exists. */
open class UnauthenticatedException(code: String, message: String) : DomainException(code, message)
