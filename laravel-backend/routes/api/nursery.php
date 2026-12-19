<?php

declare(strict_types=1);

use App\Modules\Nursery\Http\Controllers\NurseryController;
use Illuminate\Support\Facades\Route;

// Nursery mode (M31): behind the nursery feature, then the operation's permission.
Route::middleware('feature:nursery')->prefix('nursery')->group(function (): void {
    Route::get('daily-reports', [NurseryController::class, 'reports'])->middleware('perm:nursery:daily-report:view');
    Route::post('daily-reports', [NurseryController::class, 'save'])->middleware('perm:nursery:daily-report:update');
    Route::post('daily-reports/send', [NurseryController::class, 'send'])->middleware('perm:nursery:daily-report:publish');
    Route::get('settings', [NurseryController::class, 'settings'])->middleware('perm:nursery:daily-report:view');
    Route::put('settings', [NurseryController::class, 'saveSettings'])->middleware('perm:tenancy:settings:update');
    Route::get('incidents', [NurseryController::class, 'incidents'])->middleware('perm:nursery:daily-report:view');
    Route::post('incidents', [NurseryController::class, 'incident'])->middleware('perm:nursery:daily-report:update');
    Route::get('milestones', [NurseryController::class, 'milestones'])->middleware('perm:nursery:milestone:view');
    Route::post('milestones', [NurseryController::class, 'rate'])->middleware('perm:nursery:milestone:update');
    Route::get('pickup-authorizations', [NurseryController::class, 'authorizations'])->middleware('perm:nursery:pickup:view');
    Route::post('pickup-authorizations', [NurseryController::class, 'authorize'])->middleware('perm:nursery:pickup:manage');
    Route::delete('pickup-authorizations/{id}', [NurseryController::class, 'revoke'])->middleware('perm:nursery:pickup:manage');
    Route::post('pickup-authorizations/{id}/code', [NurseryController::class, 'code'])->middleware('perm:nursery:pickup:view');
    Route::get('pickups', [NurseryController::class, 'pickups'])->middleware('perm:nursery:pickup:verify');
    Route::post('pickups', [NurseryController::class, 'verify'])->middleware('perm:nursery:pickup:verify');
});
