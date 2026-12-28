<?php

declare(strict_types=1);

use App\Modules\University\Http\Controllers\UniversityController;
use Illuminate\Support\Facades\Route;

// University mode (M32): behind the university feature, then the operation's permission.
Route::middleware('feature:university')->prefix('university')->group(function (): void {
    Route::get('courses', [UniversityController::class, 'courses'])->middleware('perm:university:course:view');
    Route::post('courses', [UniversityController::class, 'createCourse'])->middleware('perm:university:course:create');
    Route::put('courses/{id}', [UniversityController::class, 'updateCourse'])->middleware('perm:university:course:create');
    Route::get('terms', [UniversityController::class, 'terms'])->middleware('perm:university:course:view');
    Route::get('sections', [UniversityController::class, 'sections'])->middleware('perm:university:course:view');
    Route::post('sections', [UniversityController::class, 'createSection'])->middleware('perm:university:course:create');
    Route::post('sections/{id}/grades', [UniversityController::class, 'grade'])->middleware('perm:university:grade:enter');
    Route::get('registration-windows/{id}', [UniversityController::class, 'window'])->middleware('perm:university:course:view');
    Route::put('registration-windows/{id}', [UniversityController::class, 'saveWindow'])->middleware('perm:university:settings:update');
    Route::get('rules', [UniversityController::class, 'rules'])->middleware('perm:university:course:view');
    Route::put('rules', [UniversityController::class, 'saveRules'])->middleware('perm:university:settings:update');
    Route::get('registrations', [UniversityController::class, 'registrations'])->middleware('perm:university:registration:view');
    Route::post('registrations', [UniversityController::class, 'register'])->middleware('perm:university:registration:create');
    Route::post('registrations/{id}/drop', [UniversityController::class, 'drop'])->middleware('perm:university:registration:create');
    Route::get('students/{id}/standing', [UniversityController::class, 'standing'])->middleware('perm:university:registration:view');
});
