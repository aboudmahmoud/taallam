package app.taallam.platform.outbox

import org.springframework.boot.autoconfigure.condition.ConditionalOnProperty
import org.springframework.context.ApplicationEventPublisher
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.scheduling.annotation.EnableScheduling
import org.springframework.transaction.PlatformTransactionManager
import org.springframework.transaction.support.TransactionTemplate
import tools.jackson.databind.json.JsonMapper

@Configuration(proxyBeanMethods = false)
@EnableScheduling
class OutboxConfig {
    @Bean
    fun outboxWriter(jdbc: JdbcTemplate, json: JsonMapper) = OutboxWriter(jdbc, json)

    @Bean
    fun consumedEvents(jdbc: JdbcTemplate) = ConsumedEvents(jdbc)

    @Bean
    fun delayedEvents(jdbc: JdbcTemplate, json: JsonMapper) = DelayedEvents(jdbc, json)

    @Bean
    @ConditionalOnProperty(name = ["taallam.outbox.relay-enabled"], havingValue = "true", matchIfMissing = true)
    fun delayedEventRelay(jdbc: JdbcTemplate, txm: PlatformTransactionManager, clock: java.time.Clock) =
        DelayedEventRelay(jdbc, TransactionTemplate(txm), clock)

    @Bean
    fun inProcessTransport(publisher: ApplicationEventPublisher) = InProcessTransport(publisher)

    @Bean
    @ConditionalOnProperty(name = ["taallam.outbox.relay-enabled"], havingValue = "true", matchIfMissing = true)
    fun outboxRelay(jdbc: JdbcTemplate, txm: PlatformTransactionManager, transports: List<OutboxTransport>) =
        OutboxRelay(jdbc, TransactionTemplate(txm), transports)
}
