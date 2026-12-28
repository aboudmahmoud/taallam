<?php

declare(strict_types=1);

use App\Modules\Attendance\Http\Controllers\AttendanceController;
use Illuminate\Support\Facades\Route;

Route::get('attendance/sessions', [AttendanceController::class, 'sessions'])->middleware('perm:attendance:record:view');
Route::post('attendance/sessions', [AttendanceController::class, 'submit'])->middleware('perm:attendance:record:create');
Route::patch('attendance/records/{id}', [AttendanceController::class, 'update'])->middleware('perm:attendance:record:update');
Route::post('attendance/scan', [AttendanceController::class, 'scan'])->middleware('perm:attendance:record:scan');
Route::post('attendance/excuses', [AttendanceController::class, 'excuse'])->middleware('perm:attendance:excuse:create');
Route::get('attendance/summary', [AttendanceController::class, 'summary'])->middleware('perm:attendance:record:view');
Route::get('staff-attendance', [AttendanceController::class, 'staff'])->middleware('perm:attendance:staff:view');
Route::post('staff-attendance', [AttendanceController::class, 'staffCheck'])->middleware('perm:attendance:staff:check');
