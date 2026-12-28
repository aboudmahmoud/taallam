<?php

declare(strict_types=1);

namespace App\Modules\Grading\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Grading\GradingSchemeFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A grading scheme for a year, optionally a grade and a subject (Kotlin `GradingScheme`, R16.1).
 *
 * @property string $id
 * @property string $academic_year_id
 * @property string|null $grade_node_id
 * @property string|null $subject_id
 * @property string|null $track
 * @property int $scheme_version
 * @property string $scale_kind
 * @property string $pass_threshold
 * @property string $rounding
 * @property int $decimals
 * @property string $rank_method
 * @property string $absent_policy
 * @property string $excused_policy
 * @property list<array<string, mixed>> $categories
 * @property list<array<string, mixed>> $bands
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'grading_scheme')]
#[UseFactory(GradingSchemeFactory::class)]
final class GradingScheme extends Model
{
    /** @use HasFactory<GradingSchemeFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'scheme_version' => 'integer',
            'pass_threshold' => 'decimal:2',
            'decimals' => 'integer',
            'categories' => 'array',
            'bands' => 'array',
            'version' => 'integer',
        ];
    }
}
