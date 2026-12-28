<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\ExamSectionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A titled part of an exam; its questions are numbered on through the sections (Kotlin `ExamSection`).
 *
 * @property string $id
 * @property string $exam_id
 * @property array{ar: string, en?: string|null} $title
 * @property array<string, mixed>|null $instructions
 * @property int $ordinal
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_exam_section')]
#[UseFactory(ExamSectionFactory::class)]
final class ExamSection extends Model
{
    /** @use HasFactory<ExamSectionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'instructions' => 'array',
            'ordinal' => 'integer',
            'version' => 'integer',
        ];
    }
}
