<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\ExamQuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One question version placed in an exam section, with its marks (Kotlin `ExamQuestion`).
 *
 * @property string $id
 * @property string $exam_id
 * @property string $section_id
 * @property string $question_version_id
 * @property string $marks decimal(6,2)
 * @property int $ordinal
 * @property int|null $answer_lines
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_exam_question')]
#[UseFactory(ExamQuestionFactory::class)]
final class ExamQuestion extends Model
{
    /** @use HasFactory<ExamQuestionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'marks' => 'decimal:2',
            'ordinal' => 'integer',
            'answer_lines' => 'integer',
            'version' => 'integer',
        ];
    }
}
