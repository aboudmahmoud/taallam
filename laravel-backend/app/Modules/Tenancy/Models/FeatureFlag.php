<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Tenancy\FeatureFlagFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $flag_key
 * @property bool $enabled
 */
#[Unguarded]
#[Table(name: 'tenancy_feature_flag')]
#[UseFactory(FeatureFlagFactory::class)]
final class FeatureFlag extends Model
{
    /** @use HasFactory<FeatureFlagFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'version' => 'integer'];
    }
}
