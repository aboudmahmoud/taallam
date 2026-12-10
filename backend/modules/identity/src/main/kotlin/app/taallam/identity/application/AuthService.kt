package app.taallam.identity.application

import app.taallam.identity.OtpSender
import app.taallam.identity.domain.OtpChallenge
import app.taallam.identity.domain.OtpPurpose
import app.taallam.identity.domain.RefreshToken
import app.taallam.identity.domain.RoleAssignment
import app.taallam.identity.domain.UserAccount
import app.taallam.identity.domain.UserSession
import app.taallam.identity.domain.UserStatus
import app.taallam.identity.infrastructure.OtpRepository
import app.taallam.identity.infrastructure.RefreshTokenRepository
import app.taallam.identity.infrastructure.RoleAssignmentRepository
import app.taallam.identity.infrastructure.RoleRepository
import app.taallam.identity.infrastructure.SessionRepository
import app.taallam.identity.infrastructure.UserRepository
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.platform.RunMode
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.RequestContext
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import dev.samstevens.totp.code.DefaultCodeGenerator
import dev.samstevens.totp.code.DefaultCodeVerifier
import dev.samstevens.totp.time.SystemTimeProvider
import org.springframework.security.crypto.password.PasswordEncoder
import org.springframework.transaction.annotation.Transactional
import java.security.MessageDigest
import java.security.SecureRandom
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.time.LocalDate
import java.util.Base64
import java.util.HexFormat
import java.util.UUID

/** Raised for any authentication failure. The message never reveals whether the account exists. */
class AuthenticationFailed(code: String = "invalid-credentials", message: String = "Invalid credentials") : app.taallam.kernel.UnauthenticatedException(code, message)

data class DeviceInfo(val deviceId: String?, val deviceName: String?, val ip: String?)

data class TokenPair(
    val accessToken: String,
    val refreshToken: String,
    val expiresIn: Long,
    val tokenType: String = "Bearer",
    val activeAssignmentId: UUID?,
    val mfaEnrollmentRequired: Boolean = false,
)

/** [code] is given back only outside production, where the screen shows it instead of a message to the phone. */
data class OtpIssued(val challengeId: UUID, val expiresAt: Instant, val resendAfterSeconds: Int, val code: String? = null)

/** An account of a demonstration institution that the stage mode signs in to without credentials. */
data class QuickAccount(val tenantCode: String, val tenantName: LocalizedText, val userId: UUID, val displayName: String, val roleKey: String, val roleName: LocalizedText)

/**
 * First-party token service (ADR-0013): password (+TOTP), phone OTP, rotating refresh tokens with reuse detection,
 * and role-context switching.
 */
open class AuthService(
    private val tenancy: TenancyApi,
    private val users: UserRepository,
    private val roles: RoleRepository,
    private val assignments: RoleAssignmentRepository,
    private val sessions: SessionRepository,
    private val refreshTokens: RefreshTokenRepository,
    private val otps: OtpRepository,
    private val passwordEncoder: PasswordEncoder,
    private val tokens: TokenService,
    private val otpSender: OtpSender,
    private val audit: AuditTrail,
    private val encryptor: FieldEncryptor,
    private val clock: Clock,
    private val tx: TenantTransactions,
    private val activity: StudentActivity,
    private val mode: RunMode,
    /** Codes of the institutions [quickAccounts] may sign in to. */
    private val stageTenants: List<String>,
    private val refreshTtl: Duration = Duration.ofDays(30),
) {
    private val random = SecureRandom()
    private val totpVerifier = DefaultCodeVerifier(DefaultCodeGenerator(), SystemTimeProvider()).apply { setAllowedTimePeriodDiscrepancy(1) }

    /**
     * Resolves the tenant from its public code and runs [block] in a new transaction in that tenant. Authentication
     * failures are committed (failed-login counters, OTP attempts) and then rethrown.
     */
    private fun <T> inTenant(tenantCode: String, block: (UUID) -> T): T {
        val tenantId = tenancy.findTenantIdByCode(tenantCode) ?: throw AuthenticationFailed()
        if (tenancy.tenantInfo(tenantId)?.status in setOf("SUSPENDED", "ARCHIVED")) throw AuthenticationFailed("tenant-suspended", "This institution's access is suspended")
        return inTenantId(tenantId, block)
    }

    private fun <T> inTenantId(tenantId: UUID, block: (UUID) -> T): T =
        tx.inContext(RequestContext(tenantId = tenantId)) {
            try {
                Result.success(block(tenantId))
            } catch (e: AuthenticationFailed) {
                Result.failure(e)
            }
        }.getOrThrow()

    open fun findUserByLogin(login: String): UserAccount? {
        val l = login.trim()
        return when {
            l.startsWith("+") -> users.findByPhoneAndDeletedAtIsNull(l)
            l.contains("@") -> users.findByEmailIgnoreCaseAndDeletedAtIsNull(l)
            else -> users.findByLoginCodeAndDeletedAtIsNull(l)
        }
    }

    open fun loginWithPassword(tenantCode: String, login: String, password: String, totpCode: String?, device: DeviceInfo): TokenPair =
        inTenant(tenantCode) { tenantId ->
            val now = clock.instant()
            val user = findUserByLogin(login)
            if (user == null) {
                passwordEncoder.matches(password, DUMMY_HASH) // equalize timing
                throw AuthenticationFailed()
            }
            if (isBlocked(user, now)) throw AuthenticationFailed("account-locked", "Account is locked; try again later")
            if (user.passwordHash == null || !passwordEncoder.matches(password, user.passwordHash)) {
                if (mode.guarded) user.registerFailedLogin(now)
                users.save(user)
                audit.record("auth.login-failed", "User", user.id)
                throw AuthenticationFailed()
            }
            val amr = mutableListOf("pwd")
            if (user.mfaEnabled && mode.guarded) {
                if (totpCode.isNullOrBlank()) throw AuthenticationFailed("mfa-required", "Two-factor code required")
                if (!totpVerifier.isValidCode(encryptor.decrypt(user.totpSecret), totpCode)) {
                    user.registerFailedLogin(now); users.save(user)
                    throw AuthenticationFailed("mfa-invalid", "Invalid two-factor code")
                }
                amr += "otp"
            }
            user.registerSuccessfulLogin(now)
            users.save(user)
            startSession(tenantId, user, device, amr, now)
        }

    open fun requestOtp(tenantCode: String, destination: String, purpose: OtpPurpose, locale: String): OtpIssued = inTenant(tenantCode) { _ ->
        issueOtp(destination, purpose, locale)
    }

    /** Issues and sends a code inside the current tenant transaction (public flows of other modules). */
    open fun issueOtp(destination: String, purpose: OtpPurpose, locale: String): OtpIssued {
        val now = clock.instant()
        require(Regex("^\\+[1-9][0-9]{7,14}$").matches(destination) || destination.contains("@")) { "Destination must be an E.164 phone or an email" }
        if (mode.guarded && otps.countByDestinationAndCreatedAtAfter(destination, now.minus(Duration.ofHours(1))) >= OTP_PER_HOUR) {
            throw DomainException("rate-limited", "Too many codes requested; try again later")
        }
        val code = (random.nextInt(900_000) + 100_000).toString()
        val challenge = otps.save(OtpChallenge(destination, purpose, sha256(code), now.plus(OTP_TTL)))
        // Login OTPs are sent only to known users, but the response is identical to avoid account enumeration.
        val known = purpose != OtpPurpose.LOGIN || findUserByLogin(destination) != null
        if (known) otpSender.send(destination, code, purpose.name, locale)
        return if (mode.guarded) OtpIssued(challenge.id, challenge.expiresAt, RESEND_SECONDS) else OtpIssued(challenge.id, challenge.expiresAt, 0, code.takeIf { known })
    }

    /** A lock after wrong passwords counts in production only; an account closed by the institution stays closed everywhere. */
    private fun isBlocked(user: UserAccount, now: Instant): Boolean =
        user.status == UserStatus.DISABLED || user.status == UserStatus.LOCKED || (mode.guarded && user.isLocked(now))

    /** The accounts the stage mode offers: everyone with a role in the demonstration institutions, owners first. Empty in the other modes. */
    open fun quickAccounts(): List<QuickAccount> {
        if (mode != RunMode.STAGE) return emptyList()
        return stageTenants.flatMap { code ->
            val tenantId = tenancy.findTenantIdByCode(code) ?: return@flatMap emptyList()
            val name = tenancy.tenantInfo(tenantId)?.name ?: return@flatMap emptyList()
            inTenantId(tenantId) {
                users.findAllByDeletedAtIsNullOrderById().filterNot { isBlocked(it, clock.instant()) }.mapNotNull { u ->
                    val role = defaultAssignment(u.id)?.let { roles.findById(it.roleId).orElse(null) } ?: return@mapNotNull null
                    QuickAccount(code, name, u.id, u.displayName, role.key, role.name)
                }.sortedByDescending { it.roleKey == "owner" }
            }
        }
    }

    /** Signs in without credentials: only in the stage mode, and only to [quickAccounts]. */
    open fun loginQuick(tenantCode: String, userId: UUID, device: DeviceInfo): TokenPair {
        if (mode != RunMode.STAGE || tenantCode !in stageTenants) throw AuthenticationFailed()
        return inTenant(tenantCode) { tenantId ->
            val now = clock.instant()
            val user = users.findById(userId).orElse(null)?.takeIf { it.deletedAt == null && !isBlocked(it, now) } ?: throw AuthenticationFailed()
            user.registerSuccessfulLogin(now)
            users.save(user)
            startSession(tenantId, user, device, listOf("stage"), now)
        }
    }

    /** The account as a choice on the sign-in screen, or null when it is closed or has no role [audience]'s app serves. */
    open fun accountIn(tenantId: UUID, userId: UUID, audience: Audience?): QuickAccount? = inTenantId(tenantId) {
        val tenant = tenancy.tenantInfo(tenantId) ?: return@inTenantId null
        val user = users.findById(userId).orElse(null)?.takeIf { it.deletedAt == null && !isBlocked(it, clock.instant()) } ?: return@inTenantId null
        val role = defaultAssignment(user.id, audience)?.let { roles.findById(it.roleId).orElse(null) } ?: return@inTenantId null
        QuickAccount(tenant.code, tenant.name, user.id, user.displayName, role.key, role.name)
    }

    /** Signs in a user whose phone [PhoneSignIn] has just proven, in the role [audience]'s app is for. */
    open fun loginProven(tenantCode: String, userId: UUID, audience: Audience?, device: DeviceInfo): TokenPair = inTenant(tenantCode) { tenantId ->
        val now = clock.instant()
        val user = users.findById(userId).orElse(null)?.takeIf { it.deletedAt == null } ?: throw AuthenticationFailed()
        if (isBlocked(user, now)) throw AuthenticationFailed("account-locked", "Account is locked; try again later")
        if (audience != null && defaultAssignment(user.id, audience) == null) throw AuthenticationFailed()
        user.registerSuccessfulLogin(now)
        users.save(user)
        startSession(tenantId, user, device, listOf("otp"), now, audience)
    }

    /** Verifies and consumes a code. Must run inside a tenant transaction (see [verifyOtpIn] for callers outside one). */
    open fun verifyOtp(challengeId: UUID, code: String, purpose: OtpPurpose): String {
        val now = clock.instant()
        val ch = otps.findById(challengeId).orElseThrow { AuthenticationFailed("otp-invalid", "Invalid or expired code") }
        if (ch.purpose != purpose || !ch.usable(now)) throw AuthenticationFailed("otp-invalid", "Invalid or expired code")
        ch.attempts += 1
        if (!MessageDigest.isEqual(ch.codeHash.toByteArray(), sha256(code).toByteArray())) {
            otps.save(ch)
            throw AuthenticationFailed("otp-invalid", "Invalid or expired code")
        }
        ch.consumedAt = now
        otps.save(ch)
        return ch.destination
    }

    open fun loginWithOtp(tenantCode: String, challengeId: UUID, code: String, device: DeviceInfo): TokenPair = inTenant(tenantCode) { tenantId ->
        val destination = verifyOtp(challengeId, code, OtpPurpose.LOGIN)
        val user = findUserByLogin(destination) ?: throw AuthenticationFailed()
        val now = clock.instant()
        if (isBlocked(user, now)) throw AuthenticationFailed("account-locked", "Account is locked; try again later")
        user.registerSuccessfulLogin(now)
        users.save(user)
        startSession(tenantId, user, device, listOf("otp"), now)
    }

    /** Starts a session for [userId] inside the current tenant transaction (another module's verified signup). */
    open fun issueInTenant(userId: UUID, device: DeviceInfo): TokenPair {
        val user = users.findById(userId).orElseThrow { AuthenticationFailed() }
        return startSession(app.taallam.platform.context.TaallamContext.require().requireTenant(), user, device, listOf("otp"), clock.instant())
    }

    /** Issues tokens for a user who was just verified by another flow (e.g. external learner signup). */
    open fun issueForVerifiedUser(tenantId: UUID, userId: UUID, device: DeviceInfo): TokenPair = inTenantId(tenantId) {
        val user = users.findById(userId).orElseThrow { AuthenticationFailed() }
        startSession(tenantId, user, device, listOf("otp"), clock.instant())
    }

    /** Verifies an OTP for a public flow in another module (e.g. external learner signup). Returns the destination. */
    open fun verifyOtpIn(tenantId: UUID, challengeId: UUID, code: String, purpose: OtpPurpose): String =
        inTenantId(tenantId) { verifyOtp(challengeId, code, purpose) }

    open fun refresh(tenantCode: String, refreshToken: String): TokenPair = inTenant(tenantCode) { tenantId ->
        val now = clock.instant()
        val stored = refreshTokens.findByTokenHash(sha256(refreshToken)) ?: throw AuthenticationFailed("invalid-grant", "Invalid refresh token")
        val session = sessions.findById(stored.sessionId).orElseThrow { AuthenticationFailed("invalid-grant", "Invalid refresh token") }
        if (stored.usedAt != null) {
            // Reuse of a rotated token: assume theft and revoke the whole session family.
            session.revoke(now); sessions.save(session)
            audit.record("auth.refresh-reuse-detected", "UserSession", session.id)
            throw AuthenticationFailed("invalid-grant", "Invalid refresh token")
        }
        if (!session.isValid(now) || stored.expiresAt.isBefore(now)) throw AuthenticationFailed("invalid-grant", "Invalid refresh token")
        stored.usedAt = now
        refreshTokens.save(stored)
        session.lastSeenAt = now
        session.expiresAt = now.plus(refreshTtl)
        sessions.save(session)
        val user = users.findById(session.userId).orElseThrow { AuthenticationFailed() }
        if (user.status == UserStatus.DISABLED) throw AuthenticationFailed("account-locked", "Account is disabled")
        val assignment = session.activeAssignmentId?.let { id -> assignments.findById(id).orElse(null)?.takeIf { it.isActiveOn(LocalDate.now(clock)) } }
            ?: defaultAssignment(user.id)
        session.activeAssignmentId = assignment?.id
        issuePair(tenantId, user, session, stored.familyId, listOf("rt"), now)
    }

    @Transactional
    open fun switchContext(assignmentId: UUID): TokenPair {
        val ctx = TaallamContext.require()
        val now = clock.instant()
        val session = sessions.findById(ctx.sessionId ?: throw AuthenticationFailed()).orElseThrow { AuthenticationFailed() }
        val assignment = assignments.findById(assignmentId).orElseThrow { DomainException("not-found", "Assignment not found") }
        if (assignment.userId != ctx.requireUser() || !assignment.isActiveOn(LocalDate.now(clock))) throw DomainException("not-found", "Assignment not found")
        session.activeAssignmentId = assignment.id
        sessions.save(session)
        val user = users.findById(ctx.requireUser()).orElseThrow()
        audit.record("auth.context-switched", "RoleAssignment", assignment.id)
        return issuePair(ctx.requireTenant(), user, session, Ids.newId(), listOf("ctx"), now)
    }

    @Transactional
    open fun logout() {
        val ctx = TaallamContext.require()
        val session = sessions.findById(ctx.sessionId ?: return).orElse(null) ?: return
        session.revoke(clock.instant())
        sessions.save(session)
    }

    @Transactional
    open fun revokeSession(sessionId: UUID) {
        val ctx = TaallamContext.require()
        val session = sessions.findById(sessionId).orElseThrow { DomainException("not-found", "Session not found") }
        if (session.userId != ctx.requireUser()) throw DomainException("not-found", "Session not found")
        session.revoke(clock.instant())
        sessions.save(session)
    }

    @Transactional(readOnly = true)
    open fun mySessions(): List<UserSession> =
        sessions.findAllByUserIdAndRevokedAtIsNullAndExpiresAtAfter(TaallamContext.require().requireUser(), clock.instant())

    @Transactional
    open fun changePassword(current: String, new: String) {
        val user = users.findById(TaallamContext.require().requireUser()).orElseThrow()
        if (user.passwordHash == null || !passwordEncoder.matches(current, user.passwordHash)) throw AuthenticationFailed()
        PasswordPolicy.validate(new)
        user.passwordHash = passwordEncoder.encode(new)
        users.save(user)
        audit.record("auth.password-changed", "User", user.id)
    }

    private fun startSession(tenantId: UUID, user: UserAccount, device: DeviceInfo, amr: List<String>, now: Instant, audience: Audience? = null): TokenPair {
        val assignment = defaultAssignment(user.id, audience)
        val session = sessions.save(UserSession(user.id, device.deviceId, device.deviceName, device.ip, assignment?.id, now.plus(refreshTtl)))
        audit.record("auth.login", "User", user.id, after = mapOf("amr" to amr, "device" to device.deviceName))
        val pair = issuePair(tenantId, user, session, Ids.newId(), amr, now)
        val needsMfa = mode.guarded && !user.mfaEnabled && assignment != null && roles.findById(assignment.roleId).map { it.requiresMfa }.orElse(false)
        return pair.copy(mfaEnrollmentRequired = needsMfa)
    }

    private fun issuePair(tenantId: UUID, user: UserAccount, session: UserSession, familyId: UUID, amr: List<String>, now: Instant): TokenPair {
        session.activeAssignmentId?.let { assignments.findById(it).orElse(null) }?.let { a ->
            val student = a.scopeId
            if (student != null && roles.findById(a.roleId).orElse(null)?.key == "student") activity.record(tenantId, student, now)
        }
        val raw = ByteArray(32).also(random::nextBytes)
        val refresh = Base64.getUrlEncoder().withoutPadding().encodeToString(raw)
        refreshTokens.save(RefreshToken(session.id, familyId, sha256(refresh), now.plus(refreshTtl)))
        val access = tokens.issueAccessToken(user.id, tenantId, session.activeAssignmentId, session.id, amr, now)
        return TokenPair(access.value, refresh, access.expiresInSeconds, activeAssignmentId = session.activeAssignmentId)
    }

    private fun defaultAssignment(userId: UUID, audience: Audience? = null): RoleAssignment? {
        val today = LocalDate.now(clock)
        val active = assignments.findAllByUserIdAndDeletedAtIsNull(userId).filter { it.isActiveOn(today) }
        if (active.isEmpty()) return null
        val priority = listOf("owner", "branch-manager", "supervisor", "accountant", "registrar", "teacher", "parent", "student", "external-learner")
        val roleKeys = roles.findAllById(active.map { it.roleId }).associate { it.id to it.key }
        return active.filter { audience == null || roleKeys[it.roleId] in audience.roleKeys }.minByOrNull { priority.indexOf(roleKeys[it.roleId]).let { i -> if (i < 0) priority.size else i } }
    }

    companion object {
        private const val OTP_PER_HOUR = 5L
        private const val RESEND_SECONDS = 60
        private val OTP_TTL: Duration = Duration.ofMinutes(5)
        private const val DUMMY_HASH = "\$argon2id\$v=19\$m=16384,t=2,p=1\$c29tZXNhbHRzb21lc2FsdA\$dGhpc2lzbm90YXJlYWxoYXNodGhpc2lzbm90YXJlYWw"

        fun sha256(s: String): String = HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(s.toByteArray()))
    }
}

object PasswordPolicy {
    fun validate(password: String) {
        if (password.length < 10) throw DomainException("weak-password", "Password must be at least 10 characters")
        if (password.lowercase() in setOf("1234567890", "password123", "qwertyuiop", "0123456789")) throw DomainException("weak-password", "Password is too common")
    }
}
