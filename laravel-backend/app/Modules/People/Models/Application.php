<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\People\ApplicationFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An admission application (Kotlin `Application`); applicant and guardian details are stored encrypted as JSON.
 *
 * @property string $id
 * @property string $number
 * @property string $branch_id
 * @property string $academic_year_id
 * @property string $target_grade_node_id
 * @property string $applicant_enc
 * @property array<string, string> $applicant_name
 * @property string $guardian_enc
 * @property string $guardian_phone
 * @property string|null $previous_school
 * @property list<string>|null $document_file_ids
 * @property string $stage_id
 * @property string $status
 * @property string|null $student_id
 * @property CarbonImmutable $submitted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_application')]
#[UseFactory(ApplicationFactory::class)]
final class Application extends Model
{
    /** @use HasFactory<ApplicationFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'applicant_name' => 'array',
            'document_file_ids' => 'array',
            'submitted_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
