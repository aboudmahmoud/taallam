<?php

declare(strict_types=1);

use App\Platform\Money\CurrencyCode;
use App\Platform\Money\Money;
use App\Platform\Money\MoneyCast;
use Illuminate\Database\Eloquent\Model;

it('maps Money to a minor-units column and a currency column', function (): void {
    $model = new class extends Model
    {
        protected function casts(): array
        {
            return ['total' => MoneyCast::class.':total_minor,currency'];
        }
    };

    $model->setAttribute('total', new Money(10125, CurrencyCode::egp()));

    expect($model->getAttributes())->toBe(['total_minor' => 10125, 'currency' => 'EGP'])
        ->and($model->getAttribute('total'))->toEqual(new Money(10125, CurrencyCode::egp()))
        ->and(fn () => $model->setAttribute('total', 10125))->toThrow(InvalidArgumentException::class);

    $model->setAttribute('total', null);
    expect($model->getAttribute('total'))->toBeNull();
});
