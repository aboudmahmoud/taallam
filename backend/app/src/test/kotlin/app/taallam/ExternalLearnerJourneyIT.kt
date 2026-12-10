package app.taallam

import app.taallam.booking.internal.BookingService
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.TutoringTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import java.time.Instant
import java.time.YearMonth
import java.time.ZoneId
import java.util.UUID

/**
 * AT-10.1: an external learner registers by OTP, books, pays through the gateway, checks in by QR, and the teacher's
 * settlement has a line with their share. The learner is a minor, so the guardian's consent comes first (C14).
 */
class ExternalLearnerJourneyIT : TutoringTest() {
    @Autowired lateinit var jdbc: JdbcTemplate
    @Autowired lateinit var tx: TenantTransactions
    @Autowired lateinit var bookings: BookingService

    @Test
    fun `register, book, pay, check in, settle`() {
        val c = center("tut-journey", "+201000010101", "+201000010102")
        val tenant: UUID = tenancy.findTenantIdByCode("tut-journey")!!
        val owner = c.s.token
        val o = offering(c, price = 20_000, capacity = 10, sharePct = 60.0)
        val offeringId = o.get("id").asString()
        val s = session(c, offeringId, Instant.now().plusSeconds(30 * 60)).get("id").asString()

        // The public catalog needs no login; it names the tenant by code and never shows the teacher's share.
        val catalog = call("GET", "/api/v1/public/tutoring/catalog", headers = mapOf("X-Tenant-Code" to "tut-journey")).expect(200)
        val shown = catalog.values().single()
        assertThat(shown.get("id").asString()).isEqualTo(offeringId)
        assertThat(shown.get("upcomingSessions").get(0).get("seatsLeft").asInt()).isEqualTo(10)
        assertThat(shown.get("teacherSharePct")?.isNull ?: true).isTrue()

        // A learner under 18 must give a guardian's number, and cannot book before the guardian agrees.
        val phone = "+201110010101"
        val guardian = "+201110010102"
        val token = registerLearner("tut-journey", phone, "يوسف كمال", schoolToday().minusYears(15), guardian)
        assertThat(call("GET", "/api/v1/tutoring/learners/me", token = token).expect(200).get("guardianConsent").asString()).isEqualTo("PENDING")
        val refused = book(token, s)
        assertThat(refused.status).isEqualTo(422)
        assertThat(refused.raw).contains("guardian-consent-required")
        val wrong = if (otp.codes.getValue(guardian) == "000000") "111111" else "000000"
        assertThat(call("POST", "/api/v1/tutoring/learners/me/guardian-consent", mapOf("code" to wrong), token).status).isEqualTo(401)
        val me = call("POST", "/api/v1/tutoring/learners/me/guardian-consent", mapOf("code" to otp.codes.getValue(guardian)), token).expect(200)
        assertThat(me.get("guardianConsent").asString()).isEqualTo("GIVEN")
        assertThat(me.get("guardianPhone").asString()).doesNotContain("11001010")

        // The seat is held until it is paid; a repeated request returns the same booking.
        val k = key()
        val held = book(token, s, key = k).expect(201)
        val bookingId = held.get("id").asString()
        assertThat(held.get("status").asString()).isEqualTo("HELD")
        assertThat(held.get("learnerType").asString()).isEqualTo("EXTERNAL")
        assertThat(book(token, s, key = k).expect(201).get("id").asString()).isEqualTo(bookingId)
        assertThat(book(token, s).status).isEqualTo(409)
        assertThat(call("POST", "/api/v1/tutoring/check-ins", mapOf("bookingId" to bookingId), owner).raw).contains("payment-due")

        val pay = call(
            "POST", "/api/v1/payments/online",
            mapOf("invoiceIds" to listOf(held.get("invoiceId").asString()), "gateway" to "paymob", "method" to "CARD", "returnUrl" to "taallam://payments/done"),
            token, mapOf("Idempotency-Key" to key()),
        ).expect(201)
        assertThat(paymobWebhook(paymobCallback(pay.get("paymentId").asString().replace("-", ""), 910_001, 20_000, success = true))).isEqualTo(200)
        drain()
        val confirmed = call("GET", "/api/v1/tutoring/bookings/$bookingId", token = token).expect(200)
        assertThat(confirmed.get("status").asString()).isEqualTo("CONFIRMED")
        assertThat(confirmed.get("paid").asBoolean()).isTrue()

        // The learner cannot check themself in; a forged code is refused; the desk scans the real one, twice safely.
        val qr = confirmed.get("checkInQr").asString()
        // The phone shows the same code as an image that a scanner reads back.
        val (pngStatus, png) = getBytes("/api/v1/tutoring/bookings/${confirmed.get("id").asString()}/qr", token)
        assertThat(pngStatus).isEqualTo(200)
        val image = javax.imageio.ImageIO.read(png.inputStream())
        val pixels = image.getRGB(0, 0, image.width, image.height, null, 0, image.width)
        val bitmap = com.google.zxing.BinaryBitmap(com.google.zxing.common.HybridBinarizer(com.google.zxing.RGBLuminanceSource(image.width, image.height, pixels)))
        assertThat(com.google.zxing.qrcode.QRCodeReader().decode(bitmap).text).isEqualTo(qr)
        assertThat(call("POST", "/api/v1/tutoring/check-ins", mapOf("qrPayload" to qr), token).status).isIn(403, 404)
        assertThat(call("POST", "/api/v1/tutoring/check-ins", mapOf("qrPayload" to qr.dropLast(4) + "AAAA"), owner).raw).contains("invalid-qr")
        repeat(2) {
            assertThat(call("POST", "/api/v1/tutoring/check-ins", mapOf("qrPayload" to qr), owner).expect(200).get("status").asString()).isEqualTo("ATTENDED")
        }

        // Another learner sees neither the booking nor its invoice.
        val stranger = registerLearner("tut-journey", "+201110010103", "منى سعيد", schoolToday().minusYears(30))
        assertThat(call("GET", "/api/v1/tutoring/bookings/$bookingId", token = stranger).status).isEqualTo(404)

        // The session ends; the month's settlement gives the teacher 60 % of the seat.
        tx.asSystem(tenant) {
            jdbc.update("update booking.session set starts_at = now() - interval '10 minutes', ends_at = now() - interval '1 minute' where id = ?::uuid", s)
            bookings.sweep()
        }
        val period = YearMonth.now(ZoneId.of("Africa/Cairo")).toString()
        repeat(2) { // a second run recomputes the draft instead of adding to it
            val job = call("POST", "/api/v1/tutoring/settlements", mapOf("period" to period), owner).expect(202)
            assertThat(awaitJob(owner, job.get("id").asString()).get("status").asString()).isEqualTo("SUCCEEDED")
        }
        val settlement = call("GET", "/api/v1/tutoring/settlements?period=$period", token = owner).expect(200).values().single()
        assertThat(settlement.get("teacherId").asString()).isEqualTo(c.teacherId)
        assertThat(settlement.get("share").get("amountMinor").asLong()).isEqualTo(12_000)
        val line = settlement.get("lines").values().single()
        assertThat(line.get("sessionId").asString()).isEqualTo(s)
        assertThat(line.get("attendees").asInt()).isEqualTo(1)
        assertThat(line.get("revenue").get("amountMinor").asLong()).isEqualTo(20_000)
        assertThat(line.get("share").get("amountMinor").asLong()).isEqualTo(12_000)

        val id = settlement.get("id").asString()
        assertThat(call("POST", "/api/v1/tutoring/settlements/$id/status", mapOf("status" to "PAID"), owner).status).isEqualTo(409)
        assertThat(call("POST", "/api/v1/tutoring/settlements/$id/status", mapOf("status" to "APPROVED"), owner).expect(200).get("status").asString()).isEqualTo("APPROVED")
    }
}
