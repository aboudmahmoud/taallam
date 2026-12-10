package app.taallam.kernel

import java.math.BigDecimal
import java.math.RoundingMode
import java.time.LocalDate

/** Rate to convert one unit of [base] into [quote]. Stored as numeric(18,8). */
data class ExchangeRate(val base: CurrencyCode, val quote: CurrencyCode, val rate: BigDecimal, val validFrom: LocalDate) {
    init {
        require(rate.signum() > 0) { "Rate must be positive" }
        require(base != quote) { "Base and quote must differ" }
    }

    fun convert(money: Money): Money {
        require(money.currency == base) { "Expected $base but got ${money.currency}" }
        val major = money.toDecimal().multiply(rate)
        return Money.of(major.setScale(quote.minorDigits, RoundingMode.HALF_EVEN), quote)
    }
}
