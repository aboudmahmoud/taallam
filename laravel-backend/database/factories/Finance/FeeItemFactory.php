<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\FeeItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<FeeItem> */
final class FeeItemFactory extends Factory
{
    protected $model = FeeItem::class;

    public function definition(): array
    {
        return ['code' => Str::random(20), 'name' => ['ar' => 'رسوم'], 'kind' => 'TUITION'];
    }
}
