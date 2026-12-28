<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\AttemptFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's attempt at a sitting: variant, server-owned deadline, status and score (Kotlin `Attempt`, M14).
 *
 * @property string $id
 * @property string $sitting_id
 * @property string $student_id
 * @property int $number
 * @property string $variant_label
 * @property string $status IN_PROGRESS, SUBMITTED, AUTO_SUBMITTED or GRADED
 * @property string|null $device_id
 * @property string|null $user_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $deadline_at
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable $last_seen_at
 * @property string|null $auto_score decimal(8,2)
 * @property string|null $score decimal(8,2)
 * @property string $max_score decimal(8,2)
 * @property int $pending_manual
 * @property int $integrity_flags
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_attempt')]
#[UseFactory(AttemptFactory::class)]
final class Attempt extends Model
{
    /** @use HasFactory<AttemptFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'started_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'auto_score' => 'decimal:2',
            'score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'pending_manual' => 'integer',
            'integrity_flags' => 'integer',
            'version' => 'integer',
        ];
    }
}
