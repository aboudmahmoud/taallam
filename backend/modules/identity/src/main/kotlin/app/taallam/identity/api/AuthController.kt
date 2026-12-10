package app.taallam.identity.api

import app.taallam.identity.application.Audience
import app.taallam.identity.application.AuthService
import app.taallam.identity.application.DeviceInfo
import app.taallam.identity.application.IdentityService
import app.taallam.identity.application.OtpIssued
import app.taallam.identity.application.PhoneSignIn
import app.taallam.identity.application.QuickAccount
import app.taallam.identity.application.TokenPair
import app.taallam.identity.application.TokenService
import app.taallam.identity.domain.OtpPurpose
import app.taallam.identity.domain.UserSession
import app.taallam.kernel.LocalizedText
import app.taallam.platform.RunMode
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.security.RequiresPermission
import app.taallam.tenancy.TenancyApi
import jakarta.servlet.http.HttpServletRequest
import jakarta.validation.Valid
import jakarta.validation.constraints.NotBlank
import jakarta.validation.constraints.Pattern
import org.springframework.http.HttpStatus
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PathVariable
import org.springframework.web.bind.annotation.PostMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.time.Instant
import java.util.UUID

data class OtpRequestBody(
    @field:NotBlank val tenantCode: String,
    @field:NotBlank val destination: String,
    val purpose: OtpPurpose = OtpPurpose.LOGIN,
    val locale: String = "ar",
)

data class PhoneCodeBody(@field:NotBlank val phone: String, val locale: String = "ar")

data class PhoneAccountsBody(val challengeId: UUID, @field:NotBlank val code: String, val audience: Audience? = null)

data class PhoneAccounts(val accounts: List<QuickAccount>)

/** Token request (ADR-0013). grantType: password | otp | refresh_token, phone (ADR-0025), and quick in the stage mode (ADR-0024). */
data class TokenRequest(
    @field:NotBlank @field:Pattern(regexp = "password|otp|refresh_token|phone|quick") val grantType: String,
    @field:NotBlank val tenantCode: String,
    val login: String? = null,
    val password: String? = null,
    val totpCode: String? = null,
    val challengeId: UUID? = null,
    val code: String? = null,
    val refreshToken: String? = null,
    val userId: UUID? = null,
    val audience: Audience? = null,
    val deviceId: String? = null,
    val deviceName: String? = null,
)

/** What the sign-in screen has to know about the server it talks to. */
data class SignInMode(val mode: RunMode, val accounts: List<QuickAccount>)

data class ContextView(val assignmentId: UUID, val roleKey: String, val roleName: LocalizedText, val scopeType: String, val scopeId: UUID?)

/** Branding plus the tenant facts every client needs at start-up (contract schema MeTenant). */
data class MeTenant(
    val tenantCode: String, val name: LocalizedText, val primaryColor: String, val secondaryColor: String, val defaultLocale: String,
    val loginMethods: List<String>, val logoFileId: UUID?, val institutionType: String, val currency: String, val timeZone: String,
)

/** Contract schema Me. */
data class MeView(
    val user: UserView,
    val tenant: MeTenant,
    val activeContext: ContextView?,
    val contexts: List<ContextView>,
    val permissions: Set<String>,
    val features: Map<String, Boolean>,
)

data class SessionView(val id: UUID, val deviceName: String?, val ip: String?, val lastSeenAt: Instant, val current: Boolean)

@RestController
class AuthController(
    private val auth: AuthService,
    private val identity: IdentityService,
    private val tenancy: TenancyApi,
    private val tokens: TokenService,
    private val mode: RunMode,
    private val phones: PhoneSignIn,
    private val clock: java.time.Clock,
) {
    @GetMapping("/api/v1/public/sign-in-mode")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun signInMode() = SignInMode(mode, auth.quickAccounts())

    @PostMapping("/api/v1/auth/otp/request")
    @ResponseStatus(HttpStatus.ACCEPTED)
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun requestOtp(@Valid @RequestBody body: OtpRequestBody): OtpIssued = auth.requestOtp(body.tenantCode, body.destination, body.purpose, body.locale)

    @PostMapping("/api/v1/auth/phone/request")
    @ResponseStatus(HttpStatus.ACCEPTED)
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun requestPhoneCode(@Valid @RequestBody body: PhoneCodeBody): OtpIssued = phones.requestCode(body.phone, body.locale)

    @PostMapping("/api/v1/auth/phone/accounts")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun phoneAccounts(@Valid @RequestBody body: PhoneAccountsBody) = PhoneAccounts(phones.accounts(body.challengeId, body.code, body.audience))

    @PostMapping("/api/v1/auth/token")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun token(@Valid @RequestBody body: TokenRequest, request: HttpServletRequest): TokenPair {
        val device = DeviceInfo(body.deviceId, body.deviceName ?: request.getHeader("User-Agent")?.take(120), request.remoteAddr)
        return when (body.grantType) {
            "password" -> auth.loginWithPassword(body.tenantCode, requireNotNull(body.login) { "login is required" }, requireNotNull(body.password) { "password is required" }, body.totpCode, device)
            "otp" -> auth.loginWithOtp(body.tenantCode, requireNotNull(body.challengeId) { "challengeId is required" }, requireNotNull(body.code) { "code is required" }, device)
            "phone" -> phones.signIn(
                requireNotNull(body.challengeId) { "challengeId is required" }, requireNotNull(body.code) { "code is required" },
                body.tenantCode, requireNotNull(body.userId) { "userId is required" }, body.audience, device,
            )
            "quick" -> auth.loginQuick(body.tenantCode, requireNotNull(body.userId) { "userId is required" }, device)
            else -> auth.refresh(body.tenantCode, requireNotNull(body.refreshToken) { "refreshToken is required" })
        }
    }

    @GetMapping("/.well-known/jwks.json")
    @RequiresPermission(RequiresPermission.PUBLIC)
    fun jwks(): Map<String, Any> = tokens.publicJwks()

    @PostMapping("/api/v1/auth/logout")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun logout() = auth.logout()

    @GetMapping("/api/v1/auth/me")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun me(): MeView {
        val ctx = TaallamContext.require()
        val user = identity.getUser(ctx.requireUser())
        val tenant = tenancy.tenantInfo(ctx.requireTenant())!!
        val assignments = identity.assignmentsOf(user.id).filter { it.isActiveOn(java.time.LocalDate.now(clock)) }
        val roles = identity.roleKeys(assignments.map { it.roleId })
        val s = tenant.settings
        val contexts = assignments.mapNotNull { a -> roles[a.roleId]?.let { ContextView(a.id, it.key, it.name, a.scopeType.name, a.scopeId) } }
        return MeView(
            user = UserView(user.id, user.displayName, user.phone, user.email, user.loginCode, user.locale, user.status.name, user.mfaEnabled, user.personType?.name, user.personId, user.version),
            tenant = MeTenant(tenant.code, tenant.name, s.primaryColor, s.secondaryColor, s.defaultLocale, s.loginMethods, s.logoFileId, tenant.institutionType.name, s.currency, s.timeZone),
            activeContext = contexts.firstOrNull { it.assignmentId == ctx.assignmentId },
            contexts = contexts,
            permissions = ctx.permissions,
            features = tenancy.featureFlags(),
        )
    }

    @PostMapping("/api/v1/auth/context")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun switchContext(@RequestBody body: Map<String, UUID>): TokenPair = auth.switchContext(requireNotNull(body["assignmentId"]) { "assignmentId is required" })

    @GetMapping("/api/v1/auth/sessions")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun sessions(): List<SessionView> = auth.mySessions().map { it.toView(TaallamContext.require().sessionId) }

    @DeleteMapping("/api/v1/auth/sessions/{id}")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun revokeSession(@PathVariable id: UUID) = auth.revokeSession(id)

    @PostMapping("/api/v1/auth/mfa/totp")
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun enrollTotp(): Map<String, String> = mapOf("otpauthUri" to identity.startTotpEnrollment("Ta'allam"))

    @PostMapping("/api/v1/auth/mfa/totp/verify")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun verifyTotp(@RequestBody body: Map<String, String>) = identity.confirmTotpEnrollment(requireNotNull(body["code"]) { "code is required" })

    @PostMapping("/api/v1/auth/password/change")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    @RequiresPermission(RequiresPermission.AUTHENTICATED)
    fun changePassword(@RequestBody body: Map<String, String>) =
        auth.changePassword(requireNotNull(body["currentPassword"]) { "currentPassword is required" }, requireNotNull(body["newPassword"]) { "newPassword is required" })

    private fun UserSession.toView(current: UUID?) = SessionView(id, deviceName, ip, lastSeenAt, id == current)
}
