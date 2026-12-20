<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Platform\Database\Concerns\BumpsChangeSeq;
use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Attendance\AttendanceSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A class attendance session: one per class, day and period (Kotlin `AttendanceSession`, R9.1).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $class_section_id
 * @property CarbonImmutable $on_date
 * @property int|null $period_no
 * @property string|null $subject_id
 * @property string $mode
 * @property string|null $taken_by
 * @property string|null $teacher_id
 * @property CarbonImmutable $submitted_at
 * @property int $change_seq
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'attendance_session')]
#[UseFactory(AttendanceSessionFactory::class)]
final class AttendanceSession extends Model
{
    use BumpsChangeSeq;

    /** @use HasFactory<AttendanceSessionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'on_date' => 'immutable_date',
            'period_no' => 'integer',
            'submitted_at' => 'immutable_datetime',
            'change_seq' => 'integer',
            'version' => 'integer',
        ];
    }
}
