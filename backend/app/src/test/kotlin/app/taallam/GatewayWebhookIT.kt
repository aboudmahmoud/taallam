package app.taallam

import app.taallam.testsupport.FakePaymob
import app.taallam.testsupport.FinanceTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.time.LocalDate
import java.time.LocalDateTime
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

/**
 * AT-4.4: a guardian pays online through Paymob (the real adapter against a local fake); the signed callback posts the
 * payment exactly once; a bad signature is refused with 401; a declined transaction fails the payment.
 */
class GatewayWebhookIT : FinanceTest() {
    private val http = HttpClient.newHttpClient()

    private fun callback(merchantRef: String, txnId: Long, amount: Long, success: Boolean): String = """
        {"type":"TRANSACTION","obj":{"id":$txnId,"pending":false,"amount_cents":$amount,"success":$success,"is_auth":false,"is_capture":false,
         "is_standalone_payment":true,"is_voided":false,"is_refunded":false,"is_3d_secure":true,"integration_id":4097558,"has_parent_transaction":false,
         "created_at":"${LocalDateTime.now()}","currency":"EGP","error_occured":false,"owner":302852,
         "order":{"id":${txnId + 1000},"merchant_order_id":"$merchantRef"},"source_data":{"pan":"2346","type":"card","sub_type":"MasterCard"}}}
    """.trimIndent()

    private fun hmac(body: String): String {
        val obj = json.readTree(body).get("obj")
        val fields = listOf(
            "amount_cents", "created_at", "currency", "error_occured", "has_parent_transaction", "id", "integration_id", "is_3d_secure",
            "is_auth", "is_capture", "is_refunded", "is_standalone_payment", "is_voided", "order/id", "owner", "pending",
            "source_data/pan", "source_data/sub_type", "source_data/type", "success",
        )
        val data = fields.joinToString("") { p -> obj.at("/$p").let { n -> if (n.isBoolean) n.booleanValue().toString() else n.asString() } }
        val mac = Mac.getInstance("HmacSHA512").apply { init(SecretKeySpec(FakePaymob.HMAC_SECRET.toByteArray(), "HmacSHA512")) }
        return java.util.HexFormat.of().formatHex(mac.doFinal(data.toByteArray()))
    }

    private fun webhook(gateway: String, body: String, hmac: String?): Int {
        val q = hmac?.let { "?hmac=$it" } ?: ""
        val req = HttpRequest.newBuilder(URI.create("http://localhost:$port/api/v1/payments/webhooks/$gateway$q"))
            .header("Content-Type", "application/json").POST(HttpRequest.BodyPublishers.ofString(body)).build()
        return http.send(req, HttpResponse.BodyHandlers.ofString()).statusCode()
    }

    @Test
    fun `signed callback posts the online payment once`() {
        val today = LocalDate.now()
        val f = feeSchool("fin-online", "+201000004401")
        val token = f.s.token
        val student = createStudent(f.s, "ليلى").also { enroll(f.s, it, "G1-A", today.minusDays(30)) }
        val other = createStudent(f.s, "آدم").also { enroll(f.s, it, "G1-A", today.minusDays(30)) }
        guardian(token, student, "+201044010001", "والدة ليلى")
        assign(f, studentIds = listOf(student, other))
        val (parent, _) = loginOtp("fin-online", "+201044010001")
        val invoices = invoicesOf(parent, student)
        val first = invoices.first()
        val amount = first.get("balance").get("amountMinor").asLong()

        val payKey = key()
        val body = mapOf("invoiceIds" to listOf(first.get("id").asString()), "gateway" to "paymob", "method" to "CARD", "returnUrl" to "taallam://payments/done")
        val gateways = call("GET", "/api/v1/payment-gateways", token = parent).expect(200).values().toList()
        assertThat(gateways.map { it.get("key").asString() }).containsExactly("paymob")
        assertThat(gateways.single().get("methods").values().map { it.asString() }).contains("CARD")
        val session = call("POST", "/api/v1/payments/online", body, parent, mapOf("Idempotency-Key" to payKey)).expect(201)
        val paymentId = session.get("paymentId").asString()
        assertThat(session.get("redirectUrl").asString()).startsWith(FakePaymob.baseUrl + "/unifiedcheckout/?publicKey=egy_pk_test&clientSecret=egy_csk_test_")
        val sent = FakePaymob.requests.last()
        assertThat(sent.first).isEqualTo("Token test-paymob-secret")
        val intention = json.readTree(sent.second)
        val merchantRef = intention.get("special_reference").asString()
        assertThat(merchantRef).isEqualTo(paymentId.replace("-", ""))
        assertThat(intention.get("amount").asLong()).isEqualTo(amount)
        assertThat(intention.get("notification_url").asString()).endsWith("/api/v1/payments/webhooks/paymob")
        // Retried start (lost response) returns the same checkout without a second intention.
        val before = FakePaymob.requests.size
        assertThat(call("POST", "/api/v1/payments/online", body, parent, mapOf("Idempotency-Key" to payKey)).expect(201).get("paymentId").asString()).isEqualTo(paymentId)
        assertThat(FakePaymob.requests.size).isEqualTo(before)
        // A guardian cannot pay another family's invoice.
        val foreign = invoicesOf(token, other).first().get("id").asString()
        assertThat(call("POST", "/api/v1/payments/online", body + ("invoiceIds" to listOf(foreign)), parent, mapOf("Idempotency-Key" to key())).status).isEqualTo(404)

        val success = callback(merchantRef, 900_001, amount, success = true)
        assertThat(webhook("paymob", success, "0".repeat(128))).isEqualTo(401)
        assertThat(webhook("paymob", success, null)).isEqualTo(401)
        assertThat(webhook("stripe", success, hmac(success))).isEqualTo(401)
        assertThat(invoicesOf(token, student).first().get("status").asString()).isNotEqualTo("PAID")

        assertThat(webhook("paymob", success, hmac(success))).isEqualTo(200)
        assertThat(webhook("paymob", success, hmac(success))).isEqualTo(200) // redelivery
        val paid = invoicesOf(token, student).first()
        assertThat(paid.get("status").asString()).isEqualTo("PAID")
        val payment = call("GET", "/api/v1/payments?studentId=$student", token = token).expect(200).get("items").values().single()
        assertThat(payment.get("status").asString()).isEqualTo("POSTED")
        assertThat(payment.get("method").asString()).isEqualTo("ONLINE")
        assertThat(payment.get("receiptNumber").asString()).endsWith("-000001")
        val ledger = call("GET", "/api/v1/students/$student/ledger", token = parent).expect(200)
        assertThat(ledger.get("entries").values().count { it.get("kind").asString() == "PAYMENT" }).isEqualTo(1)

        // A declined card fails the second checkout; nothing is posted.
        val second = invoicesOf(parent, student)[1]
        val s2 = call(
            "POST", "/api/v1/payments/online", body + ("invoiceIds" to listOf(second.get("id").asString())), parent, mapOf("Idempotency-Key" to key()),
        ).expect(201)
        val declined = callback(s2.get("paymentId").asString().replace("-", ""), 900_002, second.get("balance").get("amountMinor").asLong(), success = false)
        assertThat(webhook("paymob", declined, hmac(declined))).isEqualTo(200)
        val statuses = call("GET", "/api/v1/payments?studentId=$student", token = token).expect(200).get("items").values().associate { it.get("id").asString() to it.get("status").asString() }
        assertThat(statuses[s2.get("paymentId").asString()]).isEqualTo("FAILED")
        assertThat(invoicesOf(token, student)[1].get("status").asString()).isNotEqualTo("PAID")

        // A notification whose amount differs from the checkout is not posted.
        val third = call(
            "POST", "/api/v1/payments/online", body + ("invoiceIds" to listOf(second.get("id").asString())), parent, mapOf("Idempotency-Key" to key()),
        ).expect(201)
        val tampered = callback(third.get("paymentId").asString().replace("-", ""), 900_003, 100, success = true)
        assertThat(webhook("paymob", tampered, hmac(tampered))).isEqualTo(200)
        assertThat(invoicesOf(token, student)[1].get("status").asString()).isNotEqualTo("PAID")
    }
}
