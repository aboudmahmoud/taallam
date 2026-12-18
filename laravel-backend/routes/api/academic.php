<?php

declare(strict_types=1);

use App\Modules\Academic\Http\Controllers\YearsController;
use Illuminate\Support\Facades\Route;

/*
| Academic endpoints, mounted under /api/v1 (Kotlin AcademicController).
*/

Route::get('academic-years', [YearsController::class, 'index'])->middleware('perm:academic:year:view');
Route::post('academic-years', [YearsController::class, 'store'])->middleware('perm:academic:year:create');
Route::post('academic-years/{id}/activate', [YearsController::class, 'activate'])->middleware('perm:academic:year:update');
Route::get('academic-years/{id}/terms', [YearsController::class, 'terms'])->middleware('perm:academic:year:view');
Route::put('academic-years/{id}/terms', [YearsController::class, 'replaceTerms'])->middleware('perm:academic:year:update');
Route::get('academic-years/{id}/grading-periods', [YearsController::class, 'periods'])->middleware('perm:academic:year:view');
Route::post('academic-years/{id}/grading-periods', [YearsController::class, 'createPeriod'])->middleware('perm:academic:year:update');
Route::post('academic-years/{id}/rollover', [YearsController::class, 'rollover'])->middleware('perm:academic:year:rollover');
