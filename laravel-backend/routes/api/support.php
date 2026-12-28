<?php

declare(strict_types=1);

use App\Modules\Support\Http\Controllers\PrivacyController;
use App\Modules\Support\Http\Controllers\SupportController;
use Illuminate\Support\Facades\Route;

// Tickets, lesson Q&A and improvement plans (M10); behind the support feature, then the operation's permission.
Route::middleware('feature:support')->group(function (): void {
    Route::get('tickets', [SupportController::class, 'tickets'])->middleware('perm:support:ticket:view');
    Route::post('tickets', [SupportController::class, 'createTicket'])->middleware('perm:support:ticket:create');
    Route::get('tickets/{id}', [SupportController::class, 'ticket'])->middleware('perm:support:ticket:view');
    Route::patch('tickets/{id}', [SupportController::class, 'updateTicket'])->middleware('perm:support:ticket:update');
    Route::post('tickets/{id}/comments', [SupportController::class, 'comment'])->middleware('perm:support:ticket:comment');

    Route::get('lessons/{id}/questions', [SupportController::class, 'questions'])->middleware('perm:support:lesson-question:view');
    Route::post('lessons/{id}/questions', [SupportController::class, 'ask'])->middleware('perm:support:lesson-question:create');
    Route::post('lesson-questions/{id}/answers', [SupportController::class, 'answer'])->middleware('perm:support:lesson-question:answer');

    Route::get('improvement-plans', [SupportController::class, 'plans'])->middleware('perm:support:improvement-plan:view');
    Route::post('improvement-plans', [SupportController::class, 'createPlan'])->middleware('perm:support:improvement-plan:create');
    Route::put('improvement-plans/{id}', [SupportController::class, 'updatePlan'])->middleware('perm:support:improvement-plan:update');
});

// Data-subject requests (Law 151/2020): not behind the support feature.
Route::get('privacy/requests', [PrivacyController::class, 'list'])->middleware('perm:authenticated');
Route::post('privacy/requests', [PrivacyController::class, 'create'])->middleware('perm:authenticated');
Route::patch('privacy/requests/{id}', [PrivacyController::class, 'answer'])->middleware('perm:common:privacy:manage');
