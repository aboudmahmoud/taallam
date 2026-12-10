package app.taallam.identity.domain

import app.taallam.kernel.LocalizedText
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import jakarta.persistence.CollectionTable
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.ElementCollection
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.FetchType
import jakarta.persistence.JoinColumn
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import java.time.Instant
import java.time.LocalDate
import java.util.UUID

enum class UserStatus { INVITED, ACTIVE, LOCKED, DISABLED }
@org.springframework.modulith.NamedInterface("model")
enum class PersonType { STUDENT, GUARDIAN, STAFF, EXTERNAL_LEARNER }
@org.springframework.modulith.NamedInterface("model")
enum class ScopeType { TENANT, BRANCH, DEPARTMENT, ASSIGNMENTS, CHILDREN, SELF }

@Entity
@Table(name = "user_account", schema = "identity")
class UserAccount(
    @Column(name = "display_name", nullable = false) var displayName: String,
    @Column(name = "phone_e164") var phone: String? = null,
    var email: String? = null,
    @Column(name = "login_code") var loginCode: String? = null,
    var locale: String = "ar",
    @Enumerated(EnumType.STRING) @Column(name = "person_type") var personType: PersonType? = null,
    @Column(name = "person_id") var personId: UUID? = null,
) : TenantEntity() {
    @Enumerated(EnumType.STRING)
    @Column(nullable = false)
    var status: UserStatus = UserStatus.ACTIVE

    @Column(name = "password_hash") var passwordHash: String? = null
    @Column(name = "totp_secret") var totpSecret: String? = null
    @Column(name = "mfa_enabled", nullable = false) var mfaEnabled: Boolean = false
    @Column(name = "failed_logins", nullable = false) var failedLogins: Int = 0
    @Column(name = "locked_until") var lockedUntil: Instant? = null
    @Column(name = "last_login_at") var lastLoginAt: Instant? = null

    init {
        require(phone != null || email != null || loginCode != null) { "A user needs a phone, email or login code" }
        phone?.let { require(Regex("^\\+[1-9][0-9]{7,14}$").matches(it)) { "Phone must be E.164" } }
    }

    fun isLocked(now: Instant): Boolean = status == UserStatus.LOCKED || (lockedUntil?.isAfter(now) ?: false)

    fun registerFailedLogin(now: Instant) {
        failedLogins += 1
        if (failedLogins >= MAX_FAILED) {
            lockedUntil = now.plusSeconds(LOCK_SECONDS)
            failedLogins = 0
        }
    }

    fun registerSuccessfulLogin(now: Instant) {
        failedLogins = 0
        lockedUntil = null
        lastLoginAt = now
        if (status == UserStatus.INVITED) status = UserStatus.ACTIVE
    }

    companion object {
        const val MAX_FAILED = 5
        const val LOCK_SECONDS = 15 * 60L
    }
}

@Entity
@Table(name = "role", schema = "identity")
class Role(
    @Column(name = "role_key", nullable = false) val key: String,
    @Convert(converter = LocalizedTextConverter::class)
    @ColumnTransformer(write = "?::jsonb")
    @Column(nullable = false, columnDefinition = "jsonb")
    var name: LocalizedText,
    @Column(nullable = false) val system: Boolean = false,
    @Column(name = "requires_mfa", nullable = false) var requiresMfa: Boolean = false,
    @ElementCollection(fetch = FetchType.EAGER)
    @CollectionTable(name = "role_permission", schema = "identity", joinColumns = [JoinColumn(name = "role_id")])
    @Column(name = "permission")
    var permissions: MutableSet<String> = mutableSetOf(),
) : TenantEntity()

@Entity
@Table(name = "role_assignment", schema = "identity")
class RoleAssignment(
    @Column(name = "user_id", nullable = false) val userId: UUID,
    @Column(name = "role_id", nullable = false) val roleId: UUID,
    @Enumerated(EnumType.STRING) @Column(name = "scope_type", nullable = false) val scopeType: ScopeType,
    @Column(name = "scope_id") val scopeId: UUID? = null,
    @Column(name = "valid_from", nullable = false) val validFrom: LocalDate = LocalDate.now(),
    @Column(name = "valid_to") var validTo: LocalDate? = null,
) : TenantEntity() {
    fun isActiveOn(day: LocalDate) = !isDeleted && !day.isBefore(validFrom) && (validTo == null || !day.isAfter(validTo))
}

@Entity
@Table(name = "user_session", schema = "identity")
class UserSession(
    @Column(name = "user_id", nullable = false) val userId: UUID,
    @Column(name = "device_id") val deviceId: String?,
    @Column(name = "device_name") val deviceName: String?,
    @Column(name = "ip") val ip: String?,
    @Column(name = "active_assignment_id") var activeAssignmentId: UUID?,
    @Column(name = "expires_at", nullable = false) var expiresAt: Instant,
) : TenantEntity() {
    @Column(name = "revoked_at") var revokedAt: Instant? = null
    @Column(name = "last_seen_at", nullable = false) var lastSeenAt: Instant = Instant.now()

    fun isValid(now: Instant) = revokedAt == null && expiresAt.isAfter(now)
    fun revoke(now: Instant) { if (revokedAt == null) revokedAt = now }
}

@Entity
@Table(name = "refresh_token", schema = "identity")
class RefreshToken(
    @Column(name = "session_id", nullable = false) val sessionId: UUID,
    @Column(name = "family_id", nullable = false) val familyId: UUID,
    @Column(name = "token_hash", nullable = false, unique = true) val tokenHash: String,
    @Column(name = "expires_at", nullable = false) val expiresAt: Instant,
) : TenantEntity() {
    @Column(name = "used_at") var usedAt: Instant? = null
}

enum class OtpPurpose { LOGIN, SIGNUP, MFA, PASSWORD_RESET, PICKUP }

@Entity
@Table(name = "otp_challenge", schema = "identity")
class OtpChallenge(
    @Column(nullable = false) val destination: String,
    @Enumerated(EnumType.STRING) @Column(nullable = false) val purpose: OtpPurpose,
    @Column(name = "code_hash", nullable = false) val codeHash: String,
    @Column(name = "expires_at", nullable = false) val expiresAt: Instant,
) : TenantEntity() {
    @Column(nullable = false) var attempts: Int = 0
    @Column(name = "consumed_at") var consumedAt: Instant? = null

    fun usable(now: Instant) = consumedAt == null && expiresAt.isAfter(now) && attempts < MAX_ATTEMPTS

    companion object { const val MAX_ATTEMPTS = 5 }
}

enum class ConsentPurpose { TERMS, PROFILE_PHOTO, CHAT, ANALYTICS, AI_FEATURES, MARKETING, MEDICAL_SHARING, TUTORING }

@Entity
@Table(name = "consent", schema = "identity")
class Consent(
    @Column(name = "subject_user_id", nullable = false) val subjectUserId: UUID,
    @Column(name = "granted_by_user_id", nullable = false) val grantedByUserId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) val purpose: ConsentPurpose,
    @Column(name = "policy_version", nullable = false) val policyVersion: String,
    @Column(name = "granted_at", nullable = false) val grantedAt: Instant = Instant.now(),
) : TenantEntity() {
    @Column(name = "revoked_at") var revokedAt: Instant? = null
}
