<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\ExamVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A variant frozen when the exam was approved: its question order and answer key (Kotlin `ExamVariant`, R12.4).
 *
 * @property string $id
 * @property string $exam_id
 * @property string $label
 * @property int $seed
 * @property list<array<string, mixed>> $question_order
 * @property list<array<string, mixed>> $answer_key
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_exam_variant')]
#[UseFactory(ExamVariantFactory::class)]
final class ExamVariant extends Model
{
    /** @use HasFactory<ExamVariantFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'seed' => 'integer',
            'question_order' => 'array',
            'answer_key' => 'array',
            'version' => 'integer',
        ];
    }
}
