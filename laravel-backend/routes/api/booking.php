<?php

declare(strict_types=1);

use App\Modules\Booking\Http\Controllers\PublicTutoringController;
use App\Modules\Booking\Http\Controllers\TutoringController;
use Illuminate\Support\Facades\Route;

// Public catalog and external learner signup (R26.1, R26.2): the tenant comes from its code.
Route::get('public/tutoring/catalog', [PublicTutoringController::class, 'catalog'])->middleware('perm:public');
Route::post('public/learners/register', [PublicTutoringController::class, 'register'])->middleware('perm:public');

// Tutoring (M26): behind the tutoring feature, then the operation's permission.
Route::middleware('feature:tutoring')->prefix('tutoring')->group(function (): void {
    Route::get('offerings', [TutoringController::class, 'offerings'])->middleware('perm:tutoring:offering:view');
    Route::post('offerings', [TutoringController::class, 'create'])->middleware('perm:tutoring:offering:create');
    Route::get('offerings/{id}', [TutoringController::class, 'offering'])->middleware('perm:tutoring:offering:view');
    Route::put('offerings/{id}', [TutoringController::class, 'update'])->middleware('perm:tutoring:offering:update');
    Route::post('offerings/{id}/sessions', [TutoringController::class, 'schedule'])->middleware('perm:tutoring:offering:update');
    Route::post('sessions/{id}/cancel', [TutoringController::class, 'cancelSession'])->middleware('perm:tutoring:offering:update');

    Route::get('bookings', [TutoringController::class, 'bookings'])->middleware('perm:tutoring:booking:view');
    Route::post('bookings', [TutoringController::class, 'book'])->middleware('perm:tutoring:booking:create');
    Route::get('bookings/{id}', [TutoringController::class, 'booking'])->middleware('perm:tutoring:booking:view');
    Route::get('bookings/{id}/qr', [TutoringController::class, 'code'])->middleware('perm:tutoring:booking:view');
    Route::post('bookings/{id}/cancel', [TutoringController::class, 'cancel'])->middleware('perm:tutoring:booking:cancel');
    Route::post('check-ins', [TutoringController::class, 'checkIn'])->middleware('perm:tutoring:booking:check-in');

    Route::get('learners/me', [TutoringController::class, 'me'])->middleware('perm:tutoring:booking:view');
    Route::post('learners/me/guardian-consent', [TutoringController::class, 'consent'])->middleware('perm:tutoring:booking:create');
    Route::post('learners/me/guardian-consent/resend', [TutoringController::class, 'resend'])->middleware('perm:tutoring:booking:create');

    Route::get('settlements', [TutoringController::class, 'settlements'])->middleware('perm:tutoring:settlement:view');
    Route::post('settlements', [TutoringController::class, 'generate'])->middleware('perm:tutoring:settlement:create');
    Route::post('settlements/{id}/status', [TutoringController::class, 'settlementStatus'])->middleware('perm:tutoring:settlement:approve');
});
