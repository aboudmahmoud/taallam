package app.taallam.platform.persistence

import app.taallam.platform.context.RequestContext
import app.taallam.platform.context.TaallamContext
import org.springframework.stereotype.Component
import org.springframework.transaction.PlatformTransactionManager
import org.springframework.transaction.TransactionDefinition
import org.springframework.transaction.support.TransactionTemplate
import java.util.UUID

/**
 * Runs work in a tenant inside a NEW transaction. Hibernate binds the tenant when a session opens (at transaction
 * start), so switching tenant inside an already running transaction is not allowed: always switch with this helper.
 */
@Component
class TenantTransactions(txm: PlatformTransactionManager) {
    private val requiresNew = TransactionTemplate(txm).apply { propagationBehavior = TransactionDefinition.PROPAGATION_REQUIRES_NEW }

    /** As a system actor with all permissions (jobs, event consumers, provisioning). */
    fun <T> asSystem(tenantId: UUID, userId: UUID? = null, block: () -> T): T =
        TaallamContext.runAsTenant(tenantId, userId) { execute(block) }

    /** With an explicit context (e.g. an anonymous caller in a known tenant). */
    fun <T> inContext(ctx: RequestContext, block: () -> T): T = TaallamContext.runWith(ctx) { execute(block) }

    /** In the current context, in a new transaction. */
    fun <T> newTransaction(block: () -> T): T = execute(block)

    @Suppress("UNCHECKED_CAST")
    private fun <T> execute(block: () -> T): T = requiresNew.execute { block() } as T
}
