<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Content\SubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's homework submission (Kotlin `Submission`, R7.2).
 *
 * @property string $id
 * @property string $homework_id
 * @property string $student_id
 * @property string|null $text
 * @property list<string> $file_ids
 * @property CarbonImmutable $submitted_at
 * @property string|null $submitted_by
 * @property bool $late
 * @property int $attempt
 * @property string|null $raw_marks decimal(7,2)
 * @property string|null $marks decimal(7,2)
 * @property string|null $penalty_applied decimal(7,2)
 * @property array<string, mixed>|null $feedback
 * @property string $status SUBMITTED, GRADED or RETURNED
 * @property CarbonImmutable|null $graded_at
 * @property string|null $graded_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'content_submission')]
#[UseFactory(SubmissionFactory::class)]
final class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'file_ids' => 'array',
            'submitted_at' => 'immutable_datetime',
            'late' => 'boolean',
            'attempt' => 'integer',
            'raw_marks' => 'decimal:2',
            'marks' => 'decimal:2',
            'penalty_applied' => 'decimal:2',
            'feedback' => 'array',
            'graded_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
