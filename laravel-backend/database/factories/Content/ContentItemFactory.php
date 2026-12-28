<?php

declare(strict_types=1);

namespace Database\Factories\Content;

use App\Modules\Content\Models\ContentItem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ContentItem> */
final class ContentItemFactory extends Factory
{
    protected $model = ContentItem::class;

    public function definition(): array
    {
        return ['owner_teacher_id' => (string) Str::uuid7(), 'branch_id' => (string) Str::uuid7(), 'subject_id' => (string) Str::uuid7(), 'kind' => 'DOC', 'title' => ['ar' => 'درس'], 'body' => ['type' => 'doc', 'content' => []], 'file_ids' => []];
    }
}
