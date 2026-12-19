<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Attendance\StaffAttendanceFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A staff member's check-in and check-out of a day (Kotlin `StaffAttendance`, R9.5).
 *
 * @property string $id
 * @property string $staff_id
 * @property string $branch_id
 * @property CarbonImmutable $on_date
 * @property CarbonImmutable|null $check_in
 * @property CarbonImmutable|null $check_out
 * @property string $source
 * @property string $status
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'attendance_staff_attendance')]
#[UseFactory(StaffAttendanceFactory::class)]
final class StaffAttendance extends Model
{
    /** @use HasFactory<StaffAttendanceFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'on_date' => 'immutable_date',
            'check_in' => 'immutable_datetime',
            'check_out' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
