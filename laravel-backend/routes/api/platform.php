<?php

declare(strict_types=1);

use App\Platform\Http\Controllers\JobsController;
use App\Platform\Http\Controllers\SyncController;
use Illuminate\Support\Facades\Route;

/*
| Platform endpoints, mounted under /api/v1 by the module loader (03 §4).
*/

Route::get('jobs/{id}', [JobsController::class, 'show'])->middleware('perm:authenticated');
Route::post('sync/ops', [SyncController::class, 'push'])->middleware('perm:authenticated');
Route::get('sync/{collection}', [SyncController::class, 'pull'])->middleware('perm:authenticated');
