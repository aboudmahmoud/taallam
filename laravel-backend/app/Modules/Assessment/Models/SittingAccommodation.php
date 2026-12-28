<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\SittingAccommodationFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Extra time or a make-up window for one student of a sitting (Kotlin `Accommodation`, R14.5).
 *
 * @property string $id
 * @property string $sitting_id
 * @property string $student_id
 * @property int $extra_minutes
 * @property CarbonImmutable|null $makeup_start
 * @property CarbonImmutable|null $makeup_end
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_sitting_accommodation')]
#[UseFactory(SittingAccommodationFactory::class)]
final class SittingAccommodation extends Model
{
    /** @use HasFactory<SittingAccommodationFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'extra_minutes' => 'integer',
            'makeup_start' => 'immutable_datetime',
            'makeup_end' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
