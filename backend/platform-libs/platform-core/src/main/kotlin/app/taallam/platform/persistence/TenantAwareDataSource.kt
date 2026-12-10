package app.taallam.platform.persistence

import app.taallam.platform.context.TaallamContext
import org.springframework.jdbc.datasource.DelegatingDataSource
import java.lang.reflect.InvocationHandler
import java.lang.reflect.InvocationTargetException
import java.lang.reflect.Method
import java.lang.reflect.Proxy
import java.sql.Connection
import javax.sql.DataSource

/**
 * Keeps the PostgreSQL session variable `app.tenant_id` equal to the current tenant, so row-level security policies
 * see it (ADR-0002). The variable is applied lazily before each statement whenever the tenant in [TaallamContext]
 * differs from the one last applied on this connection. This covers pooled connections and code that switches tenant
 * inside one transaction (e.g. provisioning). With no tenant the variable is empty and RLS returns no rows.
 */
class TenantAwareDataSource(target: DataSource) : DelegatingDataSource(target) {

    override fun getConnection(): Connection = wrap(super.getConnection())

    override fun getConnection(username: String, password: String): Connection = wrap(super.getConnection(username, password))

    private fun wrap(connection: Connection): Connection =
        Proxy.newProxyInstance(Connection::class.java.classLoader, arrayOf(Connection::class.java), TenantHandler(connection)) as Connection

    private class TenantHandler(private val target: Connection) : InvocationHandler {
        private var applied: String? = null

        override fun invoke(proxy: Any, method: Method, args: Array<out Any?>?): Any? {
            when (method.name) {
                "prepareStatement", "createStatement", "prepareCall" -> ensureTenant()
                "unwrap" -> if (args?.get(0) == Connection::class.java) return target
                "isWrapperFor" -> if (args?.get(0) == Connection::class.java) return true
                "equals" -> return proxy === args?.get(0)
                "hashCode" -> return System.identityHashCode(proxy)
            }
            return try {
                if (args == null) method.invoke(target) else method.invoke(target, *args)
            } catch (e: InvocationTargetException) {
                throw e.targetException
            }
        }

        private fun ensureTenant() {
            val tenant = TaallamContext.tenantIdOrNull()?.toString() ?: ""
            if (tenant == applied) return
            target.prepareStatement("select set_config('app.tenant_id', ?, false)").use { st ->
                st.setString(1, tenant)
                st.execute()
            }
            applied = tenant
        }
    }
}
