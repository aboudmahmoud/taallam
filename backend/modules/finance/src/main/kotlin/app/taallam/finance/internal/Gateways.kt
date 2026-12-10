package app.taallam.finance.internal

import org.slf4j.LoggerFactory
import tools.jackson.databind.JsonNode
import tools.jackson.databind.json.JsonMapper
import java.math.BigDecimal
import java.math.RoundingMode
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.security.MessageDigest
import java.time.Duration
import java.time.Instant
import java.util.HexFormat
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

data class PayerInfo(val name: String, val phone: String?, val email: String?)

data class CheckoutRequest(
    /** Our reference for the payment (unique, ≤ 32 chars); the gateway echoes it in notifications. */
    val merchantRef: String,
    val amountMinor: Long,
    val currency: String,
    /** CARD, WALLET or KIOSK. */
    val method: String,
    val returnUrl: String,
    val notificationUrl: String,
    val payer: PayerInfo,
    val description: String,
    val expiresAt: Instant,
)

data class CheckoutSession(val redirectUrl: String?, val referenceCode: String?)

/** A verified gateway notification. [eventKey] identifies one delivery outcome, so redelivery is detected. */
data class GatewayNotification(
    val eventKey: String,
    val merchantRef: String,
    val transactionId: String,
    val success: Boolean,
    val pending: Boolean,
    val amountMinor: Long,
    val currency: String?,
)

class GatewayException(message: String) : RuntimeException(message)

/** Port for online payment providers (ADR-0015). Adapters never see more personal data than the payer's contact. */
interface PaymentGateway {
    val key: String

    /** The online methods (CARD, WALLET, KIOSK) this gateway is configured to take. */
    val methods: Set<String>
    fun checkout(request: CheckoutRequest): CheckoutSession

    /** Verifies the notification's signature; null when it is missing or wrong (the endpoint answers 401). */
    fun verify(body: String, query: Map<String, String>, headers: Map<String, String>): GatewayNotification?
}

class PaymentGateways(list: List<PaymentGateway>) {
    private val byKey = list.associateBy { it.key }
    fun find(key: String): PaymentGateway? = byKey[key]
    val keys: Set<String> get() = byKey.keys
    fun all(): List<PaymentGateway> = byKey.values.sortedBy { it.key }
}

internal object Signatures {
    fun hmacHex(algorithm: String, secret: String, data: String): String =
        HexFormat.of().formatHex(Mac.getInstance(algorithm).apply { init(SecretKeySpec(secret.toByteArray(), algorithm)) }.doFinal(data.toByteArray()))

    fun sha256Hex(data: String): String = HexFormat.of().formatHex(MessageDigest.getInstance("SHA-256").digest(data.toByteArray()))

    /** Constant-time comparison of hex digests (case-insensitive). */
    fun equalHex(a: String, b: String): Boolean = MessageDigest.isEqual(a.lowercase().toByteArray(), b.lowercase().toByteArray())

    fun major(minor: Long): String = BigDecimal.valueOf(minor, 2).setScale(2, RoundingMode.UNNECESSARY).toPlainString()
}

/**
 * Paymob (Egypt). Checkout uses the Intention API and the Unified Checkout page; the "transaction processed" callback is
 * verified with HMAC-SHA512 over the documented fields in lexicographic key order, compared with the `hmac` query parameter.
 * Credentials come from configuration (environment), never from the repository.
 */
class PaymobGateway(
    private val baseUrl: String,
    private val secretKey: String,
    private val publicKey: String,
    private val hmacSecret: String,
    private val integrationIds: Map<String, Long>,
    private val json: JsonMapper,
    private val http: HttpClient = HttpClient.newBuilder().connectTimeout(Duration.ofSeconds(10)).build(),
) : PaymentGateway {
    override val key = "paymob"
    override val methods: Set<String> get() = integrationIds.keys

    override fun checkout(request: CheckoutRequest): CheckoutSession {
        val integration = integrationIds[request.method] ?: throw GatewayException("No Paymob integration for ${request.method}")
        val (first, last) = request.payer.name.trim().split(Regex("\\s+"), limit = 2).let { it[0] to (it.getOrNull(1) ?: it[0]) }
        val body = mapOf(
            "amount" to request.amountMinor,
            "currency" to request.currency,
            "payment_methods" to listOf(integration),
            "items" to listOf(mapOf("name" to request.description.take(50), "amount" to request.amountMinor, "quantity" to 1)),
            "billing_data" to mapOf(
                "first_name" to first, "last_name" to last, "phone_number" to (request.payer.phone ?: "NA"), "email" to (request.payer.email ?: "NA"),
            ),
            "special_reference" to request.merchantRef,
            "notification_url" to request.notificationUrl,
            "redirection_url" to request.returnUrl,
            "expiration" to Duration.between(Instant.now(), request.expiresAt).seconds.coerceAtLeast(60),
        )
        val response = http.send(
            HttpRequest.newBuilder(URI.create("${baseUrl.trimEnd('/')}/v1/intention/")).timeout(Duration.ofSeconds(20))
                .header("Authorization", "Token $secretKey").header("Content-Type", "application/json")
                .POST(HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body))).build(),
            HttpResponse.BodyHandlers.ofString(),
        )
        if (response.statusCode() !in 200..299) throw GatewayException("Paymob intention failed with HTTP ${response.statusCode()}")
        val clientSecret = json.readTree(response.body()).get("client_secret")?.asString() ?: throw GatewayException("Paymob returned no client_secret")
        return CheckoutSession("${baseUrl.trimEnd('/')}/unifiedcheckout/?publicKey=$publicKey&clientSecret=$clientSecret", null)
    }

    override fun verify(body: String, query: Map<String, String>, headers: Map<String, String>): GatewayNotification? {
        val received = query["hmac"] ?: return null
        val obj = runCatching { json.readTree(body).get("obj") }.getOrNull() ?: return null
        if (!Signatures.equalHex(Signatures.hmacHex("HmacSHA512", hmacSecret, concatenated(obj)), received)) return null
        val merchantRef = obj.at("/order/merchant_order_id").takeIf { !it.isMissingNode && !it.isNull }?.asString() ?: return null
        val id = text(obj, "id")
        val success = text(obj, "success") == "true"
        val pending = text(obj, "pending") == "true"
        return GatewayNotification("$id:${if (pending) "pending" else success}", merchantRef, id, success, pending, obj.get("amount_cents").asLong(), obj.get("currency")?.asString())
    }

    companion object {
        /** Paymob's transaction-callback HMAC fields, already in lexicographic order. */
        val FIELDS = listOf(
            "amount_cents", "created_at", "currency", "error_occured", "has_parent_transaction", "id", "integration_id", "is_3d_secure",
            "is_auth", "is_capture", "is_refunded", "is_standalone_payment", "is_voided", "order.id", "owner", "pending",
            "source_data.pan", "source_data.sub_type", "source_data.type", "success",
        )

        fun concatenated(obj: JsonNode): String = FIELDS.joinToString("") { text(obj, it) }

        private fun text(obj: JsonNode, path: String): String {
            val node = obj.at("/" + path.replace('.', '/'))
            return if (node.isMissingNode || node.isNull) "" else if (node.isBoolean) node.booleanValue().toString() else node.asString()
        }
    }
}

/**
 * Fawry (Egypt). Kiosk payments get a reference code from the charge API (method PAYATFAWRY), card payments the same API
 * with method CARD; the V2 server notification carries `messageSignature` = SHA-256 of the documented fields followed by
 * the merchant's secure key.
 */
class FawryGateway(
    private val baseUrl: String,
    private val merchantCode: String,
    private val secureKey: String,
    private val json: JsonMapper,
    private val http: HttpClient = HttpClient.newBuilder().connectTimeout(Duration.ofSeconds(10)).build(),
) : PaymentGateway {
    override val key = "fawry"
    override val methods: Set<String> = setOf("KIOSK", "CARD")
    private val log = LoggerFactory.getLogger(javaClass)

    override fun checkout(request: CheckoutRequest): CheckoutSession {
        val method = if (request.method == "KIOSK") "PAYATFAWRY" else "CARD"
        val amount = Signatures.major(request.amountMinor)
        val profile = request.merchantRef
        val signature = Signatures.sha256Hex(merchantCode + request.merchantRef + profile + method + amount + secureKey)
        val body = mapOf(
            "merchantCode" to merchantCode,
            "merchantRefNum" to request.merchantRef,
            "customerProfileId" to profile,
            "customerName" to request.payer.name,
            "customerMobile" to request.payer.phone?.removePrefix("+2"),
            "customerEmail" to request.payer.email,
            "paymentMethod" to method,
            "amount" to BigDecimal(amount),
            "currencyCode" to request.currency,
            "description" to request.description,
            "paymentExpiry" to request.expiresAt.toEpochMilli(),
            "chargeItems" to listOf(mapOf("itemId" to request.merchantRef, "description" to request.description, "price" to BigDecimal(amount), "quantity" to 1)),
            "signature" to signature,
        )
        val response = http.send(
            HttpRequest.newBuilder(URI.create("${baseUrl.trimEnd('/')}/ECommerceWeb/Fawry/payments/charge")).timeout(Duration.ofSeconds(20))
                .header("Content-Type", "application/json").header("Accept", "application/json")
                .POST(HttpRequest.BodyPublishers.ofString(json.writeValueAsString(body))).build(),
            HttpResponse.BodyHandlers.ofString(),
        )
        val node = runCatching { json.readTree(response.body()) }.getOrNull()
        if (response.statusCode() !in 200..299 || node?.get("statusCode")?.asInt() != 200) {
            log.warn("Fawry charge failed: HTTP {} status {}", response.statusCode(), node?.get("statusCode"))
            throw GatewayException("Fawry charge failed")
        }
        return CheckoutSession(node.get("nextAction")?.get("redirectUrl")?.asString(), node.get("referenceNumber")?.asString())
    }

    override fun verify(body: String, query: Map<String, String>, headers: Map<String, String>): GatewayNotification? {
        val n = runCatching { json.readTree(body) }.getOrNull() ?: return null
        val received = n.get("messageSignature")?.asString() ?: return null
        fun s(k: String) = n.get(k)?.takeIf { !it.isNull }?.asString() ?: ""
        val paymentAmount = n.get("paymentAmount")?.decimalValue() ?: return null
        val orderAmount = n.get("orderAmount")?.decimalValue() ?: return null
        val expected = Signatures.sha256Hex(
            s("fawryRefNumber") + s("merchantRefNumber") + paymentAmount.setScale(2, RoundingMode.HALF_UP).toPlainString() +
                orderAmount.setScale(2, RoundingMode.HALF_UP).toPlainString() + s("orderStatus") + s("paymentMethod") + s("paymentRefrenceNumber") + secureKey,
        )
        if (!Signatures.equalHex(expected, received)) return null
        val status = s("orderStatus")
        return GatewayNotification(
            "${s("fawryRefNumber")}:$status", s("merchantRefNumber"), s("fawryRefNumber"), status == "PAID", status == "UNPAID" || status == "NEW",
            paymentAmount.movePointRight(2).setScale(0, RoundingMode.HALF_UP).longValueExact(), null,
        )
    }
}
