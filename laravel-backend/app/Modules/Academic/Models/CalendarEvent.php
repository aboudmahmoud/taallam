<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Academic\CalendarEventFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An institution calendar entry; branch_ids null = every branch (Kotlin `CalendarEvent`).
 *
 * @property string $id
 * @property string|null $academic_year_id
 * @property string $kind
 * @property array<string, string> $title
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property list<string>|null $branch_ids
 * @property list<string>|null $audience
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_calendar_event')]
#[UseFactory(CalendarEventFactory::class)]
final class CalendarEvent extends Model
{
    /** @use HasFactory<CalendarEventFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'branch_ids' => 'array',
            'audience' => 'array',
            'version' => 'integer',
        ];
    }
}
