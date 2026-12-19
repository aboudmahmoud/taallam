<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\ElectiveGroup;
use App\Modules\Curriculum\Models\ElectiveMember;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ElectiveMember> */
final class ElectiveMemberFactory extends Factory
{
    protected $model = ElectiveMember::class;

    public function definition(): array
    {
        return ['student_id' => (string) Str::uuid7(), 'elective_group_id' => ElectiveGroup::factory(), 'valid_from' => '2026-09-01'];
    }
}
