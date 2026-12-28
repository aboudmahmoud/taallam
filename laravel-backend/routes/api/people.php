<?php

declare(strict_types=1);

use App\Modules\People\Http\Controllers\AdmissionsController;
use App\Modules\People\Http\Controllers\IdCardsController;
use App\Modules\People\Http\Controllers\StaffController;
use App\Modules\People\Http\Controllers\StudentRecordsController;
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
Route::get('students/{id}/documents', [StudentRecordsController::class, 'documents'])->middleware('perm:people:document:view');
Route::post('students/{id}/documents', [StudentRecordsController::class, 'addDocument'])->middleware('perm:people:document:create');
Route::get('students/{id}/medical', [StudentRecordsController::class, 'medical'])->middleware('perm:people:medical:view');
Route::put('students/{id}/medical', [StudentRecordsController::class, 'updateMedical'])->middleware('perm:people:medical:update');
Route::get('staff', [StaffController::class, 'index'])->middleware('perm:people:staff:view');
Route::post('staff', [StaffController::class, 'store'])->middleware('perm:people:staff:create');
Route::get('staff/{id}', [StaffController::class, 'show'])->middleware('perm:people:staff:view');
Route::put('staff/{id}', [StaffController::class, 'update'])->middleware('perm:people:staff:update');
Route::post('staff/{id}/contracts', [StaffController::class, 'addContract'])->middleware('perm:people:staff:update');
Route::get('admissions/stages', [AdmissionsController::class, 'stages'])->middleware('perm:admissions:application:view');
Route::get('admissions/applications', [AdmissionsController::class, 'index'])->middleware('perm:admissions:application:view');
Route::post('admissions/applications', [AdmissionsController::class, 'store'])->middleware('perm:admissions:application:create');
Route::post('admissions/applications/{id}/transition', [AdmissionsController::class, 'transition'])->middleware('perm:admissions:application:update');
Route::post('admissions/applications/{id}/interviews', [AdmissionsController::class, 'interview'])->middleware('perm:admissions:application:update');
Route::post('admissions/applications/{id}/enroll', [AdmissionsController::class, 'enroll'])->middleware('perm:admissions:application:approve');
Route::get('students/{id}/id-card', [IdCardsController::class, 'show'])->middleware('perm:people:student:view');
Route::post('id-cards/verify', [IdCardsController::class, 'verify'])->middleware('perm:people:student:scan');
