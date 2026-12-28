<?php

declare(strict_types=1);

namespace App\Modules\Addons\Library;

use App\Platform\Imports\ImportHandler;
use Illuminate\Support\ServiceProvider;

/** Library add-on (Kotlin `addons` library, M34): catalogue, copies, loans and late fines. */
final class LibraryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([LibraryItemImport::class], ImportHandler::TAG);
    }
}
