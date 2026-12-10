package app.taallam.kernel

import java.math.BigDecimal
import java.math.RoundingMode
import java.util.Currency

/**
 * ISO 4217 currency code. Stores the code only; the number of minor digits comes from the JDK currency table.
 */
@JvmInline
value class CurrencyCode(val code: String) {
    init {
        require(code.length == 3 && code.all { it in 'A'..'Z' }) { "Invalid ISO 4217 code: $code" }
        require(runCatching { Currency.getInstance(code) }.isSuccess) { "Unknown ISO 4217 code: $code" }
    }

    val minorDigits: Int get() = Currency.getInstance(code).defaultFractionDigits.coerceAtLeast(0)

    override fun toString(): String = code

    companion object {
        val EGP = CurrencyCode("EGP")
        val USD = CurrencyCode("USD")
    }
}

/**
 * An amount of money as integer minor units plus currency (ADR-0010). Never uses floating point.
 */
data class Money(val amountMinor: Long, val currency: CurrencyCode) : Comparable<Money> {

    operator fun plus(other: Money): Money = sameCurrency(other).let { Money(Math.addExact(amountMinor, other.amountMinor), currency) }

    operator fun minus(other: Money): Money = sameCurrency(other).let { Money(Math.subtractExact(amountMinor, other.amountMinor), currency) }

    operator fun unaryMinus(): Money = Money(Math.negateExact(amountMinor), currency)

    operator fun times(factor: Int): Money = Money(Math.multiplyExact(amountMinor, factor.toLong()), currency)

    override fun compareTo(other: Money): Int = sameCurrency(other).let { amountMinor.compareTo(other.amountMinor) }

    val isZero: Boolean get() = amountMinor == 0L
    val isPositive: Boolean get() = amountMinor > 0L
    val isNegative: Boolean get() = amountMinor < 0L

    fun min(other: Money): Money = if (this <= other) this else other
    fun max(other: Money): Money = if (this >= other) this else other

    /** Percentage of this amount (e.g. a 12.5 % discount), rounded half-even to the minor unit. */
    fun percent(pct: BigDecimal, rounding: RoundingMode = RoundingMode.HALF_EVEN): Money {
        val v = BigDecimal.valueOf(amountMinor).multiply(pct).divide(BigDecimal(100), 0, rounding)
        return Money(v.longValueExact(), currency)
    }

    /**
     * Splits the amount by integer or decimal ratios using the largest-remainder method.
     * The parts always sum exactly to this amount.
     */
    fun allocate(ratios: List<BigDecimal>): List<Money> {
        require(ratios.isNotEmpty()) { "At least one ratio is required" }
        require(ratios.all { it.signum() >= 0 }) { "Ratios must be non-negative" }
        val total = ratios.fold(BigDecimal.ZERO, BigDecimal::add)
        require(total.signum() > 0) { "Ratios must not all be zero" }
        val amount = BigDecimal.valueOf(amountMinor)
        val exact = ratios.map { amount.multiply(it).divide(total, 10, RoundingMode.DOWN) }
        val floors = exact.map { it.setScale(0, RoundingMode.DOWN).longValueExact() }.toMutableList()
        var remainder = amountMinor - floors.sum()
        val step = if (remainder >= 0) 1L else -1L
        val order = exact.indices.sortedByDescending { (exact[it] - BigDecimal.valueOf(floors[it])).abs() }
        var i = 0
        while (remainder != 0L) {
            val idx = order[i % order.size]
            floors[idx] += step
            remainder -= step
            i++
        }
        return floors.map { Money(it, currency) }
    }

    fun allocateEvenly(parts: Int): List<Money> = allocate(List(parts) { BigDecimal.ONE })

    fun toDecimal(): BigDecimal = BigDecimal.valueOf(amountMinor, currency.minorDigits)

    private fun sameCurrency(other: Money) {
        if (other.currency != currency) throw CurrencyMismatchException(currency, other.currency)
    }

    override fun toString(): String = "${toDecimal().toPlainString()} $currency"

    companion object {
        fun zero(currency: CurrencyCode) = Money(0, currency)

        fun of(decimal: BigDecimal, currency: CurrencyCode): Money =
            Money(decimal.setScale(currency.minorDigits, RoundingMode.UNNECESSARY).unscaledValue().longValueExact(), currency)

        fun of(decimal: String, currency: CurrencyCode): Money = of(BigDecimal(decimal), currency)

        fun sum(items: Iterable<Money>, currency: CurrencyCode): Money = items.fold(zero(currency), Money::plus)
    }
}

class CurrencyMismatchException(a: CurrencyCode, b: CurrencyCode) :
    IllegalArgumentException("Cannot combine $a and $b amounts")
