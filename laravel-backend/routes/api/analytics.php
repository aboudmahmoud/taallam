<?php

declare(strict_types=1);

use App\Modules\Analytics\Http\Controllers\AnalyticsController;
use Illuminate\Support\Facades\Route;

// Analytics (M27–M30): not behind a feature; each operation's permission.
Route::post('analytics/rebuild', [AnalyticsController::class, 'rebuild'])->middleware('perm:analytics:model:rebuild');
