package app.taallam

import app.taallam.testsupport.IntegrationTest
import app.taallam.platform.persistence.TenantTransactions
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate

/** ADR-0025: a student or parent signs in by phone, and the institution is found for them. */
class PhoneSignInIT : IntegrationTest() {
    @Autowired lateinit var jdbc: JdbcTemplate
    @Autowired lateinit var tx: TenantTransactions

    private fun ask(phone: String) = call("POST", "/api/v1/auth/phone/request", mapOf("phone" to phone))
    private fun accounts(challenge: String, code: String, audience: String? = null) =
        call("POST", "/api/v1/auth/phone/accounts", mapOf("challengeId" to challenge, "code" to code, "audience" to audience))
    private fun open(challenge: String, code: String, tenant: String, user: String, audience: String? = null) =
        call("POST", "/api/v1/auth/token", mapOf("grantType" to "phone", "tenantCode" to tenant, "challengeId" to challenge, "code" to code, "userId" to user, "audience" to audience))

    private fun role(token: String, key: String) = call("GET", "/api/v1/roles", token = token).body!!.values().first { it.get("key").asString() == key }.get("id").asString()

    private fun user(token: String, name: String, phone: String, vararg roles: String): String = call(
        "POST", "/api/v1/users",
        mapOf("displayName" to name, "phone" to phone, "roles" to roles.map { mapOf("roleId" to role(token, it), "scopeType" to if (it == "parent") "CHILDREN" else "TENANT") }), token = token,
    ).also { assertThat(it.status).describedAs(it.raw).isEqualTo(201) }.body!!.get("id").asString()

    @Test
    fun `a proven phone lists its accounts over every institution and opens one in the role of the app`() {
        val phone = "+201000000811"
        provision("phone-a", "+201000000801")
        provision("phone-b", "+201000000802")
        val a = loginOtp("phone-a", "+201000000801").first
        val b = loginOtp("phone-b", "+201000000802").first
        val teacherAndParent = user(a, "Mona", phone, "teacher", "parent")
        val parent = user(b, "Mona B", phone, "parent")
        user(b, "Someone else", "+201000000812", "parent")

        val asked = ask(phone)
        assertThat(asked.status).isEqualTo(202)
        assertThat(asked.raw).doesNotContain(otp.codes.getValue(phone))
        val challenge = asked.body!!.get("challengeId").asString()
        val code = otp.codes.getValue(phone)

        val found = accounts(challenge, code, "PARENT").body!!.get("accounts").values()
        assertThat(found.map { it.get("tenantCode").asString() to it.get("userId").asString() }).containsExactlyInAnyOrder("phone-a" to teacherAndParent, "phone-b" to parent)
        assertThat(found.map { it.get("roleKey").asString() }).containsOnly("parent")
        assertThat(accounts(challenge, code, "STUDENT").body!!.get("accounts").size()).isZero()

        val session = open(challenge, code, "phone-a", teacherAndParent, "PARENT")
        assertThat(session.status).describedAs(session.raw).isEqualTo(200)
        val me = call("GET", "/api/v1/auth/me", token = session.body!!.get("accessToken").asString()).body!!
        assertThat(me.get("activeContext").get("roleKey").asString()).isEqualTo("parent")
        assertThat(me.get("tenant").get("tenantCode").asString()).isEqualTo("phone-a")
        // The code opens one account, once.
        assertThat(open(challenge, code, "phone-b", parent, "PARENT").status).isEqualTo(401)
    }

    @Test
    fun `an unknown number is answered like a known one and wrong guesses run out`() {
        val phone = "+201000000821"
        provision("phone-c", phone)
        val unknown = ask("+201000000829")
        assertThat(unknown.status).isEqualTo(202)
        assertThat(otp.codes).doesNotContainKey("+201000000829")
        assertThat(unknown.body!!.propertyNames()).isEqualTo(ask(phone).body!!.propertyNames())

        val challenge = ask(phone).body!!.get("challengeId").asString()
        val code = otp.codes.getValue(phone)
        // A phone's own code does not open another person's account.
        val owner = accounts(challenge, code).body!!.get("accounts").get(0).get("userId").asString()
        provision("phone-d", "+201000000822")
        assertThat(open(challenge, code, "phone-d", owner).status).isEqualTo(401)

        val next = ask(phone).body!!.get("challengeId").asString()
        val right = otp.codes.getValue(phone)
        val wrong = if (right == "111111") "222222" else "111111"
        repeat(5) { assertThat(accounts(next, wrong).status).isEqualTo(401) }
        assertThat(accounts(next, right).status).isEqualTo(401)
        repeat(2) { ask(phone) }
        assertThat(ask(phone).raw).contains("rate-limited")
    }

    @Test
    fun `the directory follows the accounts and shows no other number`() {
        val tenant = provision("phone-e", "+201000000831")
        fun rows(phone: String): Int = tx.inContext(app.taallam.platform.context.RequestContext(tenantId = null)) {
            jdbc.queryForObject("select set_config('app.phone_lookup', identity.phone_hash(?), true)", String::class.java, phone)
            jdbc.queryForObject("select count(*) from identity.phone_directory", Int::class.java)!!
        }
        assertThat(rows("+201000000831")).isEqualTo(1)
        assertThat(rows("+201000000839")).isZero()
        tx.asSystem(tenant) { jdbc.update("update identity.user_account set phone_e164 = '+201000000839'") }
        assertThat(rows("+201000000831")).isZero()
        assertThat(rows("+201000000839")).isEqualTo(1)
        tx.asSystem(tenant) { jdbc.update("update identity.user_account set deleted_at = now()") }
        assertThat(rows("+201000000839")).isZero()
    }
}
