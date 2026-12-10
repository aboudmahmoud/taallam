package app.taallam

import app.taallam.platform.idempotency.IdempotencyFilter
import app.taallam.platform.security.ContextPopulatingFilter
import app.taallam.platform.security.ContextResolver
import app.taallam.platform.security.SupportAccessResolver
import app.taallam.platform.security.TenantCodeResolver
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.http.HttpStatus
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.security.config.annotation.web.builders.HttpSecurity
import org.springframework.security.config.http.SessionCreationPolicy
import org.springframework.security.oauth2.server.resource.web.authentication.BearerTokenAuthenticationFilter
import org.springframework.security.web.SecurityFilterChain
import org.springframework.security.web.authentication.HttpStatusEntryPoint
import org.springframework.web.cors.CorsConfiguration
import org.springframework.web.cors.UrlBasedCorsConfigurationSource

/**
 * Stateless bearer-token security. Authentication is done by the resource server (JWT); authorization is done per
 * handler by @RequiresPermission (PermissionInterceptor) plus data scoping and RLS.
 */
@Configuration(proxyBeanMethods = false)
class SecurityConfig {

    @Bean
    fun securityFilterChain(
        http: HttpSecurity,
        contextResolver: ContextResolver,
        tenantCodeResolver: TenantCodeResolver,
        supportAccess: SupportAccessResolver,
        jdbc: JdbcTemplate,
        @Value("\${taallam.cors.allowed-origins:http://localhost:5173}") origins: List<String>,
    ): SecurityFilterChain {
        http
            .csrf { it.disable() }
            .cors { it.configurationSource(corsSource(origins)) }
            .sessionManagement { it.sessionCreationPolicy(SessionCreationPolicy.STATELESS) }
            .authorizeHttpRequests { it.anyRequest().permitAll() }
            .oauth2ResourceServer { rs -> rs.jwt { }.authenticationEntryPoint(HttpStatusEntryPoint(HttpStatus.UNAUTHORIZED)) }
            .exceptionHandling { it.authenticationEntryPoint(HttpStatusEntryPoint(HttpStatus.UNAUTHORIZED)) }
            .headers { h ->
                h.contentSecurityPolicy { it.policyDirectives("default-src 'none'; frame-ancestors 'none'") }
                h.httpStrictTransportSecurity { it.includeSubDomains(true).maxAgeInSeconds(31_536_000) }
            }
            .addFilterAfter(ContextPopulatingFilter(contextResolver, tenantCodeResolver, supportAccess), BearerTokenAuthenticationFilter::class.java)
            .addFilterAfter(IdempotencyFilter(jdbc), ContextPopulatingFilter::class.java)
        return http.build()
    }

    private fun corsSource(origins: List<String>) = UrlBasedCorsConfigurationSource().apply {
        registerCorsConfiguration(
            "/**",
            CorsConfiguration().apply {
                allowedOriginPatterns = origins
                allowedMethods = listOf("GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS")
                allowedHeaders = listOf("Authorization", "Content-Type", "If-Match", "Idempotency-Key", "Accept-Language", "X-Tenant-Code", "X-Request-Id", "X-Device-Id")
                exposedHeaders = listOf("ETag", "X-Request-Id", "Location", "X-Report-Cards", "X-Missing-Students")
                maxAge = 3600
            },
        )
    }
}
