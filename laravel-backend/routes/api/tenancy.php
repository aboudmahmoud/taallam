<?php

declare(strict_types=1);

use App\Modules\Tenancy\Http\Controllers\TenancyController;
use Illuminate\Support\Facades\Route;

/*
| Tenancy endpoints, mounted under /api/v1 (Kotlin TenancyController).
*/

Route::get('tenant', [TenancyController::class, 'getTenant'])->middleware('perm:tenancy:settings:view');
Route::patch('tenant', [TenancyController::class, 'updateTenant'])->middleware('perm:tenancy:settings:update');
Route::get('public/tenants/{code}/branding', [TenancyController::class, 'branding'])->middleware('perm:public');
Route::get('branches', [TenancyController::class, 'branches'])->middleware('perm:tenancy:branch:view');
Route::post('branches', [TenancyController::class, 'createBranch'])->middleware('perm:tenancy:branch:create');
Route::put('branches/{id}', [TenancyController::class, 'updateBranch'])->middleware('perm:tenancy:branch:update');
Route::get('feature-flags', [TenancyController::class, 'featureFlags'])->middleware('perm:authenticated');
