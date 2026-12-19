<?php

declare(strict_types=1);

use App\Modules\Assessment\Http\Controllers\AiDraftController;
use App\Modules\Assessment\Http\Controllers\ExamPrintingController;
use App\Modules\Assessment\Http\Controllers\ExamsController;
use App\Modules\Assessment\Http\Controllers\OnlineExamController;
use App\Modules\Assessment\Http\Controllers\QuestionImportController;
use App\Modules\Assessment\Http\Controllers\QuestionsController;
use Illuminate\Support\Facades\Route;

Route::get('questions', [QuestionsController::class, 'list'])->middleware('perm:questions:question:view');
Route::post('questions', [QuestionsController::class, 'create'])->middleware('perm:questions:question:create');
Route::post('questions/import/word', [QuestionImportController::class, 'importWord'])->middleware('perm:questions:question:import');
Route::get('questions/import/word-template', [QuestionImportController::class, 'wordTemplate'])->middleware('perm:questions:question:import');
Route::post('questions/ai-drafts', [AiDraftController::class, 'generate'])->middleware(['feature:ai', 'perm:questions:question:ai-generate']);
Route::get('questions/{id}', [QuestionsController::class, 'get'])->middleware('perm:questions:question:view');
Route::get('questions/{id}/versions', [QuestionsController::class, 'versions'])->middleware('perm:questions:question:view');
Route::put('questions/{id}', [QuestionsController::class, 'update'])->middleware('perm:questions:question:update');
Route::post('questions/{id}/review', [QuestionsController::class, 'review'])->middleware('perm:questions:question:view');
Route::delete('questions/{id}', [QuestionsController::class, 'delete'])->middleware('perm:questions:question:delete');

Route::get('question-pools', [QuestionsController::class, 'pools'])->middleware('perm:questions:question:view');
Route::post('question-pools', [QuestionsController::class, 'createPool'])->middleware('perm:questions:question:create');
Route::get('question-pools/{id}', [QuestionsController::class, 'pool'])->middleware('perm:questions:question:view');
Route::put('question-pools/{id}', [QuestionsController::class, 'updatePool'])->middleware('perm:questions:question:create');
Route::delete('question-pools/{id}', [QuestionsController::class, 'deletePool'])->middleware('perm:questions:question:create');

Route::get('exams', [ExamsController::class, 'list'])->middleware('perm:exams:exam:view');
Route::post('exams', [ExamsController::class, 'create'])->middleware('perm:exams:exam:create');
Route::get('exams/{id}', [ExamsController::class, 'get'])->middleware('perm:exams:exam:view');
Route::put('exams/{id}', [ExamsController::class, 'update'])->middleware('perm:exams:exam:update');
Route::delete('exams/{id}', [ExamsController::class, 'delete'])->middleware('perm:exams:exam:delete');
Route::put('exams/{id}/structure', [ExamsController::class, 'structure'])->middleware('perm:exams:exam:update');
Route::post('exams/{id}/blueprint', [ExamsController::class, 'blueprint'])->middleware('perm:exams:exam:update');
Route::post('exams/{id}/review', [ExamsController::class, 'review'])->middleware('perm:exams:exam:view');
Route::post('exams/{id}/copy', [ExamsController::class, 'copy'])->middleware('perm:exams:exam:create');
Route::get('exams/{id}/variants', [ExamsController::class, 'variants'])->middleware('perm:exams:exam:view');
Route::post('exams/{id}/print', [ExamPrintingController::class, 'print'])->middleware('perm:exams:exam:print');
Route::post('exams/{id}/seating', [ExamPrintingController::class, 'seating'])->middleware('perm:exams:exam:print');
Route::get('exams/{id}/sittings', [OnlineExamController::class, 'sittings'])->middleware('perm:exams:sitting:view');
Route::post('exams/{id}/sittings', [OnlineExamController::class, 'schedule'])->middleware('perm:exams:sitting:create');
Route::get('sittings/{id}/monitor', [OnlineExamController::class, 'monitor'])->middleware('perm:exams:sitting:monitor');
Route::put('sittings/{id}/accommodations', [OnlineExamController::class, 'accommodations'])->middleware('perm:exams:sitting:update');
Route::get('me/exams', [OnlineExamController::class, 'mine'])->middleware('perm:exams:attempt:take');
Route::get('students/{studentId}/exams', [OnlineExamController::class, 'ofStudent'])->middleware('perm:grading:result:view');
Route::post('sittings/{id}/attempts', [OnlineExamController::class, 'start'])->middleware('perm:exams:attempt:take');
Route::get('attempts/{id}', [OnlineExamController::class, 'resume'])->middleware('perm:exams:attempt:take');
Route::post('attempts/{id}/answers', [OnlineExamController::class, 'save'])->middleware('perm:exams:attempt:take');
Route::post('attempts/{id}/events', [OnlineExamController::class, 'events'])->middleware('perm:exams:attempt:take');
Route::post('attempts/{id}/submit', [OnlineExamController::class, 'submit'])->middleware('perm:exams:attempt:take');
Route::get('grading-queue', [OnlineExamController::class, 'queue'])->middleware('perm:exams:essay:grade');
Route::post('attempts/{id}/essay-grades', [OnlineExamController::class, 'gradeEssay'])->middleware('perm:exams:essay:grade');
