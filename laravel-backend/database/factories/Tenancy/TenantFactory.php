<?php

declare(strict_types=1);

namespace Database\Factories\Tenancy;

use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\TenantSettings;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Tenant> */
final class TenantFactory extends Factory
{
    protected $model = Tenant::class;

    public function definition(): array
    {
        return [
            'code' => 't-'.Str::lower(Str::random(12)),
            'name' => ['ar' => 'مدرسة', 'en' => 'School'],
            'institution_type' => InstitutionType::School,
            'settings' => new TenantSettings,
            'status' => Tenant::ACTIVE,
        ];
    }
}
