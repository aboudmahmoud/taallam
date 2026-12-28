<?php

declare(strict_types=1);

use App\Modules\Ai\Http\Controllers\AiController;
use Illuminate\Support\Facades\Route;

Route::get('ai/settings', [AiController::class, 'settings'])->middleware(['feature:ai', 'perm:questions:question:ai-generate']);
Route::put('ai/settings', [AiController::class, 'accept'])->middleware(['feature:ai', 'perm:tenancy:settings:update']);
Route::delete('ai/settings', [AiController::class, 'withdraw'])->middleware(['feature:ai', 'perm:tenancy:settings:update']);
