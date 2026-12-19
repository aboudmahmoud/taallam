<?php

declare(strict_types=1);

use App\Modules\Curriculum\Http\Controllers\AssignmentsController;
use Illuminate\Support\Facades\Route;

Route::get('teaching-assignments', [AssignmentsController::class, 'index'])->middleware('perm:curriculum:assignment:view');
Route::post('teaching-assignments', [AssignmentsController::class, 'store'])->middleware('perm:curriculum:assignment:create');
Route::post('teaching-assignments/{id}/reassign', [AssignmentsController::class, 'reassign'])->middleware('perm:curriculum:assignment:update');
Route::get('teaching-assignments/{id}/roster', [AssignmentsController::class, 'roster'])->middleware('perm:curriculum:assignment:view');
Route::get('elective-groups', [AssignmentsController::class, 'groups'])->middleware('perm:curriculum:assignment:view');
Route::post('elective-groups', [AssignmentsController::class, 'createGroup'])->middleware('perm:curriculum:assignment:create');
