<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\ClassSection;
use App\Modules\Academic\Models\StructureNode;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ClassSection> */
final class ClassSectionFactory extends Factory
{
    protected $model = ClassSection::class;

    public function definition(): array
    {
        return ['code' => 'C'.Str::upper(Str::random(8)), 'grade_node_id' => StructureNode::factory(), 'academic_year_id' => AcademicYear::factory(), 'name' => ['ar' => 'فصل']];
    }
}
