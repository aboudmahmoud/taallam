package app.taallam.ai.internal

import app.taallam.ai.AiAnswer
import app.taallam.ai.AiApi
import app.taallam.ai.AiRefusedException
import app.taallam.ai.AiRequest
import app.taallam.ai.AiUnavailableException
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.platform.security.RequiresFeature
import app.taallam.platform.security.RequiresPermission
import org.slf4j.LoggerFactory
import org.springframework.http.HttpStatus
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import org.springframework.web.bind.annotation.DeleteMapping
import org.springframework.web.bind.annotation.GetMapping
import org.springframework.web.bind.annotation.PutMapping
import org.springframework.web.bind.annotation.RequestBody
import org.springframework.web.bind.annotation.RequestMapping
import org.springframework.web.bind.annotation.ResponseStatus
import org.springframework.web.bind.annotation.RestController
import java.sql.Timestamp
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.util.UUID

/** [termsVersion] is the version of the data processing terms in force; [accepted] says whether the institution agreed to it. */
data class AiSettingsDto(
    val configured: Boolean, val termsVersion: String, val accepted: Boolean, val acceptedAt: Instant?, val dailyLimit: Int, val usedToday: Int,
)

data class AiAgreementBody(val termsVersion: String, val dailyLimit: Int? = null)

@Service
class AiService(
    private val holder: AiModelHolder, private val jdbc: JdbcTemplate, private val tx: TenantTransactions, private val clock: Clock, private val audit: AuditTrail,
) : AiApi {
    private val log = LoggerFactory.getLogger(javaClass)

    private data class Agreement(val version: String, val at: Instant, val limit: Int)

    private fun agreement(): Agreement? =
        jdbc.query("select terms_version, accepted_at, daily_limit from ai.agreement", { rs, _ -> Agreement(rs.getString(1), rs.getTimestamp(2).toInstant(), rs.getInt(3)) }).firstOrNull()

    /** Requests in the last 24 hours. */
    private fun used(): Int = jdbc.queryForObject("select count(*) from ai.request_log where at > ?", Int::class.java, Timestamp.from(clock.instant().minus(Duration.ofHours(24))))!!

    @Transactional(readOnly = true)
    fun settings(): AiSettingsDto = agreement().let { a -> AiSettingsDto(holder.model != null, TERMS_VERSION, a?.version == TERMS_VERSION, a?.at, a?.limit ?: DEFAULT_LIMIT, used()) }

    /** The institution's owner accepts the terms: lesson titles and objectives may be sent to the AI provider, personal data never. */
    @Transactional
    fun accept(b: AiAgreementBody): AiSettingsDto {
        if (b.termsVersion != TERMS_VERSION) throw DomainException("terms-outdated", "Read and accept the current terms", mapOf("termsVersion" to TERMS_VERSION))
        val limit = b.dailyLimit ?: agreement()?.limit ?: DEFAULT_LIMIT
        if (limit !in 1..1000) throw DomainException("invalid-limit", "The daily limit is 1 to 1000")
        val ctx = TaallamContext.require()
        jdbc.update(
            """insert into ai.agreement (tenant_id, terms_version, accepted_by, accepted_at, daily_limit) values (?, ?, ?, ?, ?)
               on conflict (tenant_id) do update set terms_version = excluded.terms_version, accepted_by = excluded.accepted_by, accepted_at = excluded.accepted_at, daily_limit = excluded.daily_limit""",
            ctx.requireTenant(), TERMS_VERSION, ctx.requireUser(), Timestamp.from(clock.instant()), limit,
        )
        audit.record("ai.agreement.accept", "AiAgreement", ctx.requireTenant(), after = mapOf("termsVersion" to TERMS_VERSION, "dailyLimit" to limit))
        return settings()
    }

    @Transactional
    fun withdraw() {
        if (jdbc.update("delete from ai.agreement") > 0) audit.record("ai.agreement.withdraw", "AiAgreement", TaallamContext.require().requireTenant())
    }

    @Transactional
    override fun requireAvailable() {
        if (holder.model == null) throw DomainException("ai-not-configured", "AI is not set up on this server")
        val a = agreement()
        if (a?.version != TERMS_VERSION) throw DomainException("ai-agreement-required", "The institution must accept the AI data processing terms first")
        if (used() >= a.limit) throw DomainException("ai-daily-limit", "Today's AI requests are used up", mapOf("limit" to a.limit))
    }

    override fun generate(request: AiRequest): AiAnswer {
        val id = Ids.newId()
        val ctx = TaallamContext.require()
        tx.newTransaction {
            // One at a time per institution while counting, so parallel requests cannot pass the limit together.
            jdbc.query("select pg_advisory_xact_lock(hashtextextended(?, 0))", { _ -> }, "ai:${ctx.requireTenant()}")
            requireAvailable()
            jdbc.update("insert into ai.request_log (id, tenant_id, purpose, user_id, status, at) values (?, ?, ?, ?, 'RUNNING', ?)", id, ctx.requireTenant(), request.purpose, ctx.userId, Timestamp.from(clock.instant()))
        }
        try {
            val answer = holder.model!!.generate(request.instructions, PiiScrubber.clean(request.prompt), request.schema)
            finish(id, "SUCCEEDED", answer)
            return answer
        } catch (e: AiRefusedException) {
            finish(id, "REFUSED", null)
            throw e
        } catch (e: AiUnavailableException) {
            log.warn("AI request {} failed", id, e)
            finish(id, "FAILED", null)
            throw DomainException("ai-unavailable", "The AI service did not answer. Try again later")
        }
    }

    private fun finish(id: UUID, status: String, answer: AiAnswer?) {
        tx.newTransaction {
            jdbc.update("update ai.request_log set status = ?, model = ?, input_tokens = ?, output_tokens = ? where id = ?", status, answer?.model, answer?.inputTokens ?: 0L, answer?.outputTokens ?: 0L, id)
        }
    }

    companion object {
        const val TERMS_VERSION = "2026-12"
        private const val DEFAULT_LIMIT = 50
    }
}

/** The institution's agreement to AI processing (C6). */
@RestController
@RequestMapping("/api/v1/ai")
@RequiresFeature("ai")
class AiController(private val service: AiService) {
    @GetMapping("/settings")
    @RequiresPermission("questions:question:ai-generate")
    fun settings(): AiSettingsDto = service.settings()

    @PutMapping("/settings")
    @RequiresPermission("tenancy:settings:update")
    fun accept(@RequestBody b: AiAgreementBody): AiSettingsDto = service.accept(b)

    @DeleteMapping("/settings")
    @RequiresPermission("tenancy:settings:update")
    @ResponseStatus(HttpStatus.NO_CONTENT)
    fun withdraw() = service.withdraw()
}
