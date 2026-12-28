<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\FeeItem;
use App\Modules\Finance\Models\FeeStructure;
use App\Modules\Finance\Models\FeeStructureLine;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<FeeStructureLine> */
final class FeeStructureLineFactory extends Factory
{
    protected $model = FeeStructureLine::class;

    public function definition(): array
    {
        return ['amount_minor' => random_int(1, 1000000), 'structure_id' => FeeStructure::factory(), 'fee_item_id' => FeeItem::factory()];
    }
}
