package app.taallam

import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.IntegrationTest
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate

class OutboxAndAuditIT : IntegrationTest() {
    @Autowired lateinit var jdbc: JdbcTemplate
    @Autowired lateinit var tx: TenantTransactions

    @Test
    fun `provisioning event is delivered once even when relayed twice`() {
        val t = provision("obx-alpha", "+201000000301")
        // Simulate a crash after delivery but before marking: re-deliver everything for this tenant.
        jdbc.update("update platform.outbox_event set published_at = null where tenant_id = ?", t)
        while (relay.relayOnce() > 0) { /* drain */ }
        val owners = tx.asSystem(t) { jdbc.queryForObject("select count(*) from identity.user_account", Long::class.java) }
        assertThat(owners).isEqualTo(1)
        val roles = tx.asSystem(t) { jdbc.queryForObject("select count(*) from identity.role where system", Long::class.java) }
        assertThat(roles).isEqualTo(9)
    }

    @Test
    fun `logins are audited and the audit log is append only`() {
        val t = provision("obx-beta", "+201000000302")
        val (token, _) = loginOtp("obx-beta", "+201000000302")
        val res = call("GET", "/api/v1/audit-events?action=auth.login", token = token)
        assertThat(res.status).isEqualTo(200)
        assertThat(res.body!!.get("items").size()).isGreaterThanOrEqualTo(1)

        assertThatThrownBy { tx.asSystem(t) { jdbc.update("update audit.audit_event set action = 'tampered'") } }
            .rootCause().hasMessageContaining("permission denied")
        assertThatThrownBy { tx.asSystem(t) { jdbc.update("delete from audit.audit_event") } }
            .rootCause().hasMessageContaining("permission denied")
    }
}
