<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Modules\Identity\Models\Consent;
use App\Modules\Identity\Models\ConsentPurpose;
use App\Modules\Identity\Models\UserAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Consent> */
final class ConsentFactory extends Factory
{
    protected $model = Consent::class;

    public function definition(): array
    {
        return [
            'policy_version' => 'v'.random_int(1, 999),
            'subject_user_id' => UserAccount::factory(),
            'granted_by_user_id' => UserAccount::factory(),
            'purpose' => ConsentPurpose::Terms,
            'granted_at' => now(),
        ];
    }
}
