package app.taallam.identity

import app.taallam.identity.domain.PersonType
import app.taallam.identity.domain.ScopeType
import java.util.UUID

/** Public interface of the identity module, used by people, admissions, booking and platform modules. */
interface IdentityApi {
    /** Creates (or returns the existing user with the same phone/email) and grants the system role. Returns the user id. */
    fun ensureUser(request: EnsureUser): UUID
    fun grantSystemRole(userId: UUID, roleKey: String, scopeType: ScopeType, scopeId: UUID?): UUID
    fun displayName(userId: UUID): String?

    /** Contact details for notifications (active and invited accounts; locked or disabled ones are left out). */
    fun contacts(userIds: Collection<UUID>): Map<UUID, UserContact>

    /** Who these users are for chat rules (M24): name, the role keys of their active assignments, and their person record. */
    fun chatIdentities(userIds: Collection<UUID>): Map<UUID, ChatIdentity>

    /** The role key of one role assignment (the caller's active context), or null if it is gone. */
    fun roleKeyOf(assignmentId: UUID): String?

    /** Live accounts whose name, phone or e-mail contains [q], at most [limit] (chat contacts for staff). */
    fun findUsers(q: String, limit: Int): List<UUID>

    /** Every live account of each person (a student may have the school-made account and a phone one): person → users. */
    fun usersOfPersons(personIds: Collection<UUID>): Map<UUID, List<UUID>>

    /** Users holding one of [roleKeys] now, for the whole institution or (when [branchId] is given) for that branch. */
    fun usersWithRoles(roleKeys: Set<String>, branchId: UUID?): Set<UUID>

    /** Users holding one of [roleKeys] now, whatever the role covers: their children, their classes, a branch or everything. */
    fun usersHoldingRoles(roleKeys: Set<String>): Set<UUID>
}

data class ChatIdentity(val userId: UUID, val displayName: String, val roleKeys: Set<String>, val personType: PersonType?, val personId: UUID?)

data class UserContact(val userId: UUID, val displayName: String, val phone: String?, val email: String?, val locale: String)

data class EnsureUser(
    val displayName: String,
    val phone: String? = null,
    val email: String? = null,
    val loginCode: String? = null,
    val initialPassword: String? = null,
    val locale: String = "ar",
    val personType: PersonType? = null,
    val personId: UUID? = null,
)

/** Delivers one-time codes. The notification module provides SMS/WhatsApp/email adapters. */
fun interface OtpSender {
    fun send(destination: String, code: String, purpose: String, locale: String)
}

/**
 * Data needed to resolve scopes that live in other modules (children of a guardian, subjects of a department).
 * Implemented by the people / curriculum modules; absent implementations yield empty scopes (fail closed).
 */
interface ScopeDataProvider {
    /** Teacher person id → class sections currently taught (ASSIGNMENTS scope filters on these). */
    fun teacherClasses(teacherPersonId: UUID): Set<UUID> = emptySet()

    fun childrenOfGuardian(guardianPersonId: UUID): Set<UUID>
    fun departmentSubjects(departmentId: UUID): Set<UUID>
    fun departmentBranches(departmentId: UUID): Set<UUID>
}

data class SupportToken(val accessToken: String, val expiresIn: Long)

/** Access tokens for consented support sessions (R33.3). The platform console decides whether a session is valid. */
interface SupportTokens {
    /** A token for [operatorUserId] in [tenantId] that ends with the support session at the latest. */
    fun issue(operatorUserId: UUID, tenantId: UUID, supportSessionId: UUID, until: java.time.Instant, now: java.time.Instant): SupportToken

    /** What support access allows inside an institution. */
    fun permissions(): Set<String>
}

/** Tokens issued at the end of another module's signup (contract TokenResponse). */
data class IssuedTokens(val accessToken: String, val refreshToken: String, val expiresIn: Long, val tokenType: String = "Bearer")

/**
 * Public signup and consent flows that other modules drive (external learners, R26.2 and C14). Every call runs inside
 * the caller's tenant transaction.
 */
interface IdentitySignup {
    /** Sends a one-time code to [destination] (E.164 phone or e-mail) for [purpose] (LOGIN, SIGNUP); returns the challenge id. */
    fun sendOtp(destination: String, purpose: String, locale: String): UUID

    /** Verifies and consumes a code; returns the destination it was sent to, or throws `otp-invalid`. */
    fun verifyOtp(challengeId: UUID, code: String, purpose: String): String

    /** Starts a session for a user who has just been verified. */
    fun issueTokens(userId: UUID, deviceName: String?, ip: String?): IssuedTokens

    /** Records consent given by [grantedByUserId] (a guardian) for [subjectUserId]; returns the consent id. */
    fun recordConsent(subjectUserId: UUID, grantedByUserId: UUID, purpose: String, policyVersion: String): UUID

    /** Whether [subjectUserId] has an unrevoked consent for [purpose]. */
    fun hasConsent(subjectUserId: UUID, purpose: String): Boolean
}
