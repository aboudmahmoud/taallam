<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\Room;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Room> */
final class RoomFactory extends Factory
{
    protected $model = Room::class;

    public function definition(): array
    {
        return ['code' => 'R'.Str::upper(Str::random(8)), 'branch_id' => (string) Str::uuid7(), 'name' => ['ar' => 'قاعة'], 'kind' => 'CLASSROOM'];
    }
}
