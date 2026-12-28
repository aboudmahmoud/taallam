<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Attendance\AttendanceRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One student's status in a session; administrators' corrections lock it against teachers (Kotlin `AttendanceRecord`).
 *
 * @property string $id
 * @property string $session_id
 * @property string $student_id
 * @property string $status
 * @property int|null $minutes_late
 * @property string|null $excuse_reason
 * @property string|null $excuse_id
 * @property string $source
 * @property CarbonImmutable $taken_at
 * @property bool $locked
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'attendance_record')]
#[UseFactory(AttendanceRecordFactory::class)]
final class AttendanceRecord extends Model
{
    /** @use HasFactory<AttendanceRecordFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'minutes_late' => 'integer',
            'taken_at' => 'immutable_datetime',
            'locked' => 'boolean',
            'version' => 'integer',
        ];
    }
}
