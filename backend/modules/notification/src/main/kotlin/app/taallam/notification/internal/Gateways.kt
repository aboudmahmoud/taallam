package app.taallam.notification.internal

import app.taallam.notification.PushGateway
import app.taallam.notification.PushMessage
import app.taallam.notification.SendResult
import app.taallam.identity.OtpSender
import app.taallam.notification.SmsGateway
import org.slf4j.LoggerFactory
import tools.jackson.databind.json.JsonMapper
import java.net.URI
import java.net.URLEncoder
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.nio.charset.StandardCharsets
import java.nio.file.Files
import java.nio.file.Path
import java.security.KeyFactory
import java.security.Signature
import java.security.interfaces.RSAPrivateKey
import java.security.spec.PKCS8EncodedKeySpec
import java.time.Clock
import java.time.Duration
import java.time.Instant
import java.util.Base64

/** Development adapter: logs that a push would be sent. Tokens are not logged in full. */
class LoggingPushGateway : PushGateway {
    private val log = LoggerFactory.getLogger(javaClass)

    override fun send(message: PushMessage): SendResult {
        log.info("[push] to …{}: {} — {}", message.token.takeLast(6), message.title, message.body)
        return SendResult.Sent("log", null)
    }
}

/** Development adapter: logs that an SMS would be sent, with the number masked (minors' guardians, Law 151/2020). */
class LoggingSmsGateway : SmsGateway {
    private val log = LoggerFactory.getLogger(javaClass)

    override fun send(phoneE164: String, text: String): SendResult {
        log.info("[sms] to {}: {}", phoneE164.take(4) + "*".repeat((phoneE164.length - 7).coerceAtLeast(0)) + phoneE164.takeLast(3), text)
        return SendResult.Sent("log", null)
    }
}

/** Production without an SMS provider: nothing is sent, and the text (which may hold a one-time code) is not written anywhere. */
class MissingSmsGateway : SmsGateway {
    init {
        LoggerFactory.getLogger(javaClass).error("No SMS provider is configured: nobody can sign in with a code, and guardians without the app get no messages")
    }

    override fun send(phoneE164: String, text: String): SendResult = SendResult.Failed("no SMS provider is configured")
}

/** One-time codes by SMS, through the same gateway as every other message. A code is worthless after minutes, so a failure is not retried: the person asks again. */
class SmsOtpSender(private val sms: SmsGateway) : OtpSender {
    private val log = LoggerFactory.getLogger(javaClass)

    override fun send(destination: String, code: String, purpose: String, locale: String) {
        if (!destination.startsWith("+")) { log.error("No channel delivers one-time codes to this kind of address ({})", purpose); return }
        val text = when {
            purpose == "PICKUP" && locale == "en" -> "Ta'allam: the pickup code is $code. Show it only to the nursery."
            purpose == "PICKUP" -> "تعلّم: رمز استلام الطفل هو $code. أظهره لموظف الحضانة فقط."
            locale == "en" -> "Ta'allam: your code is $code. Do not share it with anyone."
            else -> "تعلّم: رمز التحقق هو $code. لا تشاركه مع أحد."
        }
        val result = sms.send(destination, text)
        if (result !is SendResult.Sent) log.warn("A one-time code ({}) was not sent: {}", purpose, result)
    }
}

/**
 * Firebase Cloud Messaging HTTP v1. Authenticates with a service account (JSON key file outside the repository, path
 * from configuration): signs a JWT with the account's RSA key, exchanges it for an OAuth access token at the account's
 * token_uri and caches the token until shortly before it expires.
 */
class FcmPushGateway(
    private val projectId: String,
    credentialsFile: Path,
    private val json: JsonMapper,
    private val clock: Clock,
    private val http: HttpClient = HttpClient.newBuilder().connectTimeout(Duration.ofSeconds(10)).build(),
) : PushGateway {
    private val clientEmail: String
    private val tokenUri: String
    private val key: RSAPrivateKey

    @Volatile private var accessToken: Pair<String, Instant>? = null

    init {
        val account = json.readTree(Files.readString(credentialsFile))
        clientEmail = account.get("client_email").asString()
        tokenUri = account.get("token_uri")?.asString() ?: "https://oauth2.googleapis.com/token"
        val pem = account.get("private_key").asString()
            .replace("-----BEGIN PRIVATE KEY-----", "").replace("-----END PRIVATE KEY-----", "").replace(Regex("\\s"), "")
        key = KeyFactory.getInstance("RSA").generatePrivate(PKCS8EncodedKeySpec(Base64.getDecoder().decode(pem))) as RSAPrivateKey
    }

    override fun send(message: PushMessage): SendResult {
        val body = mapOf(
            "message" to mapOf(
                "token" to message.token,
                "notification" to mapOf("title" to message.title, "body" to message.body),
                "data" to message.data,
                "android" to mapOf("priority" to if (message.critical) "HIGH" else "NORMAL"),
                "apns" to mapOf("headers" to mapOf("apns-priority" to if (message.critical) "10" else "5")),
            ),
        )
        val request = HttpRequest.newBuilder(URI.create("https://fcm.googleapis.com/v1/projects/$projectId/messages:send"))
            .timeout(Duration.ofSeconds(15))
            .header("Authorization", "Bearer ${token()}")
            .header("Content-Type", "application/json; charset=UTF-8")
            .POST(HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body)))
            .build()
        val response = http.send(request, HttpResponse.BodyHandlers.ofString())
        return when {
            response.statusCode() == 200 -> SendResult.Sent("fcm", json.readTree(response.body()).get("name")?.asString())
            // UNREGISTERED (404) and INVALID_ARGUMENT for a malformed token (400) never succeed later.
            response.statusCode() == 404 || (response.statusCode() == 400 && response.body().contains("registration token", ignoreCase = true)) ->
                SendResult.InvalidDestination("fcm ${response.statusCode()}")
            response.statusCode() == 401 -> {
                accessToken = null
                SendResult.Failed("fcm 401")
            }
            else -> SendResult.Failed("fcm ${response.statusCode()}")
        }
    }

    private fun token(): String {
        val now = Instant.now(clock)
        accessToken?.let { (t, expires) -> if (now.isBefore(expires.minusSeconds(120))) return t }
        synchronized(this) {
            accessToken?.let { (t, expires) -> if (now.isBefore(expires.minusSeconds(120))) return t }
            val form = "grant_type=" + URLEncoder.encode("urn:ietf:params:oauth:grant-type:jwt-bearer", StandardCharsets.UTF_8) +
                "&assertion=" + URLEncoder.encode(assertion(now), StandardCharsets.UTF_8)
            val response = http.send(
                HttpRequest.newBuilder(URI.create(tokenUri)).timeout(Duration.ofSeconds(15))
                    .header("Content-Type", "application/x-www-form-urlencoded").POST(HttpRequest.BodyPublishers.ofString(form)).build(),
                HttpResponse.BodyHandlers.ofString(),
            )
            check(response.statusCode() == 200) { "FCM token exchange failed with HTTP ${response.statusCode()}" }
            val node = json.readTree(response.body())
            val token = node.get("access_token").asString()
            accessToken = token to now.plusSeconds(node.get("expires_in")?.asLong() ?: 3600)
            return token
        }
    }

    private fun assertion(now: Instant): String {
        val b64 = Base64.getUrlEncoder().withoutPadding()
        val header = b64.encodeToString("""{"alg":"RS256","typ":"JWT"}""".toByteArray(StandardCharsets.UTF_8))
        val claims = b64.encodeToString(
            json.writeValueAsBytes(
                mapOf(
                    "iss" to clientEmail, "scope" to "https://www.googleapis.com/auth/firebase.messaging", "aud" to tokenUri,
                    "iat" to now.epochSecond, "exp" to now.epochSecond + 3600,
                ),
            ),
        )
        val signature = Signature.getInstance("SHA256withRSA").apply {
            initSign(key)
            update("$header.$claims".toByteArray(StandardCharsets.UTF_8))
        }.sign()
        return "$header.$claims.${b64.encodeToString(signature)}"
    }
}
