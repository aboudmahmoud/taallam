package app.taallam

import app.taallam.booking.internal.BookingService
import app.taallam.platform.persistence.TenantTransactions
import app.taallam.testsupport.TutoringTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import org.springframework.beans.factory.annotation.Autowired
import org.springframework.jdbc.core.JdbcTemplate
import java.time.Duration
import java.time.Instant
import java.util.concurrent.Executors

/** AT-10.2: 12 learners ask at once for 10 seats; 2 wait. A cancellation promotes and notifies the first of them. */
class WaitlistIT : TutoringTest() {
    @Autowired lateinit var jdbc: JdbcTemplate
    @Autowired lateinit var tx: TenantTransactions
    @Autowired lateinit var bookings: BookingService

    private fun inbox(token: String, event: String) =
        call("GET", "/api/v1/notifications", token = token).expect(200).get("items").values().count { it.get("eventKey").asString() == event }

    @Test
    fun `a cancelled seat goes to the first learner waiting`() {
        val c = center("tut-wait", "+201000010201", "+201000010202")
        val o = offering(c, price = 15_000, capacity = 10).get("id").asString()
        val s = session(c, o, Instant.now().plus(Duration.ofDays(3))).get("id").asString()
        val learners = (1..12).map { registerLearner("tut-wait", "+2011200102%02d".format(it), "متعلم رقم $it", schoolToday().minusYears(20)) }

        val results = Executors.newFixedThreadPool(12).use { pool ->
            learners.map { t -> pool.submit<Pair<String, tools.jackson.databind.JsonNode>> { t to book(t, s, payAt = "CENTER").expect(201) } }.map { it.get() }
        }
        val (waiting, seated) = results.partition { it.second.get("status").asString() == "WAITLISTED" }
        assertThat(seated).hasSize(10).allMatch { it.second.get("status").asString() == "CONFIRMED" }
        assertThat(waiting).hasSize(2)
        fun position(token: String) = call("GET", "/api/v1/tutoring/bookings?mine=true", token = token).expect(200).values().single()
        val (first, second) = waiting.map { it.first }.sortedBy { position(it).get("waitlistPosition").asInt() }
        assertThat(position(first).get("waitlistPosition").asInt()).isEqualTo(1)
        assertThat(position(second).get("waitlistPosition").asInt()).isEqualTo(2)
        assertThat(inbox(first, "tutoring.waitlist-promoted")).isZero()

        val left = seated.first()
        // Nobody cancels another learner's seat.
        assertThat(call("POST", "/api/v1/tutoring/bookings/${left.second.get("id").asString()}/cancel", token = second).status).isEqualTo(404)
        val cancelled = call("POST", "/api/v1/tutoring/bookings/${left.second.get("id").asString()}/cancel", token = left.first).expect(200)
        assertThat(cancelled.get("status").asString()).isEqualTo("CANCELLED")
        assertThat(cancelled.get("refund").get("amountMinor").asLong()).isZero() // nothing had been paid
        assertThat(invoicesOf(c.s.token, cancelled.get("learnerId").asString()).single().get("status").asString()).isEqualTo("VOID")

        val promoted = position(first)
        assertThat(promoted.get("status").asString()).isEqualTo("CONFIRMED")
        assertThat(promoted.get("invoiceId").asString()).isNotBlank()
        assertThat(position(second).get("status").asString()).isEqualTo("WAITLISTED")
        assertThat(position(second).get("waitlistPosition").asInt()).isEqualTo(1)
        drain()
        eventually { inbox(first, "tutoring.waitlist-promoted") == 1 }
        assertThat(inbox(second, "tutoring.waitlist-promoted")).isZero()
    }

    @Test
    fun `an unpaid hold runs out and the waitlist moves up, and a paid seat is refunded by the policy`() {
        val c = center("tut-hold", "+201000010301", "+201000010302")
        val tenant = tenancy.findTenantIdByCode("tut-hold")!!
        val o = offering(c, price = 15_001, capacity = 1).get("id").asString()
        // 12 hours ahead: inside the partial-refund window (50 % between 6 and 24 hours).
        val s = session(c, o, Instant.now().plus(Duration.ofHours(12))).get("id").asString()
        val a = registerLearner("tut-hold", "+201130010301", "أحمد علي", schoolToday().minusYears(20))
        val b = registerLearner("tut-hold", "+201130010302", "سارة علي", schoolToday().minusYears(20))
        val held = book(a, s).expect(201)
        val waits = book(b, s).expect(201)
        assertThat(waits.get("status").asString()).isEqualTo("WAITLISTED")

        tx.asSystem(tenant) {
            jdbc.update("update booking.booking set hold_expires_at = now() - interval '1 second' where id = ?::uuid", held.get("id").asString())
            bookings.sweep()
        }
        val lost = call("GET", "/api/v1/tutoring/bookings/${held.get("id").asString()}", token = a).expect(200)
        assertThat(lost.get("status").asString()).isEqualTo("CANCELLED")
        assertThat(lost.get("cancelReason").asString()).isEqualTo("HOLD_EXPIRED")
        val now = call("GET", "/api/v1/tutoring/bookings/${waits.get("id").asString()}", token = b).expect(200)
        assertThat(now.get("status").asString()).isEqualTo("HELD")

        val pay = call(
            "POST", "/api/v1/payments/online",
            mapOf("invoiceIds" to listOf(now.get("invoiceId").asString()), "gateway" to "paymob", "method" to "CARD", "returnUrl" to "taallam://payments/done"),
            b, mapOf("Idempotency-Key" to key()),
        ).expect(201)
        assertThat(paymobWebhook(paymobCallback(pay.get("paymentId").asString().replace("-", ""), 910_301, 15_001, success = true))).isEqualTo(200)
        drain()
        val cancelled = call("POST", "/api/v1/tutoring/bookings/${now.get("id").asString()}/cancel", token = b).expect(200)
        assertThat(cancelled.get("refund").get("amountMinor").asLong()).isEqualTo(7_501) // half of 150.01, rounded half up
        val asked = tx.asSystem(tenant) { jdbc.queryForList("select amount_minor from finance.payment_reversal where status = 'REQUESTED'", Long::class.java) }
        assertThat(asked).containsExactly(7_501L)
    }
}
