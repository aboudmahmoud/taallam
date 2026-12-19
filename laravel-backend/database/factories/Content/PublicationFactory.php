<?php

declare(strict_types=1);

namespace Database\Factories\Content;

use App\Modules\Content\Models\ContentItem;
use App\Modules\Content\Models\Publication;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Publication> */
final class PublicationFactory extends Factory
{
    protected $model = Publication::class;

    public function definition(): array
    {
        return ['item_id' => ContentItem::factory(), 'class_section_id' => (string) Str::uuid7(), 'visible_from' => now()];
    }
}
