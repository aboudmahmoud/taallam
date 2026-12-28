<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Content\ShareFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A content item shared with another teacher to view or copy (Kotlin `Share`).
 *
 * @property string $id
 * @property string $item_id
 * @property string $teacher_id
 * @property string $mode VIEW or COPY
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'content_share')]
#[UseFactory(ShareFactory::class)]
final class Share extends Model
{
    /** @use HasFactory<ShareFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }
}
