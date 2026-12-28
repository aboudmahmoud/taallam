<?php

declare(strict_types=1);

use App\Modules\Addons\Transport\Http\Controllers\TransportController;
use Illuminate\Support\Facades\Route;

// Transport add-on (M34): behind the transport feature, then the operation's permission.
Route::middleware('feature:transport')->prefix('addons/transport')->group(function (): void {
    Route::get('routes', [TransportController::class, 'routes'])->middleware('perm:addons:transport:view');
    Route::post('routes', [TransportController::class, 'create'])->middleware('perm:addons:transport:manage');
    Route::put('routes/{id}', [TransportController::class, 'update'])->middleware('perm:addons:transport:manage');
    Route::delete('routes/{id}', [TransportController::class, 'delete'])->middleware('perm:addons:transport:manage');
    Route::post('routes/{id}/trips', [TransportController::class, 'start'])->middleware('perm:addons:transport:drive');
    Route::post('trips/{id}/end', [TransportController::class, 'end'])->middleware('perm:addons:transport:drive');
    Route::post('trips/{id}/positions', [TransportController::class, 'post'])->middleware('perm:addons:transport:drive');
    Route::get('trips/{id}/positions', [TransportController::class, 'position'])->middleware('perm:addons:transport:view');
});
