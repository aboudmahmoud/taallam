package app.taallam

import app.taallam.testsupport.FinanceTest
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.time.LocalDate
import java.util.concurrent.Callable
import java.util.concurrent.Executors
import java.util.concurrent.TimeUnit

/**
 * AT-4.3: 200 payments posted concurrently (20 threads, 10 students) get receipts numbered exactly 1..200 for the branch
 * and year — no gaps, no duplicates — even when some requests in the mix fail and roll back.
 */
class ReceiptSequenceIT : FinanceTest() {
    @Test
    fun `200 concurrent payments get gap-free receipts`() {
        val today = schoolToday()
        val f = feeSchool("fin-seq", "+201000004301")
        val token = f.s.token
        val students = (1..10).map { i -> createStudent(f.s, "طالب $i").also { enroll(f.s, it, "G1-A", today.minusDays(30)) } }
        assign(f, studentIds = students)

        val pool = Executors.newFixedThreadPool(20)
        val tasks = (0 until 220).map { i ->
            Callable {
                val student = students[i % students.size]
                // Every 11th request overpays and must fail without consuming a number.
                val amount = if (i % 11 == 10) 900_000_000L else 1_000L
                pay(token, mapOf("studentId" to student, "method" to "TRANSFER", "amount" to money(amount), "reference" to "TRX-$i"))
            }
        }
        val responses = pool.invokeAll(tasks).map { it.get(120, TimeUnit.SECONDS) }
        pool.shutdown()

        val ok = responses.filter { it.status == 201 }
        assertThat(responses.count { it.status == 422 }).isEqualTo(20)
        assertThat(ok).hasSize(200)
        val numbers = ok.map { it.body!!.get("receiptNumber").asString().substringAfterLast('-').toLong() }.sorted()
        assertThat(numbers).isEqualTo((1L..200L).toList())

        // Every payment reached the ledger once: 200 × 10.00 collected.
        val collected = call("GET", "/api/v1/finance/reports/daily-collections?from=$today&to=$today", token = token).expect(200)
        assertThat(collected.get("totals").get("gross").asLong()).isEqualTo(200_000)
        assertThat(collected.get("totals").get("count").asLong()).isEqualTo(200)
    }
}
