package app.taallam.finance.internal

import app.taallam.kernel.CurrencyCode
import app.taallam.kernel.Money
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.api.Test
import java.math.BigDecimal
import java.math.RoundingMode
import kotlin.random.Random

/**
 * AT-4.1: money arithmetic used by finance never creates or loses a piastre. Random structures are split into installments
 * and discounts are spread over lines exactly as FeeService and Billing do; every split must add back to its whole and
 * each part must be within one minor unit of its exact share.
 */
class MoneyPropertyTest {
    private val egp = CurrencyCode.EGP
    private val random = Random(20261210)

    private fun shares(n: Int): List<BigDecimal> {
        // n positive shares with up to 2 decimals that total exactly 100.
        val cuts = List(n - 1) { random.nextInt(1, 10_000) }.sorted().distinct()
        val points = listOf(0) + cuts + 10_000
        return points.zipWithNext { a, b -> BigDecimal.valueOf((b - a).toLong(), 2) }.filter { it.signum() > 0 }
    }

    @Test
    fun `installment splits preserve every line total`() {
        repeat(2_000) {
            val parts = shares(random.nextInt(1, 13))
            assertThat(parts.fold(BigDecimal.ZERO, BigDecimal::add)).isEqualByComparingTo("100")
            val lines = List(random.nextInt(1, 8)) { Money(random.nextLong(0, 50_000_000), egp) }
            val split = lines.map { it.allocate(parts) }
            split.zip(lines).forEach { (pieces, whole) ->
                assertThat(pieces.sumOf { it.amountMinor }).isEqualTo(whole.amountMinor)
                pieces.zip(parts).forEach { (piece, pct) ->
                    val exact = BigDecimal.valueOf(whole.amountMinor).multiply(pct).divide(BigDecimal(100), 6, RoundingMode.HALF_EVEN)
                    assertThat(BigDecimal.valueOf(piece.amountMinor).subtract(exact).abs()).isLessThanOrEqualTo(BigDecimal.ONE)
                    assertThat(piece.amountMinor).isGreaterThanOrEqualTo(0)
                }
            }
            // Installment invoices (column sums) add up to the structure total.
            val perInstallment = parts.indices.map { i -> split.sumOf { it[i].amountMinor } }
            assertThat(perInstallment.sum()).isEqualTo(lines.sumOf { it.amountMinor })
        }
    }

    @Test
    fun `discounts spread over capacities never exceed a capacity and add up`() {
        repeat(2_000) {
            val caps = List(random.nextInt(1, 10)) { random.nextLong(1, 5_000_000) }
            val amount = random.nextLong(1, caps.sum() + 1)
            val parts = Money(amount, egp).allocate(caps.map { BigDecimal.valueOf(it) })
            assertThat(parts.sumOf { it.amountMinor }).isEqualTo(amount)
            parts.zip(caps).forEach { (p, cap) -> assertThat(p.amountMinor).isBetween(0L, cap) }
        }
    }

    @Test
    fun `percent discounts round half-even and stay within the base`() {
        repeat(5_000) {
            val base = Money(random.nextLong(0, 100_000_000), egp)
            val pct = BigDecimal.valueOf(random.nextLong(1, 10_001), 2)
            val d = base.percent(pct)
            val exact = BigDecimal.valueOf(base.amountMinor).multiply(pct).divide(BigDecimal(100))
            assertThat(BigDecimal.valueOf(d.amountMinor).subtract(exact).abs()).isLessThanOrEqualTo(BigDecimal("0.5"))
            assertThat(d.amountMinor).isBetween(0L, base.amountMinor)
        }
        assertThat(Money(250, egp).percent(BigDecimal("1"))).isEqualTo(Money(2, egp)) // 2.5 → 2 (to even)
        assertThat(Money(350, egp).percent(BigDecimal("1"))).isEqualTo(Money(4, egp)) // 3.5 → 4 (to even)
    }

    @Test
    fun `display amounts are exact decimal strings`() {
        assertThat(Signatures.major(0)).isEqualTo("0.00")
        assertThat(Signatures.major(5)).isEqualTo("0.05")
        assertThat(Signatures.major(1_234_567)).isEqualTo("12345.67")
        assertThat(Signatures.major(-150)).isEqualTo("-1.50")
    }
}
