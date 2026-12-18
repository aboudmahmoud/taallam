<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Academic\SubjectFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A subject of the institution (Kotlin `Subject`).
 *
 * @property string $id
 * @property string $code
 * @property array<string, string> $name
 * @property string $category
 * @property string|null $credit_hours
 * @property string|null $color
 * @property string|null $language
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_subject')]
#[UseFactory(SubjectFactory::class)]
final class Subject extends Model
{
    /** @use HasFactory<SubjectFactory> */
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
