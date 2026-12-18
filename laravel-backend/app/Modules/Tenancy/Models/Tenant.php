<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\TenantInfo;
use App\Modules\Tenancy\Api\TenantSettings;
use App\Platform\Persistence\AuditedEntity;
use App\Platform\Versioning\Versioned;
use Carbon\CarbonImmutable;
use Database\Factories\Tenancy\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The institution that buys Ta'allam (Kotlin `Tenant`). A platform-level row: it is the tenant,
 * so it has no tenant_id and is not tenant-filtered; only the tenancy module reads it.
 *
 * @property string $id
 * @property string $code
 * @property array<string, string|null> $name
 * @property InstitutionType $institution_type
 * @property string $deployment
 * @property TenantSettings $settings
 * @property string|null $plan_key
 * @property string $status
 * @property int $version
 * @property CarbonImmutable $created_at
 */
#[Unguarded]
#[Table(name: 'tenancy_tenant')]
#[UseFactory(TenantFactory::class)]
final class Tenant extends Model
{
    use AuditedEntity;

    /** @use HasFactory<TenantFactory> */
    use HasFactory;

    use SoftDeletes;
    use Versioned;

    public const string PROVISIONING = 'PROVISIONING';

    public const string ACTIVE = 'ACTIVE';

    public const string SUSPENDED = 'SUSPENDED';

    public const string ARCHIVED = 'ARCHIVED';

    /** @var array<string, mixed> */
    protected $attributes = ['deployment' => 'SHARED', 'status' => self::PROVISIONING, 'version' => 0];

    public function info(): TenantInfo
    {
        return new TenantInfo($this->id, $this->code, $this->name, $this->institution_type, $this->status, $this->settings);
    }

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'institution_type' => InstitutionType::class,
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }

    /** @return Attribute<TenantSettings, TenantSettings> */
    protected function settings(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): TenantSettings => TenantSettings::fromJson(is_string($value) ? $value : null),
            set: static fn (TenantSettings $settings): string => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }
}
