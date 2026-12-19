<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\PayrollLineFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One staff member's pay in a run (Kotlin `PayrollLine`).
 *
 * @property string $id
 * @property string $run_id
 * @property string $staff_id
 * @property int $base_minor
 * @property int $sessions
 * @property int $sessions_minor
 * @property int $tutoring_minor
 * @property int $deductions_minor
 * @property int $net_minor
 * @property int $absent_days
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_payroll_line')]
#[UseFactory(PayrollLineFactory::class)]
final class PayrollLine extends Model
{
    /** @use HasFactory<PayrollLineFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'base_minor' => 'integer',
            'sessions' => 'integer',
            'sessions_minor' => 'integer',
            'tutoring_minor' => 'integer',
            'deductions_minor' => 'integer',
            'net_minor' => 'integer',
            'absent_days' => 'integer',
            'version' => 'integer',
        ];
    }
}
