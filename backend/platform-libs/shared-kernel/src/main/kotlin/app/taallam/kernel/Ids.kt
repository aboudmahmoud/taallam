package app.taallam.kernel

import com.github.f4b6a3.uuid.UuidCreator
import java.util.UUID

/** UUIDv7 identifiers (ADR-0011): time-ordered, safe to generate offline. */
object Ids {
    fun newId(): UUID = UuidCreator.getTimeOrderedEpoch()

    val NIL: UUID = UUID(0L, 0L)

    fun parse(value: String): UUID = UUID.fromString(value)
}
