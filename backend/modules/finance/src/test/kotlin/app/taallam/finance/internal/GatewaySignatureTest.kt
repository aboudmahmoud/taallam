package app.taallam.finance.internal

import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import tools.jackson.databind.json.JsonMapper


class GatewaySignatureTest {
    private val json: JsonMapper = JsonMapper.builder().build()

    private fun paymobBody(success: Boolean = true, amount: Long = 150_000, ref: String = "abc123") = """
        {"type":"TRANSACTION","obj":{"id":192036465,"pending":false,"amount_cents":$amount,"success":$success,"is_auth":false,"is_capture":false,
         "is_standalone_payment":true,"is_voided":false,"is_refunded":false,"is_3d_secure":true,"integration_id":4097558,"has_parent_transaction":false,
         "created_at":"2026-12-10T10:15:03.812345","currency":"EGP","error_occured":false,"owner":302852,
         "order":{"id":217503754,"merchant_order_id":"$ref"},"source_data":{"pan":"2346","type":"card","sub_type":"MasterCard"}}}
    """.trimIndent()

    private val paymob = PaymobGateway("http://unused", "sk", "pk", "hmac-secret", mapOf("CARD" to 1L), json)

    @Test
    fun `paymob concatenates the documented fields in key order`() {
        val obj = json.readTree(paymobBody()).get("obj")
        assertThat(PaymobGateway.concatenated(obj)).isEqualTo(
            "150000" + "2026-12-10T10:15:03.812345" + "EGP" + "false" + "false" + "192036465" + "4097558" + "true" + "false" + "false" +
                "false" + "true" + "false" + "217503754" + "302852" + "false" + "2346" + "MasterCard" + "card" + "true",
        )
        assertThat(PaymobGateway.FIELDS).isEqualTo(PaymobGateway.FIELDS.sorted())
    }

    @Test
    fun `paymob accepts its own HMAC and rejects tampering`() {
        val body = paymobBody()
        val hmac = Signatures.hmacHex("HmacSHA512", "hmac-secret", PaymobGateway.concatenated(json.readTree(body).get("obj")))
        val n = paymob.verify(body, mapOf("hmac" to hmac.uppercase()), emptyMap())!!
        assertThat(n.merchantRef).isEqualTo("abc123")
        assertThat(n.success).isTrue()
        assertThat(n.amountMinor).isEqualTo(150_000)
        assertThat(n.eventKey).isEqualTo("192036465:true")
        assertThat(paymob.verify(paymobBody(amount = 1), mapOf("hmac" to hmac), emptyMap())).isNull()
        assertThat(paymob.verify(body, emptyMap(), emptyMap())).isNull()
        assertThat(paymob.verify("not json", mapOf("hmac" to hmac), emptyMap())).isNull()
    }

    @Test
    fun `fawry verifies the V2 notification signature`() {
        val fawry = FawryGateway("http://unused", "MERCH", "secure-key", json)
        val fields = "9990001" + "abc123" + "1500.00" + "1500.00" + "PAID" + "PAYATFAWRY" + "77788"
        val sig = Signatures.sha256Hex(fields + "secure-key")
        val body = """{"requestId":"r1","fawryRefNumber":"9990001","merchantRefNumber":"abc123","paymentAmount":1500.0,"orderAmount":1500,
            "orderStatus":"PAID","paymentMethod":"PAYATFAWRY","paymentRefrenceNumber":"77788","messageSignature":"$sig"}"""
        val n = fawry.verify(body, emptyMap(), emptyMap())!!
        assertThat(n.success).isTrue()
        assertThat(n.amountMinor).isEqualTo(150_000)
        assertThat(n.merchantRef).isEqualTo("abc123")
        assertThat(fawry.verify(body.replace("1500.0,", "15.0,"), emptyMap(), emptyMap())).isNull()
        val unpaid = body.replace("\"PAID\"", "\"UNPAID\"").replace(sig, Signatures.sha256Hex(fields.replace("PAID", "UNPAID") + "secure-key"))
        assertThat(fawry.verify(unpaid, emptyMap(), emptyMap())!!.pending).isTrue()
    }
}
