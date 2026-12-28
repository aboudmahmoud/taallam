<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Models\OtpPurpose;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OtpChallenge> */
final class OtpChallengeFactory extends Factory
{
    protected $model = OtpChallenge::class;

    public function definition(): array
    {
        return [
            'destination' => '+2010'.random_int(10000000, 99999999),
            'purpose' => OtpPurpose::Login,
            'code_hash' => hash('sha256', (string) random_int(100000, 999999)),
            'expires_at' => now()->addMinutes(5),
        ];
    }
}
