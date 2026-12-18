<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\People\AdmissionStageFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A step of the admissions pipeline (Kotlin `AdmissionStage`).
 *
 * @property string $id
 * @property string $stage_key
 * @property array<string, string> $name
 * @property int $ordinal
 * @property bool $terminal
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_admission_stage')]
#[UseFactory(AdmissionStageFactory::class)]
final class AdmissionStage extends Model
{
    /** @use HasFactory<AdmissionStageFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'ordinal' => 'integer',
            'terminal' => 'boolean',
            'version' => 'integer',
        ];
    }
}
