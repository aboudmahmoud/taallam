<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\People\StaffFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A staff member (Kotlin `Staff`): code ST0001…, optional phone (unique) and login.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $staff_code
 * @property array<string, string> $full_name
 * @property string|null $phone_e164
 * @property string|null $email
 * @property string $job_title
 * @property string|null $user_id
 * @property int|null $max_weekly_periods
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_staff')]
#[UseFactory(StaffFactory::class)]
final class Staff extends Model
{
    /** @use HasFactory<StaffFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'full_name' => 'array',
            'max_weekly_periods' => 'integer',
            'version' => 'integer',
        ];
    }
}
