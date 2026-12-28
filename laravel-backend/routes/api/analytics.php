<?php

declare(strict_types=1);

use App\Modules\Analytics\Http\Controllers\AnalyticsController;
use App\Modules\Analytics\Http\Controllers\DashboardsController;
use App\Modules\Analytics\Http\Controllers\LevelsController;
use Illuminate\Support\Facades\Route;

// Analytics (M27–M30): not behind a feature; each operation's permission.
Route::get('analytics/students/{id}/subjects', [AnalyticsController::class, 'studentSubjects'])->middleware('perm:analytics:student:view');
Route::get('analytics/students/{id}/mastery', [AnalyticsController::class, 'mastery'])->middleware('perm:analytics:student:view');
Route::get('analytics/students/{id}/engagement', [AnalyticsController::class, 'engagement'])->middleware('perm:analytics:student:view');
Route::get('analytics/levels/student-subjects', [LevelsController::class, 'studentSubjects'])->middleware('perm:analytics:student:view');
Route::get('analytics/levels/student-attendance', [LevelsController::class, 'studentAttendance'])->middleware('perm:analytics:student:view');
Route::get('analytics/levels/teachers', [LevelsController::class, 'teachers'])->middleware('perm:analytics:teacher:view');
Route::get('analytics/early-warnings', [AnalyticsController::class, 'warnings'])->middleware('perm:analytics:student:view');
Route::get('analytics/teachers/{id}/evaluation', [AnalyticsController::class, 'evaluation'])->middleware('perm:analytics:teacher:view');
Route::get('analytics/teacher-evaluation/weights', [AnalyticsController::class, 'weights'])->middleware('perm:analytics:teacher:configure');
Route::put('analytics/teacher-evaluation/weights', [AnalyticsController::class, 'putWeights'])->middleware('perm:analytics:teacher:configure');
Route::get('analytics/subjects', [AnalyticsController::class, 'subject'])->middleware('perm:analytics:subject:view');
Route::get('analytics/exams/{id}/item-analysis', [AnalyticsController::class, 'itemAnalysis'])->middleware('perm:analytics:subject:view');
Route::post('analytics/rebuild', [AnalyticsController::class, 'rebuild'])->middleware('perm:analytics:model:rebuild');
Route::get('dashboards/{kind}', [DashboardsController::class, 'dashboard'])->middleware('perm:analytics:dashboard:view');
Route::post('observations', [DashboardsController::class, 'observe'])->middleware('perm:analytics:teacher:observe');
Route::get('surveys', [DashboardsController::class, 'surveys'])->middleware('perm:analytics:survey:respond');
Route::post('surveys', [DashboardsController::class, 'createSurvey'])->middleware('perm:analytics:teacher:configure');
Route::get('surveys/{id}/teachers', [DashboardsController::class, 'surveyTeachers'])->middleware('perm:analytics:survey:respond');
Route::post('surveys/{id}/responses', [DashboardsController::class, 'respond'])->middleware('perm:analytics:survey:respond');
