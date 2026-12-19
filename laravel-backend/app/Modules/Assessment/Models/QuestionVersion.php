<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\QuestionVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Immutable: a question's content as one numbered version (Kotlin `QuestionVersion`).
 *
 * @property string $id
 * @property string $question_id
 * @property int $number
 * @property string $type
 * @property array<string, mixed> $stem
 * @property list<array{body: array<string, mixed>, correct: bool, fixed: bool}> $options
 * @property array<string, mixed>|null $answer_spec
 * @property array<string, mixed>|null $rubric
 * @property string $default_marks decimal(6,2)
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_question_version')]
#[UseFactory(QuestionVersionFactory::class)]
final class QuestionVersion extends Model
{
    /** @use HasFactory<QuestionVersionFactory> */
    use HasFactory;

    use TenantEntity;

    /**
     * Versions are written once. Kotlin grants the application role only select and insert on the table; MySQL has one
     * role here, so the model refuses instead.
     */
    protected static function booted(): void
    {
        self::updating(static fn (): never => throw new LogicException('Question versions are immutable'));
        self::deleting(static fn (): never => throw new LogicException('Question versions are immutable'));
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'stem' => 'array',
            'options' => 'array',
            'answer_spec' => 'array',
            'rubric' => 'array',
            'default_marks' => 'decimal:2',
            'version' => 'integer',
        ];
    }
}
