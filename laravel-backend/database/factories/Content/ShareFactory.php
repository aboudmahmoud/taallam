<?php

declare(strict_types=1);

namespace Database\Factories\Content;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Models\Share;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Share> */
final class ShareFactory extends Factory
{
    protected $model = Share::class;

    public function definition(): array
    {
        return ['item_id' => ContentItem::factory(), 'teacher_id' => (string) Str::uuid7(), 'mode' => 'VIEW'];
    }
}
