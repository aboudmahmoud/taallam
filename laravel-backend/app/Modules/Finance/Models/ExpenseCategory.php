<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\ExpenseCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A category of expenses (Kotlin `ExpenseCategory`).
 *
 * @property string $id
 * @property array<mixed> $name
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_expense_category')]
#[UseFactory(ExpenseCategoryFactory::class)]
final class ExpenseCategory extends Model
{
    /** @use HasFactory<ExpenseCategoryFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'version' => 'integer',
        ];
    }
}
