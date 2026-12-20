<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Models;

use App\Platform\Database\Concerns\BumpsChangeSeq;
use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Scheduling\SubstitutionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Another teacher (and perhaps room) for one lesson on one date (Kotlin `Substitution`, R8.3).
 *
 * @property string $id
 * @property string $entry_id
 * @property CarbonImmutable $on_date
 * @property string $substitute_teacher_id
 * @property string|null $room_id
 * @property string|null $reason
 * @property int $change_seq
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'scheduling_substitution')]
#[UseFactory(SubstitutionFactory::class)]
final class Substitution extends Model
{
    use BumpsChangeSeq;

    /** @use HasFactory<SubstitutionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'on_date' => 'immutable_date',
            'change_seq' => 'integer',
            'version' => 'integer',
        ];
    }
}
