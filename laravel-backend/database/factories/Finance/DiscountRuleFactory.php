<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\DiscountRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DiscountRule> */
final class DiscountRuleFactory extends Factory
{
    protected $model = DiscountRule::class;

    public function definition(): array
    {
        return ['name' => ['ar' => Str::random(20)], 'kind' => 'MANUAL', 'value_type' => 'PERCENT', 'value' => '10', 'conditions' => [], 'fee_item_ids' => [], 'requires_approval' => true];
    }
}
