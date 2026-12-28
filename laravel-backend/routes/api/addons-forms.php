<?php

declare(strict_types=1);

use App\Modules\Addons\Forms\Http\Controllers\FormController;
use Illuminate\Support\Facades\Route;

// Forms and surveys add-on (M34), behind the forms feature.
Route::middleware('feature:forms')->prefix('addons/forms')->group(function (): void {
    Route::get('/', [FormController::class, 'list'])->middleware('perm:addons:forms:view');
    Route::post('/', [FormController::class, 'create'])->middleware('perm:addons:forms:manage');
    Route::post('{id}/close', [FormController::class, 'close'])->middleware('perm:addons:forms:manage');
    Route::get('{id}/responses', [FormController::class, 'responses'])->middleware('perm:addons:forms:view');
    Route::post('{id}/responses', [FormController::class, 'submit'])->middleware('perm:addons:forms:respond');
});
