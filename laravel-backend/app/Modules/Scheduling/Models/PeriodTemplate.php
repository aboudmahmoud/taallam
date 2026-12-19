<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Scheduling\PeriodTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A named day plan of periods for a branch (Kotlin `PeriodTemplate`, R8.1).
 *
 * @property string $id
 * @property string $branch_id
 * @property array<string, string> $name
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'scheduling_period_template')]
#[UseFactory(PeriodTemplateFactory::class)]
final class PeriodTemplate extends Model
{
    /** @use HasFactory<PeriodTemplateFactory> */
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
