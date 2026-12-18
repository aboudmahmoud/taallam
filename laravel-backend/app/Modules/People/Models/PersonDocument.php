<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\People\PersonDocumentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A file attached to a person (Kotlin `PersonDocument`): birth certificate, ID, photo …
 *
 * @property string $id
 * @property string $owner_id
 * @property string $owner_type
 * @property string $doc_type
 * @property string $file_id
 * @property CarbonImmutable|null $expires_on
 * @property string $verification
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_person_document')]
#[UseFactory(PersonDocumentFactory::class)]
final class PersonDocument extends Model
{
    /** @use HasFactory<PersonDocumentFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'expires_on' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
