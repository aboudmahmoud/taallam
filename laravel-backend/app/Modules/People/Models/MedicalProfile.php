<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\People\MedicalProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Medical notes of a student (Kotlin `MedicalProfile`): encrypted except the short alert summary.
 *
 * @property string $id
 * @property string $student_id
 * @property string|null $blood_type
 * @property string|null $allergies_enc
 * @property string|null $conditions_enc
 * @property string|null $medications_enc
 * @property string|null $alert_summary
 * @property string|null $emergency_contacts_enc
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_medical_profile')]
#[UseFactory(MedicalProfileFactory::class)]
final class MedicalProfile extends Model
{
    /** @use HasFactory<MedicalProfileFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }
}
