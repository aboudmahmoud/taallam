<?php

declare(strict_types=1);

use App\Modules\Addons\Inventory\Http\Controllers\InventoryController;
use Illuminate\Support\Facades\Route;

// Inventory and point-of-sale add-on (M34): both behind the inventory feature.
Route::middleware('feature:inventory')->prefix('addons')->group(function (): void {
    Route::get('inventory/products', [InventoryController::class, 'products'])->middleware('perm:addons:inventory:view');
    Route::post('inventory/products', [InventoryController::class, 'create'])->middleware('perm:addons:inventory:manage');
    Route::put('inventory/products/{id}', [InventoryController::class, 'update'])->middleware('perm:addons:inventory:manage');
    Route::delete('inventory/products/{id}', [InventoryController::class, 'delete'])->middleware('perm:addons:inventory:manage');
    Route::post('inventory/stock-movements', [InventoryController::class, 'move'])->middleware('perm:addons:inventory:manage');
    Route::get('pos/sales', [InventoryController::class, 'sales'])->middleware('perm:addons:pos:sell');
    Route::post('pos/sales', [InventoryController::class, 'sell'])->middleware('perm:addons:pos:sell');
    Route::post('pos/sales/{id}/void', [InventoryController::class, 'void'])->middleware('perm:addons:pos:sell');
});
