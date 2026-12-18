<?php

declare(strict_types=1);

namespace Database\Factories\Documents;

use App\Modules\Documents\Models\DocumentTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<DocumentTemplate> */
final class DocumentTemplateFactory extends Factory
{
    protected $model = DocumentTemplate::class;

    public function definition(): array
    {
        return ['name' => 'T-'.Str::random(12), 'kind' => 'REPORT_CARD', 'locale' => 'ar', 'html' => '<p>{{studentName}}</p>', 'css' => '', 'is_default' => false, 'version' => 1];
    }
}
