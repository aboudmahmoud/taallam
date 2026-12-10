package app.taallam.notification

import java.util.UUID

/** Contract enum Notification.category. */
enum class NotificationCategory { ATTENDANCE, GRADES, HOMEWORK, FINANCE, APPEALS, SCHEDULE, ANNOUNCEMENT, CHAT, SYSTEM, NURSERY, TUTORING, SUPPORT }

enum class NotificationChannel { PUSH, IN_APP, EMAIL, SMS, WHATSAPP }

enum class NotificationPriority { NORMAL, CRITICAL }

/**
 * Something to tell [userIds]. [eventKey] selects the templates (per channel and the recipient's language); [variables]
 * fill them (`{{student.name}}`). [dedupKey] makes a repeated request for the same recipient a no-op.
 */
data class NotificationRequest(
    val userIds: Collection<UUID>,
    val eventKey: String,
    val category: NotificationCategory,
    val variables: Map<String, String>,
    val dedupKey: String,
    val deepLink: String? = null,
    val priority: NotificationPriority = NotificationPriority.NORMAL,
    val payload: Map<String, Any?> = emptyMap(),
    /** Used in addition to the reader's own channels, when the sender asked for them. */
    val extraChannels: Set<NotificationChannel> = emptySet(),
)

/** Public interface of the notification module (M25). Must be called inside a transaction of the tenant. */
interface NotificationApi {
    /** Stores the in-app notifications and queues push/SMS deliveries, which are sent after the transaction commits. Returns how many were new. */
    fun notify(request: NotificationRequest): Int
}

data class PushMessage(val token: String, val title: String, val body: String, val data: Map<String, String>, val critical: Boolean)

sealed interface SendResult {
    data class Sent(val provider: String, val providerMessageId: String?) : SendResult

    /** The destination will never work again (uninstalled app, bad token): it is dropped. */
    data class InvalidDestination(val reason: String) : SendResult

    /** Temporary failure: retried with back-off. */
    data class Failed(val reason: String) : SendResult
}

/** Push channel port (R25.1): FCM in production, a logging adapter in development. */
fun interface PushGateway {
    fun send(message: PushMessage): SendResult
}

/** SMS channel port (R25.1). */
fun interface SmsGateway {
    fun send(phoneE164: String, text: String): SendResult
}
