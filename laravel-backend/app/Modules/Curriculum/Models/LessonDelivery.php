<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Curriculum\LessonDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A lesson recorded as taught (Kotlin `LessonDelivery`, R5.3).
 *
 * @property string $id
 * @property string $plan_id
 * @property string $lesson_id
 * @property string $teacher_id
 * @property CarbonImmutable $taught_on
 * @property int|null $period_no
 * @property string|null $notes
 * @property string|null $client_op_id
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_lesson_delivery')]
#[UseFactory(LessonDeliveryFactory::class)]
final class LessonDelivery extends Model
{
    /** @use HasFactory<LessonDeliveryFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'taught_on' => 'immutable_date',
            'period_no' => 'integer',
            'version' => 'integer',
        ];
    }
}
