<?php

declare(strict_types=1);

namespace App\Platform\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use InvalidArgumentException;

/** Rate to convert one unit of `base` into `quote`; stored as DECIMAL(18,8) (Kotlin `ExchangeRate`). */
final readonly class ExchangeRate
{
    public BigDecimal $rate;

    public function __construct(
        public CurrencyCode $base,
        public CurrencyCode $quote,
        BigDecimal|string $rate,
        public DateTimeImmutable $validFrom,
    ) {
        $this->rate = BigDecimal::of($rate);
        if (! $this->rate->isPositive()) {
            throw new InvalidArgumentException('Rate must be positive');
        }
        if ($base->equals($quote)) {
            throw new InvalidArgumentException('Base and quote must differ');
        }
    }

    public function convert(Money $money): Money
    {
        if (! $money->currency->equals($this->base)) {
            throw new InvalidArgumentException("Expected {$this->base} but got {$money->currency}");
        }
        $major = $money->toDecimal()->multipliedBy($this->rate);

        return Money::of($major->toScale($this->quote->minorDigits(), RoundingMode::HalfEven), $this->quote);
    }
}
