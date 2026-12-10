package app.taallam.platform.crypto

import app.taallam.platform.RunMode
import org.slf4j.LoggerFactory
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import java.time.Clock

@Configuration(proxyBeanMethods = false)
class CoreBeans {
    @Bean
    fun clock(): Clock = Clock.systemUTC()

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
