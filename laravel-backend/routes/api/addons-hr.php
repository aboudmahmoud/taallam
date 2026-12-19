<?php

declare(strict_types=1);

use App\Modules\Addons\Hr\Http\Controllers\HrController;
use Illuminate\Support\Facades\Route;

// HR add-on (M34): leave requests and balances, behind the hr feature.
Route::middleware('feature:hr')->prefix('addons/hr')->group(function (): void {
    Route::get('leave-requests', [HrController::class, 'list'])->middleware('perm:addons:hr:view');
    Route::post('leave-requests', [HrController::class, 'request'])->middleware('perm:addons:hr:request');
    Route::post('leave-requests/{id}/review', [HrController::class, 'review'])->middleware('perm:addons:hr:approve');
    Route::post('leave-requests/{id}/cancel', [HrController::class, 'cancel'])->middleware('perm:addons:hr:request');
    Route::get('leave-balance', [HrController::class, 'balance'])->middleware('perm:addons:hr:view');
    Route::get('settings', [HrController::class, 'settings'])->middleware('perm:addons:hr:view');
    Route::put('settings', [HrController::class, 'saveSettings'])->middleware('perm:addons:hr:approve');
});
