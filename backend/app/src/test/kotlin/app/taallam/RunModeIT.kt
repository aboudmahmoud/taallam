package app.taallam

import app.taallam.platform.RunMode
import app.taallam.platform.crypto.CoreBeans
import app.taallam.testsupport.IntegrationTest
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.Test
import org.springframework.test.context.TestPropertySource

abstract class ModeTest : IntegrationTest() {
    protected fun mode() = call("GET", "/api/v1/public/sign-in-mode").also { assertThat(it.status).isEqualTo(200) }.body!!
    protected fun askCode(tenant: String, phone: String) = call("POST", "/api/v1/auth/otp/request", mapOf("tenantCode" to tenant, "destination" to phone))
    protected fun quick(tenant: String, user: String) = call("POST", "/api/v1/auth/token", mapOf("grantType" to "quick", "tenantCode" to tenant, "userId" to user))
    protected fun withCode(tenant: String, challenge: String, code: String) =
        call("POST", "/api/v1/auth/token", mapOf("grantType" to "otp", "tenantCode" to tenant, "challengeId" to challenge, "code" to code))
    protected fun withPassword(tenant: String, login: String, password: String) =
        call("POST", "/api/v1/auth/token", mapOf("grantType" to "password", "tenantCode" to tenant, "login" to login, "password" to password))
    protected fun userOf(token: String) = call("GET", "/api/v1/auth/me", token = token).body!!.get("user").get("id").asString()
}

/** ADR-0024: the stage mode opens the demonstration accounts with one tap, and nothing else. */
@TestPropertySource(properties = ["taallam.mode=stage", "taallam.stage.tenants=mode-stage"])
class StageModeIT : ModeTest() {
    @Test
    fun `one tap signs in to a demonstration account only`() {
        provision("mode-stage", "+201000000711")
        provision("mode-other", "+201000000712")
        val (owner, _) = loginOtp("mode-stage", "+201000000711")
        call("POST", "/api/v1/users", mapOf("displayName" to "No role", "phone" to "+201000000713"), token = owner)

        val offered = mode()
        assertThat(offered.get("mode").asString()).isEqualTo("STAGE")
        val account = offered.get("accounts").values().single()
        assertThat(account.get("tenantCode").asString()).isEqualTo("mode-stage")
        assertThat(account.get("roleKey").asString()).isEqualTo("owner")

        val signedIn = quick("mode-stage", account.get("userId").asString())
        assertThat(signedIn.status).isEqualTo(200)
        val token = signedIn.body!!.get("accessToken").asString()
        assertThat(call("GET", "/api/v1/auth/me", token = token).body!!.get("tenant").get("tenantCode").asString()).isEqualTo("mode-stage")

        // An institution that is not a demonstration one is neither listed nor opened, also not through the code of one that is.
        val stranger = userOf(loginOtp("mode-other", "+201000000712").first)
        assertThat(quick("mode-other", stranger).status).isEqualTo(401)
        assertThat(quick("mode-stage", stranger).status).isEqualTo(401)
        // Signing in without credentials gives no more rights than the account has.
        assertThat(call("GET", "/api/v1/users").status).isEqualTo(401)
        assertThat(call("GET", "/api/v1/platform/tenants", token = token).status).isEqualTo(403)
    }
}

/** ADR-0024: beta asks for the same credentials as production, without its guards. */
@TestPropertySource(properties = ["taallam.mode=beta"])
class BetaModeIT : ModeTest() {
    @Test
    fun `the code is on the screen and nothing limits or locks`() {
        provision("mode-beta", "+201000000721")
        assertThat(mode().get("mode").asString()).isEqualTo("BETA")
        assertThat(mode().get("accounts").size()).isZero()

        val asked = (1..8).map { askCode("mode-beta", "+201000000721") }
        assertThat(asked.map { it.status }).containsOnly(202)
        val last = asked.last().body!!
        val code = last.get("code").asString()
        // The code still has to be the right one.
        assertThat(withCode("mode-beta", last.get("challengeId").asString(), if (code == "111111") "222222" else "111111").status).isEqualTo(401)
        val pair = withCode("mode-beta", last.get("challengeId").asString(), code)
        assertThat(pair.status).isEqualTo(200)
        val token = pair.body!!.get("accessToken").asString()

        call("POST", "/api/v1/users", mapOf("displayName" to "Clerk", "loginCode" to "clerk1", "initialPassword" to "Very-Strong-Pass-1"), token = token)
        repeat(6) { assertThat(withPassword("mode-beta", "clerk1", "wrong-password").status).isEqualTo(401) }
        assertThat(withPassword("mode-beta", "clerk1", "Very-Strong-Pass-1").status).isEqualTo(200)
        assertThat(quick("mode-beta", userOf(token)).status).isEqualTo(401)
    }
}

/** ADR-0024: production, which is also what a server without the setting runs as. The lock is covered by AuthFlowsIT. */
class ProductionModeIT : ModeTest() {
    @Test
    fun `codes are limited and never given back and no account opens without credentials`() {
        provision("mode-prod", "+201000000731")
        assertThat(mode().get("mode").asString()).isEqualTo("PRODUCTION")
        assertThat(mode().get("accounts").size()).isZero()
        val (token, _) = loginOtp("mode-prod", "+201000000731")
        assertThat(quick("mode-prod", userOf(token)).status).isEqualTo(401)

        val second = askCode("mode-prod", "+201000000731")
        assertThat(second.raw).doesNotContain(otp.codes.getValue("+201000000731"))
        repeat(3) { askCode("mode-prod", "+201000000731") }
        assertThat(askCode("mode-prod", "+201000000731").body!!.get("code").asString()).isEqualTo("rate-limited")
    }

    @Test
    fun `the mode is strict about its name and production about its keys`() {
        assertThat(RunMode.of(" Beta ")).isEqualTo(RunMode.BETA)
        assertThatThrownBy { RunMode.of("live") }.hasMessageContaining("stage, beta or production")
        assertThatThrownBy { CoreBeans().fieldEncryptor("", RunMode.PRODUCTION) }.hasMessageContaining("TAALLAM_FIELD_KEY")
        CoreBeans().fieldEncryptor("", RunMode.STAGE)
    }
}
