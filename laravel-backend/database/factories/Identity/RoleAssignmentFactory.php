<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\UserAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RoleAssignment> */
final class RoleAssignmentFactory extends Factory
{
    protected $model = RoleAssignment::class;

    public function definition(): array
    {
        return [
            'valid_from' => now()->subDays(random_int(1, 3000))->toDateString(),
            'scope_type' => ScopeType::Tenant,
            'user_id' => UserAccount::factory(),
            'role_id' => Role::factory(),
        ];
    }
}
