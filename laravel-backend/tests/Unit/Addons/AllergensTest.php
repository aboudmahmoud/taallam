<?php

declare(strict_types=1);

use App\Modules\Addons\Canteen\Allergens;

it('matches an allergy across languages and keeps peanuts apart from tree nuts', function (): void {
    expect(Allergens::conflict(['Peanuts'], ['فول سوداني']))->toBe('Peanuts')
        ->and(Allergens::conflict(['حساسية من الحليب'], ['Milk powder']))->toBe('حساسية من الحليب')
        ->and(Allergens::conflict(['Peanuts'], ['مكسرات']))->toBeNull()
        ->and(Allergens::conflict(['shellfish'], ['fish']))->toBeNull()
        ->and(Allergens::conflict(['fish'], ['سمك']))->toBe('fish')
        ->and(Allergens::conflict(['الفراولة'], ['strawberries']))->toBe('الفراولة')
        ->and(Allergens::conflict(['kiwi'], ['Kiwi fruit']))->toBe('kiwi')
        ->and(Allergens::conflict([], ['milk']))->toBeNull();
});
