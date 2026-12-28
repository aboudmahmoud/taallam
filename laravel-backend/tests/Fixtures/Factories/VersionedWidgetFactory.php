<?php

declare(strict_types=1);

namespace Tests\Fixtures\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\VersionedWidget;

/** @extends Factory<VersionedWidget> */
final class VersionedWidgetFactory extends Factory
{
    protected $model = VersionedWidget::class;

    public function definition(): array
    {
        return ['name' => 'versioned-'.Str::lower(Str::random(12))];
    }
}
