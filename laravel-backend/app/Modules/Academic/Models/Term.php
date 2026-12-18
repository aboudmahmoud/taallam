<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Academic\TermFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A term of an academic year (Kotlin `Term`).
 *
 * @property string $id
 * @property string $academic_year_id
 * @property array<string, string> $name
 * @property int $ordinal
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_term')]
#[UseFactory(TermFactory::class)]
final class Term extends Model
{
    /** @use HasFactory<TermFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'ordinal' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
