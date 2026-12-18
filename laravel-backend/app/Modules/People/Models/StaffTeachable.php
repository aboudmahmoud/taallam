<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\People\StaffTeachableFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A subject (optionally in one grade) a staff member can teach (Kotlin `StaffTeachable`).
 *
 * @property string $id
 * @property string $staff_id
 * @property string $subject_id
 * @property string|null $grade_node_id
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_staff_teachable')]
#[UseFactory(StaffTeachableFactory::class)]
final class StaffTeachable extends Model
{
    /** @use HasFactory<StaffTeachableFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }
}
