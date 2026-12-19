<?php

declare(strict_types=1);

use App\Modules\Curriculum\Http\Controllers\AssignmentsController;
use App\Modules\Curriculum\Http\Controllers\TeachingController;
use Illuminate\Support\Facades\Route;

Route::get('teaching-assignments', [AssignmentsController::class, 'index'])->middleware('perm:curriculum:assignment:view');
Route::post('teaching-assignments', [AssignmentsController::class, 'store'])->middleware('perm:curriculum:assignment:create');
Route::post('teaching-assignments/{id}/reassign', [AssignmentsController::class, 'reassign'])->middleware('perm:curriculum:assignment:update');
Route::get('teaching-assignments/{id}/roster', [AssignmentsController::class, 'roster'])->middleware('perm:curriculum:assignment:view');
Route::get('elective-groups', [AssignmentsController::class, 'groups'])->middleware('perm:curriculum:assignment:view');
Route::post('elective-groups', [AssignmentsController::class, 'createGroup'])->middleware('perm:curriculum:assignment:create');

Route::get('syllabi', [TeachingController::class, 'syllabi'])->middleware('perm:curriculum:syllabus:view');
Route::post('syllabi', [TeachingController::class, 'createSyllabus'])->middleware('perm:curriculum:syllabus:create');
Route::get('syllabi/{id}', [TeachingController::class, 'showSyllabus'])->middleware('perm:curriculum:syllabus:view');
Route::put('syllabi/{id}', [TeachingController::class, 'replaceSyllabus'])->middleware('perm:curriculum:syllabus:update');
Route::get('teaching-plans', [TeachingController::class, 'plans'])->middleware('perm:curriculum:plan:view');
Route::post('teaching-plans', [TeachingController::class, 'createPlan'])->middleware('perm:curriculum:plan:create');
Route::get('teaching-plans/{id}', [TeachingController::class, 'showPlan'])->middleware('perm:curriculum:plan:view');
Route::put('teaching-plans/{id}', [TeachingController::class, 'replacePlan'])->middleware('perm:curriculum:plan:create');
Route::get('teaching-plans/{id}/deliveries', [TeachingController::class, 'deliveries'])->middleware('perm:curriculum:plan:view');
Route::post('teaching-plans/{id}/deliveries', [TeachingController::class, 'markTaught'])->middleware('perm:curriculum:plan:mark-taught');
Route::get('coverage', [TeachingController::class, 'coverage'])->middleware('perm:curriculum:plan:view');
Route::get('curriculum/settings', [TeachingController::class, 'settings'])->middleware('perm:curriculum:plan:view');
Route::put('curriculum/settings', [TeachingController::class, 'updateSettings'])->middleware('perm:curriculum:syllabus:update');
