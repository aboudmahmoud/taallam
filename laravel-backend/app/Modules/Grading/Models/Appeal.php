<?php

declare(strict_types=1);

namespace App\Modules\Grading\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Grading\AppealFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's or parent's appeal of a published mark (Kotlin `Appeal`, M18).
 *
 * @property string $id
 * @property string $mark_id
 * @property string $assessment_id
 * @property string $student_id
 * @property string|null $original_value
 * @property string $reason
 * @property int $fee_minor
 * @property string $currency
 * @property string|null $invoice_id
 * @property string $status
 * @property list<string> $remarker_ids
 * @property string|null $remark_value
 * @property string|null $remarked_by
 * @property string|null $decision_reason
 * @property string|null $decided_by
 * @property string $filed_by
 * @property list<array<string, mixed>> $history
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'grading_appeal')]
#[UseFactory(AppealFactory::class)]
final class Appeal extends Model
{
    /** @use HasFactory<AppealFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'original_value' => 'decimal:2',
            'remark_value' => 'decimal:2',
            'fee_minor' => 'integer',
            'remarker_ids' => 'array',
            'history' => 'array',
            'version' => 'integer',
        ];
    }
}
