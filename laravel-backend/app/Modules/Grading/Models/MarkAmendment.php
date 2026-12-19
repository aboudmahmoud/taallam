<?php

declare(strict_types=1);

namespace App\Modules\Grading\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Grading\MarkAmendmentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A change of a published mark, with the old and new values, the reason and who approved it (Kotlin `MarkAmendment`, R15.2).
 *
 * @property string $id
 * @property string $mark_id
 * @property string|null $old_value
 * @property string|null $old_special
 * @property string|null $new_value
 * @property string|null $new_special
 * @property string $reason
 * @property string|null $appeal_id
 * @property string $actor_id
 * @property string|null $approved_by
 * @property string $status
 * @property CarbonImmutable|null $decided_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'grading_mark_amendment')]
#[UseFactory(MarkAmendmentFactory::class)]
final class MarkAmendment extends Model
{
    /** @use HasFactory<MarkAmendmentFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'old_value' => 'decimal:2',
            'new_value' => 'decimal:2',
            'decided_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
