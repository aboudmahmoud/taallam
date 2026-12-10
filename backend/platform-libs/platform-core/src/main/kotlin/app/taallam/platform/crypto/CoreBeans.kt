package app.taallam.platform.crypto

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
    fun fieldEncryptor(@Value("\${taallam.security.field-key:}") key: String): FieldEncryptor =
        if (key.isNotBlank()) FieldEncryptor(key) else {
            LoggerFactory.getLogger(CoreBeans::class.java)
                .warn("taallam.security.field-key is not set: using an ephemeral key (development only; encrypted data will not survive restarts)")
            FieldEncryptor(FieldEncryptor.generateKey())
        }
}
