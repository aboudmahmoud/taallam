package app.taallam.identity.application

import app.taallam.identity.IdentitySignup
import app.taallam.identity.IssuedTokens
import app.taallam.identity.domain.Consent
import app.taallam.identity.domain.ConsentPurpose
import app.taallam.identity.domain.OtpPurpose
import app.taallam.identity.infrastructure.ConsentRepository
import app.taallam.kernel.DomainException
import app.taallam.platform.audit.AuditTrail
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Propagation
import org.springframework.transaction.annotation.Transactional
import java.util.UUID

@Service
@Transactional(propagation = Propagation.MANDATORY)
class IdentitySignupService(
    private val auth: AuthService,
    private val consents: ConsentRepository,
    private val audit: AuditTrail,
) : IdentitySignup {
    private fun otpPurpose(p: String) = runCatching { OtpPurpose.valueOf(p) }.getOrElse { throw DomainException("invalid-purpose", "Unknown purpose $p") }

    private fun consentPurpose(p: String) = runCatching { ConsentPurpose.valueOf(p) }.getOrElse { throw DomainException("invalid-purpose", "Unknown purpose $p") }

    override fun sendOtp(destination: String, purpose: String, locale: String): UUID = auth.issueOtp(destination, otpPurpose(purpose), locale).challengeId

    override fun verifyOtp(challengeId: UUID, code: String, purpose: String): String = auth.verifyOtp(challengeId, code, otpPurpose(purpose))

    override fun issueTokens(userId: UUID, deviceName: String?, ip: String?): IssuedTokens =
        auth.issueInTenant(userId, DeviceInfo(null, deviceName, ip)).let { IssuedTokens(it.accessToken, it.refreshToken, it.expiresIn, it.tokenType) }

    override fun recordConsent(subjectUserId: UUID, grantedByUserId: UUID, purpose: String, policyVersion: String): UUID {
        val c = consents.save(Consent(subjectUserId, grantedByUserId, consentPurpose(purpose), policyVersion))
        audit.record("consent.granted", "Consent", c.id, after = mapOf("subject" to subjectUserId, "grantedBy" to grantedByUserId, "purpose" to purpose))
        return c.id
    }

    @Transactional(propagation = Propagation.MANDATORY, readOnly = true)
    override fun hasConsent(subjectUserId: UUID, purpose: String): Boolean {
        val p = consentPurpose(purpose)
        return consents.findAllBySubjectUserIdOrderByGrantedAtDesc(subjectUserId).any { it.purpose == p && it.revokedAt == null }
    }
}
