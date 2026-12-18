<?php

declare(strict_types=1);

use App\Modules\People\Http\Controllers\StudentsController;
use Illuminate\Support\Facades\Route;

Route::get('students', [StudentsController::class, 'index'])->middleware('perm:people:student:view');
Route::post('students', [StudentsController::class, 'store'])->middleware('perm:people:student:create');
Route::get('students/{id}', [StudentsController::class, 'show'])->middleware('perm:people:student:view');
Route::put('students/{id}', [StudentsController::class, 'update'])->middleware('perm:people:student:update');
Route::get('students/{id}/guardians', [StudentsController::class, 'guardians'])->middleware('perm:people:student:view');
Route::post('students/{id}/guardians', [StudentsController::class, 'linkGuardian'])->middleware('perm:people:student:update');
Route::get('students/{id}/enrollments', [StudentsController::class, 'enrollments'])->middleware('perm:people:student:view');
Route::post('students/{id}/enrollments', [StudentsController::class, 'enroll'])->middleware('perm:people:enrollment:create');
Route::post('students/{id}/lifecycle', [StudentsController::class, 'lifecycle'])->middleware('perm:people:enrollment:update');
Route::get('classes/{id}/students', [StudentsController::class, 'classStudents'])->middleware('perm:people:student:view');
Route::get('me/children', [StudentsController::class, 'myChildren'])->middleware('perm:people:student:view');
Route::get('guardians', [StudentsController::class, 'listGuardians'])->middleware('perm:people:guardian:view');
Route::post('guardians', [StudentsController::class, 'createGuardian'])->middleware('perm:people:guardian:create');
