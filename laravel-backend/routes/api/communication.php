<?php

declare(strict_types=1);

use App\Modules\Communication\Http\Controllers\AnnouncementController;
use App\Modules\Communication\Http\Controllers\ChatController;
use Illuminate\Support\Facades\Route;

// Chat (M23–M24); behind the chat feature, then the operation's permission.
Route::middleware('feature:chat')->group(function (): void {
    Route::get('conversations', [ChatController::class, 'list'])->middleware('perm:chat:conversation:view');
    Route::post('conversations', [ChatController::class, 'create'])->middleware('perm:chat:conversation:create');
    Route::get('conversations/{id}', [ChatController::class, 'get'])->middleware('perm:chat:conversation:view');
    Route::get('conversations/{id}/messages', [ChatController::class, 'messages'])->middleware('perm:chat:conversation:view');
    Route::post('conversations/{id}/messages', [ChatController::class, 'send'])->middleware('perm:chat:message:send');
    Route::post('conversations/{id}/read', [ChatController::class, 'read'])->middleware('perm:chat:conversation:view');
    Route::patch('conversations/{id}/settings', [ChatController::class, 'settings'])->middleware('perm:chat:conversation:view');
    Route::post('conversations/{id}/members', [ChatController::class, 'addMembers'])->middleware('perm:chat:conversation:create');

    Route::patch('messages/{id}', [ChatController::class, 'edit'])->middleware('perm:chat:message:send');
    Route::delete('messages/{id}', [ChatController::class, 'delete'])->middleware('perm:chat:message:send');
    Route::post('messages/{id}/report', [ChatController::class, 'report'])->middleware('perm:chat:message:report');

    Route::get('chat/contacts', [ChatController::class, 'contacts'])->middleware('perm:chat:conversation:create');
    Route::get('chat/search', [ChatController::class, 'search'])->middleware('perm:chat:conversation:view');
    Route::post('chat/blocks', [ChatController::class, 'block'])->middleware('perm:chat:message:report');
    Route::delete('chat/blocks/{userId}', [ChatController::class, 'unblock'])->middleware('perm:chat:message:report');
    Route::get('chat/policy', [ChatController::class, 'policy'])->middleware('perm:chat:policy:view');
    Route::put('chat/policy', [ChatController::class, 'savePolicy'])->middleware('perm:chat:policy:update');
    Route::get('chat/moderation/reports', [ChatController::class, 'reports'])->middleware('perm:chat:moderation:view');
    Route::post('chat/moderation/reports/{id}/decision', [ChatController::class, 'decide'])->middleware('perm:chat:moderation:view');
    Route::post('chat/moderation/exports', [ChatController::class, 'export'])->middleware('perm:chat:moderation:export');
});

// Announcements of the office (M25): not behind the chat feature.
Route::get('announcements', [AnnouncementController::class, 'list'])->middleware('perm:notifications:announcement:send');
Route::post('announcements', [AnnouncementController::class, 'send'])->middleware('perm:notifications:announcement:send');
