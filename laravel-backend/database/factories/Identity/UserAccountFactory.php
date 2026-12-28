<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<UserAccount> */
final class UserAccountFactory extends Factory
{
    protected $model = UserAccount::class;

    public function definition(): array
    {
        return [
            'display_name' => 'User '.Str::random(6),
            'login_code' => 'u'.Str::lower(Str::random(12)),
            'status' => UserStatus::Active,
        ];
    }
}
