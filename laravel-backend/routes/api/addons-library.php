<?php

declare(strict_types=1);

use App\Modules\Addons\Library\Http\Controllers\LibraryController;
use Illuminate\Support\Facades\Route;

// Library add-on (M34): behind the library feature, then the operation's permission.
Route::middleware('feature:library')->prefix('addons/library')->group(function (): void {
    Route::get('items', [LibraryController::class, 'items'])->middleware('perm:addons:library:view');
    Route::post('items', [LibraryController::class, 'create'])->middleware('perm:addons:library:manage');
    Route::put('items/{id}', [LibraryController::class, 'update'])->middleware('perm:addons:library:manage');
    Route::post('copies/{barcode}/status', [LibraryController::class, 'copyStatus'])->middleware('perm:addons:library:manage');
    Route::get('loans', [LibraryController::class, 'loans'])->middleware('perm:addons:library:view');
    Route::post('loans', [LibraryController::class, 'lend'])->middleware('perm:addons:library:manage');
    Route::post('loans/{id}/return', [LibraryController::class, 'giveBack'])->middleware('perm:addons:library:manage');
    Route::get('settings', [LibraryController::class, 'settings'])->middleware('perm:addons:library:view');
    Route::put('settings', [LibraryController::class, 'saveSettings'])->middleware('perm:addons:library:manage');
});
