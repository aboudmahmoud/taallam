<?php

declare(strict_types=1);

namespace Database\Factories\Content;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Models\ContentVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ContentVersion> */
final class ContentVersionFactory extends Factory
{
    protected $model = ContentVersion::class;

    public function definition(): array
    {
        return ['item_id' => ContentItem::factory(), 'number' => 1, 'kind' => 'DOC', 'title' => ['ar' => 'درس'], 'file_ids' => [], 'published_at' => now()];
    }
}
