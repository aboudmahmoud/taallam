<?php

declare(strict_types=1);

use App\Modules\Reporting\Http\Controllers\ReportingController;
use Illuminate\Support\Facades\Route;

// Global search, general export and the report builder (M35).
Route::get('search', [ReportingController::class, 'search'])->middleware('perm:authenticated');
Route::post('exports', [ReportingController::class, 'export'])->middleware('perm:common:export:run');
Route::get('exports/sources', [ReportingController::class, 'sources'])->middleware('perm:common:export:run');
Route::get('reports', [ReportingController::class, 'list'])->middleware('perm:common:report:view');
Route::post('reports', [ReportingController::class, 'create'])->middleware('perm:common:report:create');
Route::get('reports/sources', [ReportingController::class, 'sources'])->middleware('perm:common:report:view');
Route::post('reports/preview', [ReportingController::class, 'preview'])->middleware('perm:common:report:view');
Route::get('reports/{id}', [ReportingController::class, 'get'])->middleware('perm:common:report:view');
Route::put('reports/{id}', [ReportingController::class, 'update'])->middleware('perm:common:report:create');
Route::delete('reports/{id}', [ReportingController::class, 'delete'])->middleware('perm:common:report:create');
Route::post('reports/{id}/run', [ReportingController::class, 'run'])->middleware('perm:common:report:view');
