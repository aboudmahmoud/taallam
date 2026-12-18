<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\People\InterviewFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An admission interview (Kotlin `Interview`).
 *
 * @property string $id
 * @property string $application_id
 * @property CarbonImmutable $at
 * @property string $interviewer_id
 * @property string $result
 * @property string|null $notes
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_interview')]
#[UseFactory(InterviewFactory::class)]
final class Interview extends Model
{
    /** @use HasFactory<InterviewFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
