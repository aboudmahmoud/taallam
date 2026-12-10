package app.taallam

import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.IntegrationTest
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import java.util.UUID

class TenantIsolationIT : IntegrationTest() {
    @Autowired lateinit var jdbc: JdbcTemplate
    @Autowired lateinit var tx: TenantTransactions

    @Test
    fun `application role cannot bypass row level security`() {
        val row = jdbc.queryForMap("select rolsuper, rolbypassrls from pg_roles where rolname = current_user")
        assertThat(row["rolsuper"]).isEqualTo(false)
        assertThat(row["rolbypassrls"]).isEqualTo(false)
    }

    @Test
    fun `each tenant sees only its own rows and no tenant sees nothing`() {
        val a = provision("iso-alpha", "+201000000101")
        val b = provision("iso-beta", "+201000000102")

        val seenByA = tx.asSystem(a) { jdbc.queryForList("select distinct tenant_id from identity.user_account", UUID::class.java) }
        val seenByB = tx.asSystem(b) { jdbc.queryForList("select distinct tenant_id from identity.user_account", UUID::class.java) }
        assertThat(seenByA).containsExactly(a)
        assertThat(seenByB).containsExactly(b)

        TaallamContext.clear()
        assertThat(jdbc.queryForObject("select count(*) from identity.user_account", Long::class.java)).isZero()
        assertThat(jdbc.queryForObject("select count(*) from tenancy.branch", Long::class.java)).isZero()
    }

    @Test
    fun `writing a row for another tenant is rejected by the policy`() {
        val a = provision("iso-gamma", "+201000000103")
        val b = provision("iso-delta", "+201000000104")
        assertThatThrownBy {
            tx.asSystem(a) {
                jdbc.update(
                    "insert into tenancy.branch(id, tenant_id, code, name, version, created_at, updated_at) values (?, ?, 'x', '{\"ar\":\"x\"}'::jsonb, 0, now(), now())",
                    UUID.randomUUID(), b,
                )
            }
        }.rootCause().hasMessageContaining("row-level security")
    }

    @Test
    fun `api lists only users of the caller's tenant`() {
        provision("iso-eps", "+201000000105")
        provision("iso-zeta", "+201000000106")
        val (token, _) = loginOtp("iso-eps", "+201000000105")
        val res = call("GET", "/api/v1/users", token = token)
        assertThat(res.status).isEqualTo(200)
        val phones: List<String> = res.body!!.get("items").values().map { it.get("phone").asString() }
        assertThat(phones).containsExactly("+201000000105")
    }
}
