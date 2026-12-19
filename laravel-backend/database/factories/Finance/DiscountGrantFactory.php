<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\DiscountGrant;
use App\Modules\Finance\Models\DiscountRule;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DiscountGrant> */
final class DiscountGrantFactory extends Factory
{
    protected $model = DiscountGrant::class;

    public function definition(): array
    {
        return ['student_id' => (string) Str::uuid7(), 'rule_id' => DiscountRule::factory(), 'amount_minor' => 100, 'currency' => 'EGP', 'status' => 'PENDING'];
    }
}
