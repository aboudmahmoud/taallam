<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use App\Platform\Search\ArabicNormalizer;
use Database\Factories\People\GuardianFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A guardian, unique per phone (Kotlin `Guardian`); `search_words` holds the normalised names.
 *
 * @property string $id
 * @property array<string, string> $full_name
 * @property string $phone_e164
 * @property string|null $email
 * @property string|null $national_id_enc
 * @property string|null $occupation
 * @property string|null $user_id
 * @property string|null $search_words
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_guardian')]
#[UseFactory(GuardianFactory::class)]
final class Guardian extends Model
{
    /** @use HasFactory<GuardianFactory> */
    use HasFactory;

    use TenantEntity;

    protected static function booted(): void
    {
        self::saving(static function (self $g): void {
            $g->search_words = ArabicNormalizer::words(($g->full_name['ar'] ?? '').' '.($g->full_name['en'] ?? ''));
        });
    }

    protected function casts(): array
    {
        return [
            'full_name' => 'array',
            'version' => 'integer',
        ];
    }
}
