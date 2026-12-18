<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\People\StudentGuardianFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Link between a student and a guardian with its rights (Kotlin `StudentGuardian`).
 *
 * @property string $id
 * @property string $student_id
 * @property string $guardian_id
 * @property string $relation
 * @property bool $is_primary
 * @property bool $financially_responsible
 * @property bool $can_pickup
 * @property bool $can_view
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_student_guardian')]
#[UseFactory(StudentGuardianFactory::class)]
final class StudentGuardian extends Model
{
    /** @use HasFactory<StudentGuardianFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'financially_responsible' => 'boolean',
            'can_pickup' => 'boolean',
            'can_view' => 'boolean',
            'version' => 'integer',
        ];
    }
}
