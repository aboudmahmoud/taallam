<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Curriculum\ElectiveMemberFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's membership of an elective group for a period (Kotlin `ElectiveMember`).
 *
 * @property string $id
 * @property string $elective_group_id
 * @property string $student_id
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_elective_member')]
#[UseFactory(ElectiveMemberFactory::class)]
final class ElectiveMember extends Model
{
    /** @use HasFactory<ElectiveMemberFactory> */
    use HasFactory;

    use TenantEntity;

    public function activeOn(CarbonImmutable $day): bool
    {
        return ! $day->lt($this->valid_from) && (! $this->valid_to instanceof CarbonImmutable || ! $day->gt($this->valid_to));
    }

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
