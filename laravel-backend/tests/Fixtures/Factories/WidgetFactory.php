<?php

declare(strict_types=1);

namespace Tests\Fixtures\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\Widget;

/** @extends Factory<Widget> */
final class WidgetFactory extends Factory
{
    protected $model = Widget::class;

    public function definition(): array
    {
        return ['name' => 'widget-'.Str::lower(Str::random(12))];
    }
}
