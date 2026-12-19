<?php

declare(strict_types=1);

use App\Modules\Addons\Canteen\Http\Controllers\CanteenController;
use Illuminate\Support\Facades\Route;

// Canteen add-on (M34): wallets, top-ups and purchases by card, behind the canteen feature.
Route::middleware('feature:canteen')->prefix('addons/canteen')->group(function (): void {
    Route::get('products', [CanteenController::class, 'products'])->middleware('perm:addons:canteen:view');
    Route::get('wallets/{studentId}', [CanteenController::class, 'wallet'])->middleware('perm:addons:canteen:view');
    Route::patch('wallets/{studentId}', [CanteenController::class, 'configure'])->middleware('perm:addons:canteen:configure');
    Route::post('wallets/{studentId}/top-ups', [CanteenController::class, 'topUp'])->middleware('perm:addons:canteen:configure');
    Route::post('wallets/{studentId}/deposits', [CanteenController::class, 'deposit'])->middleware('perm:addons:canteen:sell');
    Route::post('card', [CanteenController::class, 'scan'])->middleware('perm:addons:canteen:sell');
    Route::post('purchases', [CanteenController::class, 'purchase'])->middleware('perm:addons:canteen:sell');
    Route::post('purchases/{id}/void', [CanteenController::class, 'void'])->middleware('perm:addons:canteen:sell');
});
