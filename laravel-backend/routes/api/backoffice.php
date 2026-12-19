<?php

declare(strict_types=1);

use App\Modules\Backoffice\Http\Controllers\PlatformController;
use App\Modules\Backoffice\Http\Controllers\SupportAccessController;
use Illuminate\Support\Facades\Route;

// M33 platform administration: platform permissions, and the operator check in each service.
Route::prefix('platform')->group(function (): void {
    Route::get('tenants', [PlatformController::class, 'tenants'])->middleware('perm:platform:tenant:view');
    Route::get('templates', [PlatformController::class, 'templates'])->middleware('perm:platform:tenant:view');
    Route::post('tenants', [PlatformController::class, 'onboard'])->middleware('perm:platform:tenant:create');
    Route::patch('tenants/{id}', [PlatformController::class, 'update'])->middleware('perm:platform:tenant:update');
    Route::get('tenants/{id}/feature-flags', [PlatformController::class, 'flags'])->middleware('perm:platform:tenant:view');
    Route::put('tenants/{id}/feature-flags', [PlatformController::class, 'setFlags'])->middleware('perm:platform:flag:update');
    Route::get('plans', [PlatformController::class, 'plans'])->middleware('perm:platform:plan:view');
    Route::post('plans', [PlatformController::class, 'createPlan'])->middleware('perm:platform:plan:create');
    Route::get('usage', [PlatformController::class, 'usage'])->middleware('perm:platform:usage:view');
    Route::get('invoices', [PlatformController::class, 'invoices'])->middleware('perm:platform:billing:view');
    Route::post('invoices/{id}/settlement', [PlatformController::class, 'settle'])->middleware('perm:platform:billing:update');
    Route::post('projections/{name}/rebuild', [PlatformController::class, 'rebuild'])->middleware('perm:platform:ops:rebuild');
});

// The institution's side: its subscription invoices and support access with consent (R33.3).
Route::get('subscription/invoices', [SupportAccessController::class, 'invoices'])->middleware('perm:tenancy:settings:view');
Route::get('support-access/requests', [SupportAccessController::class, 'list'])->middleware('perm:tenancy:support:consent');
Route::post('support-access/requests', [SupportAccessController::class, 'request'])->middleware('perm:platform:support:request');
Route::post('support-access/requests/{id}/decision', [SupportAccessController::class, 'decide'])->middleware('perm:tenancy:support:consent');
Route::post('support-access/requests/{id}/revoke', [SupportAccessController::class, 'revoke'])->middleware('perm:tenancy:support:consent');
Route::post('support-access/requests/{id}/token', [SupportAccessController::class, 'open'])->middleware('perm:platform:support:request');
