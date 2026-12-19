<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Curriculum\LearningObjectiveFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A learning objective of a lesson (Kotlin `LearningObjective`, R5.1).
 *
 * @property string $id
 * @property string $lesson_id
 * @property string $code
 * @property array<string, string> $text
 * @property string|null $bloom_level
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_learning_objective')]
#[UseFactory(LearningObjectiveFactory::class)]
final class LearningObjective extends Model
{
    /** @use HasFactory<LearningObjectiveFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'text' => 'array',
            'version' => 'integer',
        ];
    }
}
