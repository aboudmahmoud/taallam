<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use App\Platform\Search\ArabicNormalizer;
use Carbon\CarbonImmutable;
use Database\Factories\People\StudentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student (Kotlin `Student`). National ID: AES-GCM ciphertext, keyed hash (duplicates) and last four digits;
 * `search_words` (names and code, normalised) is kept up to date on every save.
 *
 * @property string $id
 * @property string $branch_id
 * @property string $student_code
 * @property array<string, string> $full_name
 * @property CarbonImmutable $birth_date
 * @property string $gender
 * @property string|null $national_id_enc
 * @property string|null $national_id_hash
 * @property string|null $national_id_last4
 * @property string|null $nationality
 * @property string|null $religion
 * @property string|null $address
 * @property string|null $photo_file_id
 * @property string $status
 * @property string|null $user_id
 * @property string|null $search_words
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_student')]
#[UseFactory(StudentFactory::class)]
final class Student extends Model
{
    /** @use HasFactory<StudentFactory> */
    use HasFactory;

    use TenantEntity;

    protected static function booted(): void
    {
        self::saving(static function (self $s): void {
            $s->search_words = ArabicNormalizer::words(($s->full_name['ar'] ?? '').' '.($s->full_name['en'] ?? '').' '.$s->student_code);
        });
    }

    protected function casts(): array
    {
        return [
            'full_name' => 'array',
            'birth_date' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
