<?php

declare(strict_types=1);

namespace App\Modules\Grading\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Grading\ReportCardFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One revision of a student's report card for a grading period: a stored PDF and when learners may see it (Kotlin `ReportCard`).
 *
 * @property string $id
 * @property string $student_id
 * @property string $grading_period_id
 * @property int $revision
 * @property string $file_id
 * @property string $locale
 * @property CarbonImmutable $release_at
 * @property string|null $reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'grading_report_card')]
#[UseFactory(ReportCardFactory::class)]
final class ReportCard extends Model
{
    /** @use HasFactory<ReportCardFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'release_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
