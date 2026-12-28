<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\ExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An expense submitted for approval (Kotlin `Expense`, R22.1).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $category_id
 * @property int $amount_minor
 * @property string $currency
 * @property CarbonImmutable $spent_on
 * @property string|null $description
 * @property string|null $attachment_file_id
 * @property string $status
 * @property string|null $submitted_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $payroll_run_id
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_expense')]
#[UseFactory(ExpenseFactory::class)]
final class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'spent_on' => 'immutable_date',
            'decided_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
