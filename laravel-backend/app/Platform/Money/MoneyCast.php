<?php

declare(strict_types=1);

namespace App\Platform\Money;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Money over two columns, BIGINT minor units + CHAR(3) currency (03 §4.4):
 * `'total' => MoneyCast::class.':total_minor,currency'`.
 *
 * @implements CastsAttributes<?Money, mixed>
 */
final readonly class MoneyCast implements CastsAttributes
{
    public function __construct(private string $amountColumn, private string $currencyColumn = 'currency') {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?Money
    {
        $amount = $attributes[$this->amountColumn] ?? null;
        $currency = $attributes[$this->currencyColumn] ?? null;
        if ($amount === null || ! is_string($currency)) {
            return null;
        }

        return new Money((int) $amount, CurrencyCode::of($currency));
    }

    /** @return array<string, int|string|null> */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$this->amountColumn => null];
        }
        if (! $value instanceof Money) {
            throw new InvalidArgumentException("{$key} must be Money");
        }

        return [$this->amountColumn => $value->amountMinor, $this->currencyColumn => $value->currency->code];
    }
}
