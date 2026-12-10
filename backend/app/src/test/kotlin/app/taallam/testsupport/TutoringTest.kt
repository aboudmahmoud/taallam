package app.taallam.testsupport

import app.taallam.tenancy.domain.InstitutionType
import tools.jackson.databind.JsonNode
import java.net.URI
import java.net.http.HttpClient
import java.net.http.HttpRequest
import java.net.http.HttpResponse
import java.time.Instant
import java.time.LocalDate
import java.time.LocalDateTime
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec

data class Center(val s: School, val code: String, val teacherId: String)

/** Integration tests for tutoring (M26): a tutoring centre with one teacher, external learners and the fake Paymob. */
abstract class TutoringTest : FinanceTest() {
    private val http = HttpClient.newHttpClient()

    protected fun center(code: String, ownerPhone: String, teacherPhone: String): Center {
        provision(code, ownerPhone, InstitutionType.TUTORING)
        val (token, _) = loginOtp(code, ownerPhone)
        val today = schoolToday()
        val s = setupSchool(token, yearStart = today.minusDays(60), yearEnd = today.plusDays(300), gradeCodes = setOf("G1"), subjectCodes = setOf("MATH"))
        return Center(s, code, createStaff(s, "أ. حسن", teacherPhone, listOf("MATH")))
    }

    protected fun offering(c: Center, price: Long, capacity: Int, sharePct: Double = 60.0, pricing: String = "PER_SESSION", external: Boolean = true): JsonNode =
        call(
            "POST", "/api/v1/tutoring/offerings",
            mapOf(
                "branchId" to c.s.branchId, "subjectId" to c.s.subjects.getValue("MATH"), "gradeNodeId" to c.s.grades.getValue("G1"), "teacherId" to c.teacherId,
                "title" to mapOf("ar" to "مراجعة رياضيات", "en" to "Maths revision"), "pricing" to pricing, "price" to money(price), "capacity" to capacity,
                "teacherSharePct" to sharePct, "openToExternal" to external,
                "cancellationPolicy" to mapOf("fullRefundHoursBefore" to 24, "partialRefundHoursBefore" to 6, "partialRefundPct" to 50),
            ),
            c.s.token,
        ).expect(201)

    protected fun session(c: Center, offeringId: String, startsAt: Instant, minutes: Long = 90): JsonNode =
        call(
            "POST", "/api/v1/tutoring/offerings/$offeringId/sessions",
            listOf(mapOf("startsAt" to startsAt.toString(), "endsAt" to startsAt.plusSeconds(minutes * 60).toString())), c.s.token,
        ).expect(201).get(0)

    /** Signs up an external learner by phone OTP (R26.2) and returns the access token. */
    protected fun registerLearner(code: String, phone: String, name: String, birthDate: LocalDate, guardianPhone: String? = null): String {
        val ch = call("POST", "/api/v1/auth/otp/request", mapOf("tenantCode" to code, "destination" to phone, "purpose" to "SIGNUP")).expect(202)
        val res = call(
            "POST", "/api/v1/public/learners/register",
            mapOf(
                "tenantCode" to code, "challengeId" to ch.get("challengeId").asString(), "code" to otp.codes.getValue(phone), "fullName" to name,
                "birthDate" to birthDate.toString(), "guardianPhone" to guardianPhone,
            ),
        ).expect(201)
        return res.get("accessToken").asString()
    }

    protected fun book(token: String, sessionId: String, payAt: String = "ONLINE", learnerId: String? = null, key: String = key()) =
        call("POST", "/api/v1/tutoring/bookings", mapOf("sessionId" to sessionId, "payAt" to payAt, "learnerId" to learnerId), token, mapOf("Idempotency-Key" to key))

    protected fun drain() { while (relay.relayOnce() > 0) { /* deliver every event */ } }

    // ── Paymob callbacks signed like the real gateway (see GatewayWebhookIT)

    protected fun paymobCallback(merchantRef: String, txnId: Long, amount: Long, success: Boolean): String = """
        {"type":"TRANSACTION","obj":{"id":$txnId,"pending":false,"amount_cents":$amount,"success":$success,"is_auth":false,"is_capture":false,
         "is_standalone_payment":true,"is_voided":false,"is_refunded":false,"is_3d_secure":true,"integration_id":4097558,"has_parent_transaction":false,
         "created_at":"${LocalDateTime.now()}","currency":"EGP","error_occured":false,"owner":302852,
         "order":{"id":${txnId + 1000},"merchant_order_id":"$merchantRef"},"source_data":{"pan":"2346","type":"card","sub_type":"MasterCard"}}}
    """.trimIndent()

    protected fun paymobWebhook(body: String): Int {
        val obj = json.readTree(body).get("obj")
        val fields = listOf(
            "amount_cents", "created_at", "currency", "error_occured", "has_parent_transaction", "id", "integration_id", "is_3d_secure",
            "is_auth", "is_capture", "is_refunded", "is_standalone_payment", "is_voided", "order/id", "owner", "pending",
            "source_data/pan", "source_data/sub_type", "source_data/type", "success",
        )
        val data = fields.joinToString("") { p -> obj.at("/$p").let { n -> if (n.isBoolean) n.booleanValue().toString() else n.asString() } }
        val mac = Mac.getInstance("HmacSHA512").apply { init(SecretKeySpec(FakePaymob.HMAC_SECRET.toByteArray(), "HmacSHA512")) }
        val hmac = java.util.HexFormat.of().formatHex(mac.doFinal(data.toByteArray()))
        val req = HttpRequest.newBuilder(URI.create("http://localhost:$port/api/v1/payments/webhooks/paymob?hmac=$hmac"))
            .header("Content-Type", "application/json").POST(HttpRequest.BodyPublishers.ofString(body)).build()
        return http.send(req, HttpResponse.BodyHandlers.ofString()).statusCode()
    }
}
