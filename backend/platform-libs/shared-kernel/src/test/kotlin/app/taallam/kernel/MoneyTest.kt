package app.taallam.kernel

import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.RepeatedTest
import org.junit.jupiter.api.Test
import java.math.BigDecimal
import java.time.LocalDate
import kotlin.random.Random

class MoneyTest {
    private val egp = CurrencyCode.EGP

    @Test
    fun `adds and subtracts in the same currency`() {
        val a = Money.of("100.50", egp)
        val b = Money.of("0.75", egp)
        assertThat(a + b).isEqualTo(Money(10125, egp))
        assertThat(a - b).isEqualTo(Money(9975, egp))
    }

    @Test
    fun `rejects mixed currencies`() {
        assertThatThrownBy { Money(1, egp) + Money(1, CurrencyCode.USD) }.isInstanceOf(CurrencyMismatchException::class.java)
    }

    @Test
    fun `rejects amounts with more decimals than the currency allows`() {
        assertThatThrownBy { Money.of("1.005", egp) }.isInstanceOf(ArithmeticException::class.java)
    }

    @Test
    fun `allocates three installments of 1000 EGP exactly`() {
        val parts = Money.of("1000.00", egp).allocateEvenly(3)
        assertThat(parts.map { it.amountMinor }).containsExactly(33334, 33333, 33333)
        assertThat(Money.sum(parts, egp)).isEqualTo(Money.of("1000.00", egp))
    }

    @Test
    fun `allocates by percentage shares`() {
        val parts = Money(100_001, egp).allocate(listOf(BigDecimal("40"), BigDecimal("35"), BigDecimal("25")))
        assertThat(parts.sumOf { it.amountMinor }).isEqualTo(100_001)
        assertThat(parts.map { it.amountMinor }).containsExactly(40_001, 35_000, 25_000) // remainder goes to largest fraction (.40)
    }

    @RepeatedTest(200)
    fun `allocation property - parts always sum to the total`() {
        val amount = Random.nextLong(-10_000_000, 10_000_000)
        val ratios = List(Random.nextInt(1, 12)) { BigDecimal(Random.nextInt(0, 100)) }.let {
            if (it.all { r -> r.signum() == 0 }) it.mapIndexed { i, r -> if (i == 0) BigDecimal.ONE else r } else it
        }
        val parts = Money(amount, egp).allocate(ratios)
        assertThat(parts).hasSize(ratios.size)
        assertThat(parts.sumOf { it.amountMinor }).isEqualTo(amount)
    }

    @Test
    fun `percent rounds half even`() {
        assertThat(Money(1005, egp).percent(BigDecimal("10"))).isEqualTo(Money(100, egp))
        assertThat(Money(1015, egp).percent(BigDecimal("10"))).isEqualTo(Money(102, egp))
    }

    @Test
    fun `formats with minor digits`() {
        assertThat(Money(123456, egp).toString()).isEqualTo("1234.56 EGP")
    }

    @Test
    fun `converts with an exchange rate`() {
        val rate = ExchangeRate(CurrencyCode.USD, egp, BigDecimal("48.12345678"), LocalDate.of(2026, 1, 1))
        assertThat(rate.convert(Money.of("10.00", CurrencyCode.USD))).isEqualTo(Money.of("481.23", egp))
    }
}
