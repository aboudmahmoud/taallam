<?php

declare(strict_types=1);

namespace App\Modules\Addons\Forms;

use App\Modules\Files\Api\FileAccessResolver;
use Illuminate\Support\ServiceProvider;

/** Forms and surveys add-on (Kotlin `addons` forms, M34): one answer per person, anonymous surveys that lead back to nobody. */
final class FormsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([FormFileAccess::class], FileAccessResolver::TAG);
    }
}
