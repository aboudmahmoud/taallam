<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\People\StaffQualificationFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A degree or certificate of a staff member (Kotlin `StaffQualification`).
 *
 * @property string $id
 * @property string $staff_id
 * @property string $title
 * @property string|null $institution
 * @property int|null $year
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_staff_qualification')]
#[UseFactory(StaffQualificationFactory::class)]
final class StaffQualification extends Model
{
    /** @use HasFactory<StaffQualificationFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'version' => 'integer',
        ];
    }
}
