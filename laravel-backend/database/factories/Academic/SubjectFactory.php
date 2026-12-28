<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Subject> */
final class SubjectFactory extends Factory
{
    protected $model = Subject::class;

    public function definition(): array
    {
        return ['code' => 'S'.Str::upper(Str::random(8)), 'name' => ['ar' => 'مادة'], 'category' => 'CORE'];
    }
}
