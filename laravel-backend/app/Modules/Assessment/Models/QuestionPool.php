<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\QuestionPoolFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A named set of questions of one subject that a blueprint rule may draw from (Kotlin `QuestionPoolService`, R14.4).
 *
 * @property string $id
 * @property string $subject_id
 * @property array<string, string> $name
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_question_pool')]
#[UseFactory(QuestionPoolFactory::class)]
final class QuestionPool extends Model
{
    /** @use HasFactory<QuestionPoolFactory> */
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
