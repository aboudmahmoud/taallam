<?php

declare(strict_types=1);

use App\Modules\Grading\Http\Controllers\AppealsController;
use App\Modules\Grading\Http\Controllers\GradingController;
use App\Modules\Grading\Http\Controllers\ReportCardsController;
use Illuminate\Support\Facades\Route;

Route::get('assessments', [GradingController::class, 'assessments'])->middleware('perm:grading:assessment:view');
Route::post('assessments', [GradingController::class, 'createAssessment'])->middleware('perm:grading:assessment:create');
Route::get('assessments/{id}/marks', [GradingController::class, 'sheet'])->middleware('perm:grading:mark:view');
Route::put('assessments/{id}/marks', [GradingController::class, 'saveMarks'])->middleware('perm:grading:mark:enter');
Route::post('assessments/{id}/workflow', [GradingController::class, 'workflow'])->middleware('perm:grading:mark:workflow');
Route::get('assessments/{id}/workflow', [GradingController::class, 'workflowHistory'])->middleware('perm:grading:mark:view');
Route::post('marks/{id}/amendments', [GradingController::class, 'amend'])->middleware('perm:grading:mark:amend');
Route::get('marks/{id}/history', [GradingController::class, 'history'])->middleware('perm:grading:mark:view');
Route::get('mark-amendments', [GradingController::class, 'pendingAmendments'])->middleware('perm:grading:mark:workflow');
Route::post('mark-amendments/{id}/decision', [GradingController::class, 'decideAmendment'])->middleware('perm:grading:mark:workflow');

Route::get('grading-schemes', [GradingController::class, 'schemes'])->middleware('perm:grading:scheme:view');
Route::post('grading-schemes', [GradingController::class, 'createScheme'])->middleware('perm:grading:scheme:create');
Route::put('grading-schemes/{id}', [GradingController::class, 'updateScheme'])->middleware('perm:grading:scheme:update');
Route::post('grading-schemes/{id}/preview', [GradingController::class, 'preview'])->middleware('perm:grading:scheme:view');
Route::get('results', [GradingController::class, 'results'])->middleware('perm:grading:result:view');
Route::get('results/exams/{assessmentId}/students/{studentId}/paper', [ReportCardsController::class, 'paper'])->middleware('perm:grading:result:view');

Route::post('report-cards', [ReportCardsController::class, 'generate'])->middleware('perm:grading:report-card:generate');
Route::get('report-cards', [ReportCardsController::class, 'list'])->middleware('perm:grading:report-card:view');
Route::get('report-cards/print', [ReportCardsController::class, 'print'])->middleware('perm:grading:report-card:view');
Route::get('transcripts/{studentId}', [ReportCardsController::class, 'transcript'])->middleware('perm:grading:report-card:view');

Route::get('appeals', [AppealsController::class, 'list'])->middleware('perm:grading:appeal:view');
Route::post('appeals', [AppealsController::class, 'file'])->middleware('perm:grading:appeal:create');
// Reviewer actions also need grading:appeal:process (checked in the service); re-markers and filers act with view access.
Route::post('appeals/{id}/transition', [AppealsController::class, 'transition'])->middleware('perm:grading:appeal:view');
Route::get('grading/settings', [AppealsController::class, 'settings'])->middleware('perm:grading:scheme:view');
Route::put('grading/settings', [AppealsController::class, 'saveSettings'])->middleware('perm:grading:scheme:update');
