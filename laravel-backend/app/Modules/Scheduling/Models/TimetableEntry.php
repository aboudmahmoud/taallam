<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Models;

use App\Platform\Database\Concerns\BumpsChangeSeq;
use App\Platform\Persistence\TenantEntity;
use Database\Factories\Scheduling\TimetableEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A weekly lesson: slot, class or elective group, subject, teacher and room (Kotlin `TimetableEntry`).
 *
 * @property string $id
 * @property string $timetable_id
 * @property string $period_slot_id
 * @property string|null $class_section_id
 * @property string|null $elective_group_id
 * @property string $subject_id
 * @property string $teacher_id
 * @property string|null $room_id
 * @property int $change_seq
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'scheduling_timetable_entry')]
#[UseFactory(TimetableEntryFactory::class)]
final class TimetableEntry extends Model
{
    use BumpsChangeSeq;

    /** @use HasFactory<TimetableEntryFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'change_seq' => 'integer',
            'version' => 'integer',
        ];
    }
}
