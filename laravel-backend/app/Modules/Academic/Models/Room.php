<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Academic\RoomFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A room of a branch (Kotlin `Room`).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $code
 * @property array<string, string> $name
 * @property string $kind
 * @property int|null $capacity
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_room')]
#[UseFactory(RoomFactory::class)]
final class Room extends Model
{
    /** @use HasFactory<RoomFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'capacity' => 'integer',
            'version' => 'integer',
        ];
    }
}
