<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\StructureNode;
use App\Modules\Academic\Models\StructureNodeType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StructureNode> */
final class StructureNodeFactory extends Factory
{
    protected $model = StructureNode::class;

    public function definition(): array
    {
        return ['code' => 'N'.Str::upper(Str::random(8)), 'branch_id' => (string) Str::uuid7(), 'type_id' => StructureNodeType::factory(), 'name' => ['ar' => 'عقدة'], 'sort_order' => 0];
    }
}
