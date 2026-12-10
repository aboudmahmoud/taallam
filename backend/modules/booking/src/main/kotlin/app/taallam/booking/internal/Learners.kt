package app.taallam.booking.internal

import app.taallam.identity.EnsureUser
import app.taallam.identity.IdentityApi
import app.taallam.identity.IdentitySignup
import app.taallam.identity.IssuedTokens
import app.taallam.identity.domain.PersonType
import app.taallam.identity.domain.ScopeType
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.NotFoundException
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.AccessScope
import app.taallam.platform.context.RequestContext
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.FeatureFlags
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Propagation
import org.springframework.transaction.annotation.Transactional
import java.time.LocalDate
import java.util.UUID

data class RegisterLearnerBody(
    val tenantCode: String, val challengeId: UUID, val code: String, val fullName: String, val birthDate: LocalDate, val guardianPhone: String? = null,
    val locale: String? = null,
)

data class ConsentCodeBody(val code: String)

/**
 * External learners (R26.2): sign up with a phone verified by OTP, keep a minimal profile, and, when under 18, need their
 * guardian's consent before booking (C14, Law 151/2020). The guardian proves the consent by the code sent to their phone,
 * which the learner enters; the consent is recorded in the identity consent ledger against the guardian's account.
 */
@Service
@Transactional
class LearnerService(
    private val jdbc: JdbcTemplate,
    private val access: TutoringAccess,
    private val identity: IdentityApi,
    private val signup: IdentitySignup,
    private val tenancy: TenancyApi,
    private val flags: FeatureFlags,
    private val calendar: TutoringCalendar,
    private val tx: TenantTransactions,
    private val audit: AuditTrail,
) {
    companion object {
        const val CONSENT_POLICY = "tutoring-guardian-consent/1"
        const val MIN_AGE = 6L
        private val PHONE = Regex("^\\+[1-9][0-9]{7,14}$")
    }

    @Transactional(propagation = Propagation.NOT_SUPPORTED)
    fun register(b: RegisterLearnerBody, ip: String?, device: String?): IssuedTokens {
        val tenantId = tenancy.findTenantIdByCode(b.tenantCode.trim()) ?: throw NotFoundException("Tenant", b.tenantCode)
        val name = b.fullName.trim().replace(Regex("\\s+"), " ")
        if (name.length < 3 || name.length > 120) throw DomainException("invalid-name", "Write the full name (3 to 120 characters)")
        // A failed code must count against the challenge, so verification commits on its own before any other check fails.
        val phone = tx.inContext(RequestContext(tenantId = tenantId, scope = AccessScope.None)) {
            if (!flags.isEnabled("tutoring")) throw NotFoundException("Tenant", b.tenantCode)
            signup.verifyOtp(b.challengeId, b.code.trim(), "SIGNUP")
        }
        if (!PHONE.matches(phone)) throw DomainException("phone-required", "Sign up with a mobile number")
        return tx.inContext(RequestContext(tenantId = tenantId, scope = AccessScope.None)) {
            val today = calendar.today()
            if (!b.birthDate.isBefore(today.minusYears(MIN_AGE).plusDays(1)) || b.birthDate.isBefore(today.minusYears(100))) {
                throw DomainException("invalid-birth-date", "Check the birth date")
            }
            val minor = b.birthDate.plusYears(18).isAfter(today)
            val guardianPhone = b.guardianPhone?.trim()?.takeIf { it.isNotEmpty() }
            if (minor) {
                if (guardianPhone == null || !PHONE.matches(guardianPhone)) throw DomainException("guardian-phone-required", "A learner under 18 needs a guardian's mobile number")
                if (guardianPhone == phone) throw DomainException("guardian-phone-required", "The guardian's number must differ from the learner's")
            }
            val exists = jdbc.queryForObject("select count(*) from booking.external_learner where phone_e164 = ? and deleted_at is null", Int::class.java, phone) ?: 0
            if (exists > 0) throw ConflictException("already-registered", "This number is already registered; sign in with it")
            val branch = tenancy.branches().firstOrNull()?.id ?: throw DomainException("no-branch", "The institution has no branch yet")
            val learnerId = Ids.newId()
            val userId = identity.ensureUser(EnsureUser(name, phone = phone, locale = b.locale ?: "ar", personType = PersonType.EXTERNAL_LEARNER, personId = learnerId))
            identity.grantSystemRole(userId, "external-learner", ScopeType.SELF, learnerId)
            val now = ts(calendar.now())
            val challenge = if (minor) signup.sendOtp(guardianPhone!!, "SIGNUP", b.locale ?: "ar") else null
            jdbc.update(
                """insert into booking.external_learner(id, tenant_id, user_id, full_name, phone_e164, birth_date, home_branch_id, guardian_phone, guardian_challenge_id,
                     consent_requested_at, created_at, created_by, updated_at, updated_by) values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)""",
                learnerId, tenantId, userId, name, phone, java.sql.Date.valueOf(b.birthDate), branch, if (minor) guardianPhone else null, challenge,
                if (minor) now else null, now, userId, now, userId,
            )
            audit.record("tutoring.learner.register", "ExternalLearner", learnerId, after = mapOf("minor" to minor))
            signup.issueTokens(userId, device, ip)
        }
    }

    private fun me(): ExternalLearnerRow {
        val self = (TaallamContext.require().scope as? AccessScope.Self)?.personId ?: throw NotFoundException("ExternalLearner", "me")
        return access.external(self) ?: throw NotFoundException("ExternalLearner", self)
    }

    @Transactional(readOnly = true)
    fun profile(): LearnerProfileDto = profile(me())

    private fun profile(l: ExternalLearnerRow) = LearnerProfileDto(
        l.id, l.fullName, l.phone, l.birthDate, l.isMinor(calendar.today()), consentState(l), l.guardianPhone?.let { mask(it) },
    )

    private fun mask(phone: String) = phone.take(4) + "•".repeat((phone.length - 7).coerceAtLeast(0)) + phone.takeLast(3)

    fun consentState(l: ExternalLearnerRow): String = when {
        !l.isMinor(calendar.today()) -> "NOT_NEEDED"
        l.guardianConsentId != null && signup.hasConsent(l.userId, "TUTORING") -> "GIVEN"
        else -> "PENDING"
    }

    /** The learner enters the code their guardian received; that records the guardian's consent. */
    fun confirmConsent(b: ConsentCodeBody): LearnerProfileDto {
        val l = me()
        if (!l.isMinor(calendar.today())) throw DomainException("consent-not-needed", "Adults do not need a guardian's consent")
        if (consentState(l) == "GIVEN") return profile(l)
        val challenge = l.guardianChallengeId ?: throw DomainException("consent-code-missing", "Ask for a new code for your guardian")
        // Record the attempt even if the code is wrong, so a guessed code burns the challenge's attempts.
        val phone = tx.newTransaction { signup.verifyOtp(challenge, b.code.trim(), "SIGNUP") }
        if (phone != l.guardianPhone) throw DomainException("consent-code-missing", "Ask for a new code for your guardian")
        val guardian = identity.ensureUser(EnsureUser("ولي أمر ${l.fullName}", phone = phone, locale = "ar"))
        val consent = signup.recordConsent(l.userId, guardian, "TUTORING", CONSENT_POLICY)
        jdbc.update(
            "update booking.external_learner set guardian_user_id = ?, guardian_consent_id = ?, guardian_challenge_id = null, version = version + 1, updated_at = ?, updated_by = ? where id = ?",
            guardian, consent, ts(calendar.now()), l.userId, l.id,
        )
        audit.record("tutoring.learner.guardian-consent", "ExternalLearner", l.id, after = mapOf("consent" to consent))
        return profile(access.external(l.id)!!)
    }

    fun resendConsent(): LearnerProfileDto {
        val l = me()
        if (!l.isMinor(calendar.today())) throw DomainException("consent-not-needed", "Adults do not need a guardian's consent")
        if (consentState(l) == "GIVEN") return profile(l)
        val phone = l.guardianPhone ?: throw DomainException("guardian-phone-required", "No guardian number on file")
        val challenge = signup.sendOtp(phone, "SIGNUP", TaallamContext.require().locale.language)
        jdbc.update(
            "update booking.external_learner set guardian_challenge_id = ?, consent_requested_at = ?, version = version + 1, updated_at = ? where id = ?",
            challenge, ts(calendar.now()), ts(calendar.now()), l.id,
        )
        return profile(l)
    }
}
