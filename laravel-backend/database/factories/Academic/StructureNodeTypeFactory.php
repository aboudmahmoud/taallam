<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\StructureNodeType;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StructureNodeType> */
final class StructureNodeTypeFactory extends Factory
{
    protected $model = StructureNodeType::class;

    public function definition(): array
    {
        return ['type_key' => 'T'.Str::upper(Str::random(8)), 'label' => ['ar' => 'نوع'], 'depth' => 0];
    }
}
