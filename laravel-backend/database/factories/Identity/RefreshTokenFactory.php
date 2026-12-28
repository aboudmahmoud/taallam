<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Modules\Identity\Models\RefreshToken;
use App\Modules\Identity\Models\UserSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<RefreshToken> */
final class RefreshTokenFactory extends Factory
{
    protected $model = RefreshToken::class;

    public function definition(): array
    {
        return [
            'token_hash' => hash('sha256', Str::random(32)),
            'session_id' => UserSession::factory(),
            'family_id' => (string) Str::uuid7(),
            'expires_at' => now()->addDays(30),
        ];
    }
}
