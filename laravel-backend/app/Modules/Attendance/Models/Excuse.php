<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Attendance\ExcuseFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A guardian's excuse for days of absence (Kotlin `Excuse`, R9.2).
 *
 * @property string $id
 * @property string $student_id
 * @property CarbonImmutable $from_date
 * @property CarbonImmutable $to_date
 * @property string $reason
 * @property string|null $document_file_id
 * @property string|null $submitted_by
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'attendance_excuse')]
#[UseFactory(ExcuseFactory::class)]
final class Excuse extends Model
{
    /** @use HasFactory<ExcuseFactory> */
    use HasFactory;

    use TenantEntity;

    public function covers(CarbonImmutable $day): bool
    {
        return ! $day->lt($this->from_date) && ! $day->gt($this->to_date);
    }

    protected function casts(): array
    {
        return [
            'from_date' => 'immutable_date',
            'to_date' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
