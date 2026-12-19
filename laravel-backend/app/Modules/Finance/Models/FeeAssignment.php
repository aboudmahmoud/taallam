<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\FeeAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A structure and plan assigned to a student (Kotlin `FeeAssignment`).
 *
 * @property string $id
 * @property string $student_id
 * @property string $structure_id
 * @property string $plan_id
 * @property array<mixed> $optional_items
 * @property string $status
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_fee_assignment')]
#[UseFactory(FeeAssignmentFactory::class)]
final class FeeAssignment extends Model
{
    /** @use HasFactory<FeeAssignmentFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'optional_items' => 'array',
            'version' => 'integer',
        ];
    }
}
