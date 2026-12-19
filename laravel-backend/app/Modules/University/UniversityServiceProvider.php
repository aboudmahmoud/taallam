<?php

declare(strict_types=1);

namespace App\Modules\University;

use App\Modules\Tenancy\Api\InstitutionSeeder;
use Illuminate\Support\ServiceProvider;

/** University mode (Kotlin module `university`, M32): catalogue, sections, registration with a waitlist, letters and standing. */
final class UniversityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([UniversitySeeder::class], InstitutionSeeder::TAG);
    }
}
