package app.taallam.notification.internal

import app.taallam.identity.IdentityApi
import app.taallam.identity.OtpSender
import app.taallam.notification.PushGateway
import app.taallam.notification.SmsGateway
import app.taallam.platform.RunMode
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.tenancy.TenancyApi
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import org.springframework.jdbc.core.JdbcTemplate
import tools.jackson.databind.json.JsonMapper
import java.nio.file.Path
import java.time.Clock
import java.util.concurrent.ExecutorService
import java.util.concurrent.Executors

/**
 * Channel adapters. Push goes through FCM when `taallam.push.fcm.project-id` and `taallam.push.fcm.credentials-file`
 * are set (the key file lives outside the repository); otherwise it is logged. No SMS provider is chosen yet (question Q3 in
 * docs/PROGRESS.md): messages are written to the log, except in production, where a one-time code in a log would let its
 * readers sign in as anyone. There the messages fail until a provider exists, or until `taallam.notification.sms=log` asks for it.
 */
@Configuration(proxyBeanMethods = false)
class NotificationConfig {
    @Bean
    fun pushGateway(
        @Value("\${taallam.push.fcm.project-id:}") projectId: String,
        @Value("\${taallam.push.fcm.credentials-file:}") credentials: String,
        json: JsonMapper,
        clock: Clock,
    ): PushGateway = if (projectId.isNotBlank() && credentials.isNotBlank()) FcmPushGateway(projectId, Path.of(credentials), json, clock) else LoggingPushGateway()

    @Bean
    fun smsGateway(mode: RunMode, @Value("\${taallam.notification.sms:}") channel: String): SmsGateway = when {
        channel == "log" || (channel.isBlank() && !mode.guarded) -> LoggingSmsGateway()
        channel.isBlank() -> MissingSmsGateway()
        else -> error("taallam.notification.sms is '$channel'; only 'log' exists until an SMS provider is chosen")
    }

    @Bean
    fun otpSender(sms: SmsGateway): OtpSender = SmsOtpSender(sms)

    @Bean(destroyMethod = "shutdown")
    fun notificationExecutor(): ExecutorService = Executors.newVirtualThreadPerTaskExecutor()

    @Bean
    fun deliveryDispatcher(
        jdbc: JdbcTemplate, tx: TenantTransactions, push: PushGateway, sms: SmsGateway, identity: IdentityApi, tenancy: TenancyApi, clock: Clock,
        notificationExecutor: ExecutorService,
    ) = DeliveryDispatcher(jdbc, tx, push, sms, identity, tenancy, notificationExecutor, clock)
}
