<?php

declare(strict_types=1);

namespace App\Platform\Money;

use ArithmeticError;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An amount as integer minor units plus currency (ADR-0010, Kotlin `Money`). Never floats;
 * overflow throws instead of wrapping. JSON: `{"amountMinor": 10125, "currency": "EGP"}`.
 */
final readonly class Money implements JsonSerializable, Stringable
{
    public function __construct(public int $amountMinor, public CurrencyCode $currency) {}

    public static function zero(CurrencyCode $currency): self
    {
        return new self(0, $currency);
    }

    /** From a decimal (`"100.50"`); more decimals than the currency has → RoundingNecessaryException. */
    public static function of(BigDecimal|string $decimal, CurrencyCode $currency): self
    {
        $scaled = BigDecimal::of($decimal)->toScale($currency->minorDigits(), RoundingMode::Unnecessary);

        return new self($scaled->getUnscaledValue()->toInt(), $currency);
    }

    /** @param iterable<self> $items */
    public static function sum(iterable $items, CurrencyCode $currency): self
    {
        $total = self::zero($currency);
        foreach ($items as $item) {
            $total = $total->plus($item);
        }

        return $total;
    }

    public function plus(self $other): self
    {
        $this->sameCurrency($other);

        return new self(self::exact($this->amountMinor + $other->amountMinor), $this->currency);
    }

    public function minus(self $other): self
    {
        $this->sameCurrency($other);

        return new self(self::exact($this->amountMinor - $other->amountMinor), $this->currency);
    }

    public function negate(): self
    {
        return new self(self::exact(-$this->amountMinor), $this->currency);
    }

    public function times(int $factor): self
    {
        return new self(self::exact($this->amountMinor * $factor), $this->currency);
    }

    public function compareTo(self $other): int
    {
        $this->sameCurrency($other);

        return $this->amountMinor <=> $other->amountMinor;
    }

    public function equals(self $other): bool
    {
        return $this->amountMinor === $other->amountMinor && $this->currency->equals($other->currency);
    }

    public function isZero(): bool
    {
        return $this->amountMinor === 0;
    }

    public function isPositive(): bool
    {
        return $this->amountMinor > 0;
    }

    public function isNegative(): bool
    {
        return $this->amountMinor < 0;
    }

    public function min(self $other): self
    {
        return $this->compareTo($other) <= 0 ? $this : $other;
    }

    public function max(self $other): self
    {
        return $this->compareTo($other) >= 0 ? $this : $other;
    }

    /** Percentage of this amount (e.g. a 12.5 % discount), rounded half-even to the minor unit. */
    public function percent(BigDecimal|string|int $pct, RoundingMode $rounding = RoundingMode::HalfEven): self
    {
        $value = BigDecimal::of($this->amountMinor)->multipliedBy($pct)->dividedBy(100, 0, $rounding);

        return new self($value->toInt(), $this->currency);
    }

    /**
     * Splits the amount by integer or decimal ratios with the largest-remainder method; the
     * parts always sum exactly to this amount. Same algorithm and tie order as Kotlin.
     *
     * @param  list<BigDecimal|string|int>  $ratios
     * @return list<self>
     */
    public function allocate(array $ratios): array
    {
        if ($ratios === []) {
            throw new InvalidArgumentException('At least one ratio is required');
        }
        $ratios = array_map(BigDecimal::of(...), $ratios);
        $total = BigDecimal::zero();
        foreach ($ratios as $ratio) {
            if ($ratio->isNegative()) {
                throw new InvalidArgumentException('Ratios must be non-negative');
            }
            $total = $total->plus($ratio);
        }
        if (! $total->isPositive()) {
            throw new InvalidArgumentException('Ratios must not all be zero');
        }

        $amount = BigDecimal::of($this->amountMinor);
        $exact = array_map(static fn (BigDecimal $r): BigDecimal => $amount->multipliedBy($r)->dividedBy($total, 10, RoundingMode::Down), $ratios);
        $floors = array_map(static fn (BigDecimal $e): int => $e->toScale(0, RoundingMode::Down)->toInt(), $exact);

        $remainder = $this->amountMinor - array_sum($floors);
        $step = $remainder >= 0 ? 1 : -1;
        $order = array_keys($exact);
        usort($order, static fn (int $a, int $b): int => $exact[$b]->minus($floors[$b])->abs()->compareTo($exact[$a]->minus($floors[$a])->abs()));

        for ($i = 0; $remainder !== 0; $i++) {
            $floors[$order[$i % count($order)]] += $step;
            $remainder -= $step;
        }

        return array_values(array_map(fn (int $minor): self => new self($minor, $this->currency), $floors));
    }

    /** @return list<self> */
    public function allocateEvenly(int $parts): array
    {
        return $this->allocate(array_fill(0, $parts, 1));
    }

    public function toDecimal(): BigDecimal
    {
        return BigDecimal::ofUnscaledValue($this->amountMinor, $this->currency->minorDigits());
    }

    public function __toString(): string
    {
        return $this->toDecimal()->toString().' '.$this->currency;
    }

    /** @return array{amountMinor: int, currency: string} */
    public function jsonSerialize(): array
    {
        return ['amountMinor' => $this->amountMinor, 'currency' => $this->currency->code];
    }

    private function sameCurrency(self $other): void
    {
        if (! $other->currency->equals($this->currency)) {
            throw new CurrencyMismatch($this->currency, $other->currency);
        }
    }

    private static function exact(int|float $value): int
    {
        if (! is_int($value)) {
            throw new ArithmeticError('Money overflow');
        }

        return $value;
    }
}
