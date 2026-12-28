<?php

declare(strict_types=1);

use App\Platform\Money\CurrencyCode;
use App\Platform\Money\CurrencyMismatch;
use App\Platform\Money\ExchangeRate;
use App\Platform\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;

/* Port of the Kotlin MoneyTest (shared-kernel) and MoneyPropertyTest (finance). */

/** @param list<Money> $parts @return list<int> */
function minors(array $parts): array
{
    return array_map(fn (Money $m): int => $m->amountMinor, $parts);
}

it('adds and subtracts in the same currency', function (): void {
    $a = Money::of('100.50', CurrencyCode::egp());
    $b = Money::of('0.75', CurrencyCode::egp());

    expect($a->plus($b))->toEqual(new Money(10125, CurrencyCode::egp()))
        ->and($a->minus($b))->toEqual(new Money(9975, CurrencyCode::egp()));
});

it('rejects mixed currencies', function (): void {
    expect(fn (): Money => (new Money(1, CurrencyCode::egp()))->plus(new Money(1, CurrencyCode::usd())))->toThrow(CurrencyMismatch::class);
});

it('rejects amounts with more decimals than the currency allows', function (): void {
    expect(fn (): Money => Money::of('1.005', CurrencyCode::egp()))->toThrow(RoundingNecessaryException::class);
});

it('allocates three installments of 1000 EGP exactly', function (): void {
    $parts = Money::of('1000.00', CurrencyCode::egp())->allocateEvenly(3);

    expect(minors($parts))->toBe([33334, 33333, 33333])
        ->and(Money::sum($parts, CurrencyCode::egp()))->toEqual(Money::of('1000.00', CurrencyCode::egp()));
});

it('allocates by percentage shares', function (): void {
    $parts = (new Money(100_001, CurrencyCode::egp()))->allocate(['40', '35', '25']);

    // the remainder goes to the largest fraction (.40)
    expect(minors($parts))->toBe([40_001, 35_000, 25_000]);
});

it('always allocates parts that sum to the total', function (): void {
    mt_srand(20261210);
    foreach (range(1, 200) as $_) {
        $amount = mt_rand(-10_000_000, 10_000_000);
        $ratios = array_map(fn (): int => mt_rand(0, 99), range(1, mt_rand(1, 11)));
        if (array_sum($ratios) === 0) {
            $ratios[0] = 1;
        }

        $parts = (new Money($amount, CurrencyCode::egp()))->allocate($ratios);
        expect($parts)->toHaveCount(count($ratios))->and(array_sum(minors($parts)))->toBe($amount);
    }
});

it('rounds percent half even', function (): void {
    expect((new Money(1005, CurrencyCode::egp()))->percent('10'))->toEqual(new Money(100, CurrencyCode::egp()))
        ->and((new Money(1015, CurrencyCode::egp()))->percent('10'))->toEqual(new Money(102, CurrencyCode::egp()))
        ->and((new Money(250, CurrencyCode::egp()))->percent('1'))->toEqual(new Money(2, CurrencyCode::egp()))
        ->and((new Money(350, CurrencyCode::egp()))->percent('1'))->toEqual(new Money(4, CurrencyCode::egp()));
});

it('formats with minor digits', function (): void {
    expect((string) new Money(123456, CurrencyCode::egp()))->toBe('1234.56 EGP')
        ->and((string) new Money(-150, CurrencyCode::egp()))->toBe('-1.50 EGP')
        ->and((string) new Money(5, CurrencyCode::egp()))->toBe('0.05 EGP')
        ->and((string) new Money(1500, CurrencyCode::of('JPY')))->toBe('1500 JPY')
        ->and((string) new Money(1500, CurrencyCode::of('KWD')))->toBe('1.500 KWD')
        ->and(json_encode(new Money(10125, CurrencyCode::egp())))->toBe('{"amountMinor":10125,"currency":"EGP"}');
});

it('converts with an exchange rate', function (): void {
    $rate = new ExchangeRate(CurrencyCode::usd(), CurrencyCode::egp(), '48.12345678', new DateTimeImmutable('2026-01-01'));

    expect($rate->convert(Money::of('10.00', CurrencyCode::usd())))->toEqual(Money::of('481.23', CurrencyCode::egp()));
});

it('validates currency codes and overflow', function (): void {
    expect(fn (): CurrencyCode => CurrencyCode::of('egp'))->toThrow(InvalidArgumentException::class, 'Invalid ISO 4217 code')
        ->and(fn (): CurrencyCode => CurrencyCode::of('ABC'))->toThrow(InvalidArgumentException::class, 'Unknown ISO 4217 code')
        ->and(fn (): Money => (new Money(PHP_INT_MAX, CurrencyCode::egp()))->plus(new Money(1, CurrencyCode::egp())))->toThrow(ArithmeticError::class)
        ->and(fn (): Money => (new Money(PHP_INT_MAX, CurrencyCode::egp()))->times(2))->toThrow(ArithmeticError::class);
});

// MoneyPropertyTest (AT-4.1): money arithmetic never creates or loses a piastre.

/** n positive shares with up to 2 decimals that total exactly 100. @return list<BigDecimal> */
function shares(int $n): array
{
    $cuts = array_map(fn (): int => mt_rand(1, 9_999), range(1, max(0, $n - 1)));
    $cuts = $n > 1 ? array_values(array_unique($cuts)) : [];
    sort($cuts);
    $points = [0, ...$cuts, 10_000];
    $shares = [];
    for ($i = 1, $count = count($points); $i < $count; $i++) {
        if ($points[$i] - $points[$i - 1] > 0) {
            $shares[] = BigDecimal::ofUnscaledValue($points[$i] - $points[$i - 1], 2);
        }
    }

    return $shares;
}

it('preserves every line total in installment splits', function (): void {
    mt_srand(20261210);
    foreach (range(1, 2_000) as $_) {
        $parts = shares(mt_rand(1, 12));
        $lines = array_map(fn (): Money => new Money(mt_rand(0, 49_999_999), CurrencyCode::egp()), range(1, mt_rand(1, 7)));
        $split = array_map(fn (Money $line): array => $line->allocate($parts), $lines);

        foreach ($split as $l => $pieces) {
            expect(array_sum(minors($pieces)))->toBe($lines[$l]->amountMinor);
            foreach ($pieces as $p => $piece) {
                $exact = BigDecimal::of($lines[$l]->amountMinor)->multipliedBy($parts[$p])->dividedBy(100, 6, RoundingMode::HalfEven);
                expect(BigDecimal::of($piece->amountMinor)->minus($exact)->abs()->isLessThanOrEqualTo(1))->toBeTrue()
                    ->and($piece->amountMinor)->toBeGreaterThanOrEqual(0);
            }
        }
    }
});

it('spreads discounts over capacities without exceeding one', function (): void {
    mt_srand(20261211);
    foreach (range(1, 2_000) as $_) {
        $caps = array_map(fn (): int => mt_rand(1, 4_999_999), range(1, mt_rand(1, 9)));
        $amount = mt_rand(1, array_sum($caps));

        $parts = (new Money($amount, CurrencyCode::egp()))->allocate($caps);
        expect(array_sum(minors($parts)))->toBe($amount);
        foreach ($parts as $i => $part) {
            expect($part->amountMinor)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($caps[$i]);
        }
    }
});

it('keeps percent discounts within half a minor unit and within the base', function (): void {
    mt_srand(20261212);
    foreach (range(1, 5_000) as $_) {
        $base = new Money(mt_rand(0, 99_999_999), CurrencyCode::egp());
        $pct = BigDecimal::ofUnscaledValue(mt_rand(1, 10_000), 2);

        $discount = $base->percent($pct);
        $exact = BigDecimal::of($base->amountMinor)->multipliedBy($pct)->dividedBy(100, 10, RoundingMode::Unnecessary);
        expect(BigDecimal::of($discount->amountMinor)->minus($exact)->abs()->isLessThanOrEqualTo('0.5'))->toBeTrue()
            ->and($discount->amountMinor)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($base->amountMinor);
    }
});
