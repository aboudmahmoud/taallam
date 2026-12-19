<?php

declare(strict_types=1);

use App\Modules\Addons\Events\Http\Controllers\SchoolEventController;
use Illuminate\Support\Facades\Route;

// Events and trips add-on (M34), behind the events feature.
Route::middleware('feature:events')->prefix('addons/events')->group(function (): void {
    Route::get('/', [SchoolEventController::class, 'list'])->middleware('perm:addons:events:view');
    Route::post('/', [SchoolEventController::class, 'create'])->middleware('perm:addons:events:manage');
    Route::post('{id}/cancel', [SchoolEventController::class, 'cancel'])->middleware('perm:addons:events:manage');
    Route::get('{id}/consents', [SchoolEventController::class, 'consents'])->middleware('perm:addons:events:manage');
    Route::post('{id}/consents', [SchoolEventController::class, 'answer'])->middleware('perm:addons:events:consent');
});
