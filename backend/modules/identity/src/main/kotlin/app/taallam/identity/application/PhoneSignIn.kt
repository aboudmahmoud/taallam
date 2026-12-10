package app.taallam.identity.application

import app.taallam.identity.OtpSender
import app.taallam.identity.domain.OtpChallenge
import app.taallam.identity.domain.OtpPurpose
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.platform.RunMode
import app.taallam.platform.context.RequestContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.springframework.jdbc.core.JdbcTemplate
import java.security.MessageDigest
import java.security.SecureRandom
import java.sql.Timestamp
import java.time.Clock
import java.time.Duration
import java.util.UUID

/** Whose app is signing in. Someone with several roles (a teacher who is also a parent) starts in the one the app is for. */
enum class Audience(val roleKeys: Set<String>) {
    STUDENT(setOf("student", "external-learner")),
    PARENT(setOf("parent")),
}

/**
 * Sign-in for the student and parent apps (ADR-0025): the person proves the phone first, and only then learns which
 * institutions have an account for it. Nothing about accounts is told before the code is right.
 */
open class PhoneSignIn(
    private val auth: AuthService, private val tenancy: TenancyApi, private val jdbc: JdbcTemplate, private val tx: TenantTransactions,
    private val sender: OtpSender, private val clock: Clock, private val mode: RunMode,
) {
    private val random = SecureRandom()
    private val nowhere = RequestContext(tenantId = null)

    open fun requestCode(phone: String, locale: String): OtpIssued {
        require(Regex("^\\+[1-9][0-9]{7,14}$").matches(phone)) { "phone must be in E.164 form" }
        val now = clock.instant()
        val code = (random.nextInt(900_000) + 100_000).toString()
        val id = Ids.newId()
        val expires = now.plus(TTL)
        val institutions = tx.inContext(nowhere) {
            jdbc.update("delete from identity.phone_challenge where phone_e164 = ? and created_at < ?", phone, Timestamp.from(now.minus(Duration.ofDays(1))))
            val recent = jdbc.queryForObject("select count(*) from identity.phone_challenge where phone_e164 = ? and created_at > ?", Long::class.java, phone, Timestamp.from(now.minus(Duration.ofHours(1)))) ?: 0
            if (mode.guarded && recent >= PER_HOUR) throw DomainException("rate-limited", "Too many codes requested; try again later")
            jdbc.update(
                "insert into identity.phone_challenge (id, phone_e164, code_hash, created_at, expires_at) values (?, ?, ?, ?, ?)",
                id, phone, AuthService.sha256(code), Timestamp.from(now), Timestamp.from(expires),
            )
            directory(phone)
        }
        // The answer is the same for an unknown number: it only never receives a code.
        val known = institutions.firstOrNull { open(it.first) }
        if (known != null) tx.inContext(RequestContext(tenantId = known.first)) { sender.send(phone, code, OtpPurpose.LOGIN.name, locale) }
        return if (mode.guarded) OtpIssued(id, expires, RESEND_SECONDS) else OtpIssued(id, expires, 0, code.takeIf { known != null })
    }

    /** The accounts of the proven phone that [audience]'s app may open. The code stays good for choosing one of them. */
    open fun accounts(challengeId: UUID, code: String, audience: Audience?): List<QuickAccount> {
        val phone = prove(challengeId, code, consume = false)
        return tx.inContext(nowhere) { directory(phone) }.filter { open(it.first) }.mapNotNull { (tenant, user) -> auth.accountIn(tenant, user, audience) }
    }

    open fun signIn(challengeId: UUID, code: String, tenantCode: String, userId: UUID, audience: Audience?, device: DeviceInfo): TokenPair {
        val phone = prove(challengeId, code, consume = true)
        val tenantId = tenancy.findTenantIdByCode(tenantCode) ?: throw AuthenticationFailed()
        val own = tx.inContext(nowhere) { directory(phone) }
        if ((tenantId to userId) !in own) throw AuthenticationFailed()
        return auth.loginProven(tenantCode, userId, audience, device)
    }

    /** Counts the attempt first and in its own transaction, so wrong guesses stay counted. */
    private fun prove(challengeId: UUID, code: String, consume: Boolean): String = tx.inContext(nowhere) {
        val now = Timestamp.from(clock.instant())
        val row = jdbc.query(
            "update identity.phone_challenge set attempts = attempts + 1 where id = ? and consumed_at is null and expires_at > ? and attempts < ? returning phone_e164, code_hash",
            { rs, _ -> rs.getString(1) to rs.getString(2) }, challengeId, now, OtpChallenge.MAX_ATTEMPTS,
        ).singleOrNull()
        val right = row != null && MessageDigest.isEqual(row.second.toByteArray(), AuthService.sha256(code).toByteArray())
        // A right code is not a guess.
        if (right) jdbc.update("update identity.phone_challenge set attempts = attempts - 1, consumed_at = ? where id = ?", if (consume) now else null, challengeId)
        row?.first?.takeIf { right }
    } ?: throw AuthenticationFailed("otp-invalid", "Invalid or expired code")

    /** Every (institution, account) with this phone. Row-level security shows the rows of this one number only, and only in this transaction. */
    private fun directory(phone: String): List<Pair<UUID, UUID>> {
        val hash = AuthService.sha256(phone)
        jdbc.queryForObject("select set_config('app.phone_lookup', ?, true)", String::class.java, hash)
        return jdbc.query(
            "select tenant_id, user_id from identity.phone_directory where phone_hash = ? order by tenant_id, user_id",
            { rs, _ -> rs.getObject(1, UUID::class.java) to rs.getObject(2, UUID::class.java) }, hash,
        )
    }

    private fun open(tenant: UUID) = tenancy.tenantInfo(tenant)?.status?.let { it !in setOf("SUSPENDED", "ARCHIVED") } ?: false

    companion object {
        private val TTL: Duration = Duration.ofMinutes(5)
        private const val PER_HOUR = 5L
        private const val RESEND_SECONDS = 60
    }
}
