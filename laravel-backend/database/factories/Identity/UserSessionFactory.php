<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<UserSession> */
final class UserSessionFactory extends Factory
{
    protected $model = UserSession::class;

    public function definition(): array
    {
        return [
            'device_name' => 'device-'.Str::random(6),
            'user_id' => UserAccount::factory(),
            'expires_at' => now()->addDays(30),
            'last_seen_at' => now(),
        ];
    }
}
