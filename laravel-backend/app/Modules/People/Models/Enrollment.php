<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\People\EnrollmentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's place in a class for a period (Kotlin `Enrollment`); open while left_on is null.
 *
 * @property string $id
 * @property string $student_id
 * @property string $academic_year_id
 * @property string $class_section_id
 * @property string $status
 * @property CarbonImmutable $enrolled_on
 * @property CarbonImmutable|null $left_on
 * @property string|null $reason
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_enrollment')]
#[UseFactory(EnrollmentFactory::class)]
final class Enrollment extends Model
{
    /** @use HasFactory<EnrollmentFactory> */
    use HasFactory;

    use TenantEntity;

    /** Kotlin `Enrollment.close`: never before the enrolment day (a same-day change closes the day before). */
    public function close(CarbonImmutable $on, string $status, ?string $reason): void
    {
        $this->left_on = $on->isBefore($this->enrolled_on) ? $this->enrolled_on->subDay() : $on;
        $this->status = $status;
        $this->reason = $reason;
    }

    protected function casts(): array
    {
        return [
            'enrolled_on' => 'immutable_date',
            'left_on' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
