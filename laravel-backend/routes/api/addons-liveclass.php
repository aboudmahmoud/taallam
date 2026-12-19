<?php

declare(strict_types=1);

use App\Modules\Addons\LiveClass\Http\Controllers\LiveClassController;
use Illuminate\Support\Facades\Route;

// Live classes add-on (M34), behind the liveclass feature.
Route::middleware('feature:liveclass')->prefix('addons/live-classes')->group(function (): void {
    Route::get('/', [LiveClassController::class, 'list'])->middleware('perm:addons:liveclass:view');
    Route::post('/', [LiveClassController::class, 'create'])->middleware('perm:addons:liveclass:create');
    Route::delete('{id}', [LiveClassController::class, 'cancel'])->middleware('perm:addons:liveclass:create');
});
