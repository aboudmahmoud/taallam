package app.taallam.identity.application

import com.nimbusds.jose.JWSAlgorithm
import com.nimbusds.jose.jwk.Curve
import com.nimbusds.jose.jwk.ECKey
import com.nimbusds.jose.jwk.JWKSet
import com.nimbusds.jose.jwk.gen.ECKeyGenerator
import com.nimbusds.jose.jwk.source.ImmutableJWKSet
import com.nimbusds.jose.proc.JWSVerificationKeySelector
import com.nimbusds.jose.proc.SecurityContext
import com.nimbusds.jwt.proc.DefaultJWTProcessor
import org.slf4j.LoggerFactory
import org.springframework.security.oauth2.jose.jws.SignatureAlgorithm
import org.springframework.security.oauth2.jwt.JwsHeader
import org.springframework.security.oauth2.jwt.JwtClaimsSet
import org.springframework.security.oauth2.jwt.JwtDecoder
import org.springframework.security.oauth2.jwt.JwtEncoderParameters
import org.springframework.security.oauth2.jwt.JwtValidators
import org.springframework.security.oauth2.jwt.NimbusJwtDecoder
import org.springframework.security.oauth2.jwt.NimbusJwtEncoder
import java.time.Duration
import java.time.Instant
import java.util.UUID

/**
 * Issues and verifies ES256 access tokens (ADR-0004, ADR-0013). The signing key is a JWK (JSON) supplied by configuration;
 * when absent an ephemeral key is generated, which is acceptable only for development and tests.
 */
class TokenService(jwkJson: String?, private val issuer: String, private val accessTtl: Duration) {
    private val log = LoggerFactory.getLogger(javaClass)

    private val key: ECKey = if (!jwkJson.isNullOrBlank()) ECKey.parse(jwkJson) else {
        log.warn("No taallam.security.jwt.jwk configured: generating an ephemeral signing key (development only)")
        ECKeyGenerator(Curve.P_256).keyID(UUID.randomUUID().toString()).generate()
    }

    private val jwkSet = JWKSet(key)
    private val encoder = NimbusJwtEncoder(ImmutableJWKSet<SecurityContext>(jwkSet))

    val decoder: JwtDecoder = run {
        val processor = DefaultJWTProcessor<SecurityContext>()
        processor.jwsKeySelector = JWSVerificationKeySelector(JWSAlgorithm.ES256, ImmutableJWKSet(JWKSet(key.toPublicJWK())))
        NimbusJwtDecoder(processor).apply { setJwtValidator(JwtValidators.createDefaultWithIssuer(issuer)) }
    }

    /** Public keys for `/.well-known/jwks.json`. */
    fun publicJwks(): Map<String, Any> = jwkSet.toPublicJWKSet().toJSONObject()

    fun issueAccessToken(userId: UUID, tenantId: UUID, assignmentId: UUID?, sessionId: UUID, amr: List<String>, now: Instant = Instant.now()): IssuedToken {
        val expires = now.plus(accessTtl)
        val claims = JwtClaimsSet.builder()
            .issuer(issuer)
            .subject(userId.toString())
            .audience(listOf("taallam-api"))
            .issuedAt(now)
            .expiresAt(expires)
            .id(UUID.randomUUID().toString())
            .claim("tid", tenantId.toString())
            .claim("sid", sessionId.toString())
            .claim("amr", amr)
            .apply { if (assignmentId != null) claim("ctx", assignmentId.toString()) }
            .build()
        val header = JwsHeader.with(SignatureAlgorithm.ES256).keyId(key.keyID).build()
        return IssuedToken(encoder.encode(JwtEncoderParameters.from(header, claims)).tokenValue, accessTtl.seconds)
    }

    /** A token for an operator inside a consenting tenant: bound to the support session, never outliving it, and not renewable. */
    fun issueSupportToken(operatorUserId: UUID, tenantId: UUID, supportSessionId: UUID, until: Instant, now: Instant): IssuedToken {
        val expires = minOf(now.plus(accessTtl), until)
        val claims = JwtClaimsSet.builder()
            .issuer(issuer).subject(operatorUserId.toString()).audience(listOf("taallam-api"))
            .issuedAt(now).expiresAt(expires).id(UUID.randomUUID().toString())
            .claim("tid", tenantId.toString()).claim("ssid", supportSessionId.toString()).claim("amr", listOf("support"))
            .build()
        val header = JwsHeader.with(SignatureAlgorithm.ES256).keyId(key.keyID).build()
        return IssuedToken(encoder.encode(JwtEncoderParameters.from(header, claims)).tokenValue, Duration.between(now, expires).seconds)
    }

    data class IssuedToken(val value: String, val expiresInSeconds: Long)
}
