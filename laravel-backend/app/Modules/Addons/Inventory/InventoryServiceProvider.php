<?php

declare(strict_types=1);

namespace App\Modules\Addons\Inventory;

use App\Platform\Imports\ImportHandler;
use Illuminate\Support\ServiceProvider;

/** Inventory and point-of-sale add-on (Kotlin `addons` inventory, M34): products, stock movements and shop sales. */
final class InventoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ProductImport::class], ImportHandler::TAG);
    }
}
