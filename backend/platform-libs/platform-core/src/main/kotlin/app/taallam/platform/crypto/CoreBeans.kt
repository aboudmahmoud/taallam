package app.taallam.platform.crypto

import app.taallam.platform.RunMode
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import java.time.Clock
import java.time.ZoneId

@Configuration(proxyBeanMethods = false)
class CoreBeans {
    /**
     * Instants are the same everywhere; the zone decides which day `LocalDate.now(clock)` is. It is the country's, not the
     * machine's: a role given just after midnight in Cairo must be valid at once, on a server in any zone.
     * Where an institution may have its own zone, the modules use `clock.withZone(...)`.
     */
    @Bean
    fun clock(@Value("\${taallam.time-zone:Africa/Cairo}") zone: String): Clock = Clock.system(ZoneId.of(zone))

    @Bean
    fun runMode(@Value("\${taallam.mode:production}") mode: String): RunMode = RunMode.of(mode).also {
        if (!it.guarded) LoggerFactory.getLogger(CoreBeans::class.java).warn("Running in {} mode: the sign-in is not protected. Never put real people's data here", it)
    }

    @Bean
    fun fieldEncryptor(@Value("\${taallam.security.field-key:}") key: String, mode: RunMode): FieldEncryptor =
        if (key.isNotBlank()) FieldEncryptor(key) else {
            check(!mode.guarded) { "Set TAALLAM_FIELD_KEY (openssl rand -base64 32): without it, encrypted data is lost at the next restart" }
            LoggerFactory.getLogger(CoreBeans::class.java)
                .warn("taallam.security.field-key is not set: using an ephemeral key (development only; encrypted data will not survive restarts)")
            FieldEncryptor(FieldEncryptor.generateKey())
        }
}
