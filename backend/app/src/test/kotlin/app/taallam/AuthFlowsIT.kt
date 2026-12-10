package app.taallam

import app.taallam.testsupport.IntegrationTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test

class AuthFlowsIT : IntegrationTest() {

    @Test
    fun `owner logs in by otp and sees profile with all permissions`() {
        provision("auth-alpha", "+201000000201")
        val (token, _) = loginOtp("auth-alpha", "+201000000201")
        val me = call("GET", "/api/v1/auth/me", token = token)
        assertThat(me.status).isEqualTo(200)
        assertThat(me.body!!.get("user").get("displayName").asString()).isEqualTo("Owner auth-alpha")
        assertThat(me.body.get("permissions").values().map { it.asString() }).contains("*")
        val roleKeys: List<String> = me.body.get("contexts").values().map { it.get("roleKey").asString() }
        assertThat(roleKeys).containsExactly("owner")
        assertThat(me.body.get("activeContext").get("roleKey").asString()).isEqualTo("owner")
        assertThat(me.body.get("tenant").get("tenantCode").asString()).isEqualTo("auth-alpha")
    }

    @Test
    fun `anonymous calls to protected endpoints are rejected`() {
        assertThat(call("GET", "/api/v1/users").status).isEqualTo(401)
        assertThat(call("GET", "/api/v1/users", token = "not-a-jwt").status).isEqualTo(401)
    }

    @Test
    fun `wrong otp is rejected without revealing details`() {
        provision("auth-beta", "+201000000202")
        val req = call("POST", "/api/v1/auth/otp/request", mapOf("tenantCode" to "auth-beta", "destination" to "+201000000202"))
        val bad = call("POST", "/api/v1/auth/token", mapOf("grantType" to "otp", "tenantCode" to "auth-beta", "challengeId" to req.body!!.get("challengeId").asString(), "code" to "000000"))
        assertThat(bad.status).isEqualTo(401)
        assertThat(bad.body!!.get("code").asString()).isEqualTo("otp-invalid")
    }

    @Test
    fun `otp request for an unknown phone looks the same as for a known one`() {
        provision("auth-gamma", "+201000000203")
        val res = call("POST", "/api/v1/auth/otp/request", mapOf("tenantCode" to "auth-gamma", "destination" to "+201099999999"))
        assertThat(res.status).isEqualTo(202)
        assertThat(otp.codes).doesNotContainKey("+201099999999")
    }

    @Test
    fun `refresh rotates tokens and reuse of an old token revokes the session`() {
        provision("auth-delta", "+201000000204")
        val (_, refresh1) = loginOtp("auth-delta", "+201000000204")
        val r2 = call("POST", "/api/v1/auth/token", mapOf("grantType" to "refresh_token", "tenantCode" to "auth-delta", "refreshToken" to refresh1))
        assertThat(r2.status).isEqualTo(200)
        val refresh2 = r2.body!!.get("refreshToken").asString()
        assertThat(refresh2).isNotEqualTo(refresh1)

        val reuse = call("POST", "/api/v1/auth/token", mapOf("grantType" to "refresh_token", "tenantCode" to "auth-delta", "refreshToken" to refresh1))
        assertThat(reuse.status).isEqualTo(401)
        val afterTheft = call("POST", "/api/v1/auth/token", mapOf("grantType" to "refresh_token", "tenantCode" to "auth-delta", "refreshToken" to refresh2))
        assertThat(afterTheft.status).isEqualTo(401)
    }

    @Test
    fun `logout revokes the session so the access token stops working`() {
        provision("auth-eps", "+201000000205")
        val (token, _) = loginOtp("auth-eps", "+201000000205")
        assertThat(call("POST", "/api/v1/auth/logout", token = token).status).isEqualTo(204)
        Thread.sleep(16_000) // context cache TTL
        assertThat(call("GET", "/api/v1/auth/me", token = token).status).isEqualTo(401)
    }

    @Test
    fun `password login works after the user sets a password and locks after repeated failures`() {
        provision("auth-zeta", "+201000000206")
        val (token, _) = loginOtp("auth-zeta", "+201000000206")
        val users = call("GET", "/api/v1/users", token = token).body!!.get("items")
        val created = call(
            "POST", "/api/v1/users",
            mapOf("displayName" to "Accountant", "loginCode" to "acc01", "initialPassword" to "Very-Strong-Pass-1"),
            token = token,
        )
        assertThat(created.status).isEqualTo(201)
        assertThat(users.size()).isEqualTo(1)

        val ok = call("POST", "/api/v1/auth/token", mapOf("grantType" to "password", "tenantCode" to "auth-zeta", "login" to "acc01", "password" to "Very-Strong-Pass-1"))
        assertThat(ok.status).isEqualTo(200)

        repeat(5) {
            call("POST", "/api/v1/auth/token", mapOf("grantType" to "password", "tenantCode" to "auth-zeta", "login" to "acc01", "password" to "wrong-password"))
        }
        val locked = call("POST", "/api/v1/auth/token", mapOf("grantType" to "password", "tenantCode" to "auth-zeta", "login" to "acc01", "password" to "Very-Strong-Pass-1"))
        assertThat(locked.status).isEqualTo(401)
        assertThat(locked.body!!.get("code").asString()).isEqualTo("account-locked")
    }

    @Test
    fun `a user without a role sees nothing and cannot escalate`() {
        provision("auth-eta", "+201000000207")
        val (owner, _) = loginOtp("auth-eta", "+201000000207")
        call("POST", "/api/v1/users", mapOf("displayName" to "Nobody", "phone" to "+201000000208"), token = owner)
        val (nobody, _) = loginOtp("auth-eta", "+201000000208")
        assertThat(call("GET", "/api/v1/users", token = nobody).status).isEqualTo(403)
        assertThat(call("GET", "/api/v1/auth/me", token = nobody).status).isEqualTo(200)
    }
}
