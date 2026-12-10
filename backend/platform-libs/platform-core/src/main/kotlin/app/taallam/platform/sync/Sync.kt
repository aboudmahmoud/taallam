package app.taallam.platform.sync

import app.taallam.kernel.DomainException
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.AccessDeniedProblem
import app.taallam.platform.security.PermissionMatcher
import org.springframework.dao.DataIntegrityViolationException
import org.springframework.dao.OptimisticLockingFailureException
import org.springframework.jdbc.core.JdbcTemplate
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.nio.charset.StandardCharsets
import java.time.Instant
import java.util.Base64
import java.util.UUID

/** One page of changes for a collection (contract schema SyncPage). */
data class SyncPage(val items: List<Any>, val tombstones: List<UUID>, val nextCursor: String, val hasMore: Boolean)

/** A collection devices pull for offline use (ADR-0006 §6.1). Each implementation applies the caller's data scope. */
interface SyncCollection {
    val name: String

    /** Permission required to pull, or null when any signed-in user may (the collection then filters to the caller's own data). */
    val permission: String?

    fun pull(since: String?, limit: Int): SyncPage
}

/** An offline write (contract schema SyncOp). */
data class SyncOpCommand(val opId: UUID, val type: String, val payload: JsonNode, val baseVersion: Long?, val createdAt: Instant)

sealed interface SyncOutcome {
    data class Applied(val result: Any?) : SyncOutcome
    data class Conflict(val serverVersion: Any?) : SyncOutcome
}

/** Applies one op type. Throw DomainException (or a subclass) to reject the op with that problem code. */
interface SyncOpHandler {
    val type: String
    val permission: String
    fun apply(op: SyncOpCommand): SyncOutcome
}

data class SyncProblem(val status: Int, val code: String, val detail: String?)

data class SyncOpResult(val opId: UUID, val status: String, val result: Any? = null, val problem: SyncProblem? = null, val serverVersion: Any? = null)

/** Cursor helper: an opaque, URL-safe wrapper around a change sequence number. */
object SyncCursor {
    fun encode(seq: Long): String = Base64.getUrlEncoder().withoutPadding().encodeToString("s:$seq".toByteArray(StandardCharsets.UTF_8))

    fun decode(cursor: String?): Long {
        if (cursor.isNullOrBlank()) return 0
        val text = runCatching { String(Base64.getUrlDecoder().decode(cursor), StandardCharsets.UTF_8) }.getOrNull()
        return text?.takeIf { it.startsWith("s:") }?.substring(2)?.toLongOrNull() ?: throw DomainException("invalid-cursor", "The sync cursor is not valid")
    }
}

/**
 * Runs pulls and op batches. Each op runs in its own transaction, is authorized with its handler's permission and is
 * recorded per (tenant, user, op id): a replay returns DUPLICATE with the first outcome, whatever happened since.
 */
class SyncService(
    collections: List<SyncCollection>,
    handlers: List<SyncOpHandler>,
    private val jdbc: JdbcTemplate,
    private val tx: TenantTransactions,
    private val json: JsonMapper,
) {
    private val collections = collections.associateBy { it.name }
    private val handlers = handlers.associateBy { it.type }

    fun pull(collection: String, since: String?, limit: Int): SyncPage {
        val c = collections[collection] ?: throw DomainException("unsupported-collection", "Collection $collection is not available for sync yet")
        c.permission?.let { require(it) }
        return c.pull(since, limit.coerceIn(1, 500))
    }

    fun push(ops: List<SyncOpCommand>): List<SyncOpResult> {
        if (ops.size > 100) throw DomainException("too-many-ops", "Send at most 100 operations per batch")
        val ctx = TaallamContext.require()
        val tenant = ctx.requireTenant()
        val user = ctx.requireUser()
        return ops.map { op -> previous(tenant, user, op.opId) ?: run(tenant, user, op).also { record(tenant, user, op, it) } }
    }

    private fun run(tenant: UUID, user: UUID, op: SyncOpCommand): SyncOpResult {
        val handler = handlers[op.type] ?: return rejected(op, 422, "unsupported-op", "Operation ${op.type} is not supported")
        if (!PermissionMatcher.anyMatches(TaallamContext.require().permissions, handler.permission)) {
            return rejected(op, 403, "forbidden", "Missing permission ${handler.permission}")
        }
        return try {
            when (val outcome = tx.newTransaction { handler.apply(op) }) {
                is SyncOutcome.Applied -> SyncOpResult(op.opId, "APPLIED", result = outcome.result)
                is SyncOutcome.Conflict -> SyncOpResult(op.opId, "CONFLICT", serverVersion = outcome.serverVersion)
            }
        } catch (e: app.taallam.kernel.NotFoundException) {
            rejected(op, 404, "not-found", e.message)
        } catch (e: app.taallam.kernel.ConflictException) {
            rejected(op, 409, e.code, e.message)
        } catch (e: DomainException) {
            rejected(op, 422, e.code, e.message)
        } catch (e: AccessDeniedProblem) {
            rejected(op, 403, "forbidden", e.message)
        } catch (e: OptimisticLockingFailureException) {
            rejected(op, 412, "stale-version", "The record was changed by someone else")
        } catch (e: DataIntegrityViolationException) {
            rejected(op, 409, "integrity-violation", "The change conflicts with existing data")
        } catch (e: IllegalArgumentException) {
            rejected(op, 400, "invalid-request", e.message)
        } catch (e: tools.jackson.core.JacksonException) {
            rejected(op, 400, "malformed-payload", "The operation payload is malformed")
        }
    }

    private fun rejected(op: SyncOpCommand, status: Int, code: String, detail: String?) =
        SyncOpResult(op.opId, "REJECTED", problem = SyncProblem(status, code, detail))

    private fun previous(tenant: UUID, user: UUID, opId: UUID): SyncOpResult? = tx.newTransaction {
        jdbc.query(
            "select status, result::text as result from platform.sync_op where tenant_id = ? and user_id = ? and op_id = ?",
            { rs, _ -> rs.getString("result") }, tenant, user, opId,
        ).firstOrNull()
    }?.let { stored -> json.readValue(stored, SyncOpResult::class.java).copy(status = "DUPLICATE") }

    private fun record(tenant: UUID, user: UUID, op: SyncOpCommand, result: SyncOpResult) = tx.newTransaction {
        jdbc.update(
            "insert into platform.sync_op(tenant_id, user_id, op_id, op_type, status, result) values (?, ?, ?, ?, ?, ?::jsonb) on conflict do nothing",
            tenant, user, op.opId, op.type, result.status, json.writeValueAsString(result),
        )
    }

    private fun require(permission: String) {
        if (!PermissionMatcher.anyMatches(TaallamContext.require().permissions, permission)) throw AccessDeniedProblem(permission)
    }
}
