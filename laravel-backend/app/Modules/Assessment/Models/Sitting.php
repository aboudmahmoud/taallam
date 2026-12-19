<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\SittingFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An online sitting of an approved exam: classes, window, duration and shuffling (Kotlin `Sitting`, M14).
 *
 * @property string $id
 * @property string $exam_id
 * @property string|null $assessment_id
 * @property array<string, string|null> $title
 * @property list<string> $class_ids
 * @property CarbonImmutable $window_start
 * @property CarbonImmutable $window_end
 * @property int $duration_min
 * @property bool $shuffle_questions
 * @property bool $shuffle_options
 * @property int $max_attempts
 * @property int $offline_grace_seconds
 * @property CarbonImmutable|null $show_results_at
 * @property int $seed
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_sitting')]
#[UseFactory(SittingFactory::class)]
final class Sitting extends Model
{
    /** @use HasFactory<SittingFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'class_ids' => 'array',
            'window_start' => 'immutable_datetime',
            'window_end' => 'immutable_datetime',
            'duration_min' => 'integer',
            'shuffle_questions' => 'boolean',
            'shuffle_options' => 'boolean',
            'max_attempts' => 'integer',
            'offline_grace_seconds' => 'integer',
            'show_results_at' => 'immutable_datetime',
            'seed' => 'integer',
            'version' => 'integer',
        ];
    }
}
