<?php

declare(strict_types=1);

use App\Modules\Notification\Http\Controllers\NotificationsController;
use Illuminate\Support\Facades\Route;

Route::get('notifications', [NotificationsController::class, 'index'])->middleware('perm:authenticated');
Route::post('notifications/read', [NotificationsController::class, 'read'])->middleware('perm:authenticated');
Route::get('notifications/preferences', [NotificationsController::class, 'preferences'])->middleware('perm:authenticated');
Route::put('notifications/preferences', [NotificationsController::class, 'savePreferences'])->middleware('perm:authenticated');
Route::post('devices', [NotificationsController::class, 'registerDevice'])->middleware('perm:authenticated');
Route::get('notification-templates', [NotificationsController::class, 'templates'])->middleware('perm:notifications:template:view');
Route::put('notification-templates', [NotificationsController::class, 'upsertTemplate'])->middleware('perm:notifications:template:update');
