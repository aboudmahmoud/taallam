<?php

declare(strict_types=1);

use App\Modules\Assessment\Http\Controllers\QuestionsController;
use Illuminate\Support\Facades\Route;

Route::get('questions', [QuestionsController::class, 'list'])->middleware('perm:questions:question:view');
Route::post('questions', [QuestionsController::class, 'create'])->middleware('perm:questions:question:create');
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
