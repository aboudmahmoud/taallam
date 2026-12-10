package app.taallam.identity.infrastructure

import app.taallam.identity.application.AuthService
import app.taallam.identity.application.IdentityContextResolver
import app.taallam.identity.application.IdentityService
import app.taallam.identity.OtpSender
import app.taallam.identity.ScopeDataProvider
import app.taallam.identity.application.TenantProvisioningListener
import app.taallam.identity.application.PhoneSignIn
import app.taallam.identity.application.StudentActivity
import app.taallam.identity.application.TokenService
import app.taallam.platform.RunMode
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.crypto.FieldEncryptor
import app.taallam.platform.outbox.ConsumedEvents
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.springframework.beans.factory.ObjectProvider
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.security.crypto.argon2.Argon2PasswordEncoder
import org.springframework.security.crypto.password.PasswordEncoder
import org.springframework.security.oauth2.jwt.JwtDecoder
import tools.jackson.databind.json.JsonMapper
import java.time.Clock
import java.time.Duration

@Configuration(proxyBeanMethods = false)
class IdentityConfig {
    @Bean
    fun passwordEncoder(): PasswordEncoder = Argon2PasswordEncoder.defaultsForSpringSecurity_v5_8()

    @Bean
    fun tokenService(
        @Value("\${taallam.security.jwt.jwk:}") jwk: String,
        @Value("\${taallam.security.jwt.issuer:https://taallam.app}") issuer: String,
        @Value("\${taallam.security.jwt.access-ttl:PT10M}") ttl: Duration,
        mode: RunMode,
    ): TokenService {
        check(jwk.isNotBlank() || !mode.guarded) { "Set TAALLAM_JWT_JWK to an EC P-256 private key (JWK): without it, everyone is signed out at each restart" }
        return TokenService(jwk, issuer, ttl)
    }

    @Bean
    fun jwtDecoder(tokens: TokenService): JwtDecoder = tokens.decoder

    @Bean
    fun identityContextResolver(
        sessions: SessionRepository, assignments: RoleAssignmentRepository, roles: RoleRepository, users: UserRepository,
        scopeData: ObjectProvider<ScopeDataProvider>, clock: Clock, tenancy: TenancyApi,
    ) = IdentityContextResolver(sessions, assignments, roles, users, scopeData, clock, tenancy)

    @Bean
    fun identityService(
        users: UserRepository, roles: RoleRepository, assignments: RoleAssignmentRepository, consents: ConsentRepository,
        encoder: PasswordEncoder, encryptor: FieldEncryptor, audit: AuditTrail, resolver: IdentityContextResolver, tenancy: TenancyApi, clock: Clock,
    ) = IdentityService(users, roles, assignments, consents, encoder, encryptor, audit, resolver, tenancy, clock)

    @Bean
    fun authService(
        tenancy: TenancyApi, users: UserRepository, roles: RoleRepository, assignments: RoleAssignmentRepository,
        sessions: SessionRepository, refresh: RefreshTokenRepository, otps: OtpRepository, encoder: PasswordEncoder,
        tokens: TokenService, otpSender: OtpSender, audit: AuditTrail, encryptor: FieldEncryptor, clock: Clock,
        tx: TenantTransactions, activity: StudentActivity, mode: RunMode, @Value("\${taallam.stage.tenants:}") stageTenants: List<String>,
    ) = AuthService(
        tenancy, users, roles, assignments, sessions, refresh, otps, encoder, tokens,
        otpSender, audit, encryptor, clock, tx, activity, mode, stageTenants,
    )

    @Bean
    fun phoneSignIn(auth: AuthService, tenancy: TenancyApi, jdbc: JdbcTemplate, tx: TenantTransactions, sender: OtpSender, clock: Clock, mode: RunMode) =
        PhoneSignIn(auth, tenancy, jdbc, tx, sender, clock, mode)

    @Bean
    fun studentActivity(jdbc: JdbcTemplate, outbox: OutboxWriter, tenancy: TenancyApi) = StudentActivity(jdbc, outbox, tenancy)

    @Bean
    fun tenantProvisioningListener(identity: IdentityService, consumed: ConsumedEvents, json: JsonMapper, tx: TenantTransactions) =
        TenantProvisioningListener(identity, consumed, json, tx)
}

/** Support tokens for the platform console, and the identity module's part of usage metering. */
@org.springframework.stereotype.Component
class IdentityPlatformSupport(private val tokens: TokenService, private val jdbc: JdbcTemplate) : app.taallam.identity.SupportTokens, app.taallam.tenancy.UsageMeter {
    override fun issue(operatorUserId: java.util.UUID, tenantId: java.util.UUID, supportSessionId: java.util.UUID, until: java.time.Instant, now: java.time.Instant) =
        tokens.issueSupportToken(operatorUserId, tenantId, supportSessionId, until, now).let { app.taallam.identity.SupportToken(it.value, it.expiresInSeconds) }

    override fun permissions(): Set<String> = app.taallam.identity.domain.SystemRoles.supportPermissions(app.taallam.identity.api.PermissionCatalog.ALL)

    override fun measure(day: java.time.LocalDate) = mapOf(
        app.taallam.tenancy.UsageMetric.ACTIVE_USERS to (jdbc.queryForObject(
            "select count(distinct user_id) from identity.user_session where last_seen_at >= ?::date and created_at < ?::date + 1", Long::class.java, java.sql.Date.valueOf(day), java.sql.Date.valueOf(day),
        ) ?: 0L),
    )
}
