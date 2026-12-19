<?php

declare(strict_types=1);

use App\Modules\Content\Http\Controllers\ContentController;
use Illuminate\Support\Facades\Route;

Route::get('content', [ContentController::class, 'list'])->middleware('perm:content:item:view');
Route::post('content', [ContentController::class, 'create'])->middleware('perm:content:item:create');
Route::get('content/{id}', [ContentController::class, 'get'])->middleware('perm:content:item:view');
Route::put('content/{id}', [ContentController::class, 'save'])->middleware('perm:content:item:update');
Route::delete('content/{id}', [ContentController::class, 'delete'])->middleware('perm:content:item:update');
Route::post('content/{id}/publish', [ContentController::class, 'publish'])->middleware('perm:content:item:publish');
Route::delete('content/{id}/publish', [ContentController::class, 'unpublish'])->middleware('perm:content:item:publish');
Route::post('content/{id}/shares', [ContentController::class, 'share'])->middleware('perm:content:item:share');
Route::delete('content/{id}/shares/{teacherId}', [ContentController::class, 'unshare'])->middleware('perm:content:item:share');
Route::post('content/{id}/copy', [ContentController::class, 'copy'])->middleware('perm:content:item:create');
Route::get('content/{id}/offline-package', [ContentController::class, 'offlinePackage'])->middleware('perm:content:item:view');

Route::get('homework', [ContentController::class, 'homeworkList'])->middleware('perm:homework:item:view');
Route::post('homework', [ContentController::class, 'createHomework'])->middleware('perm:homework:item:create');
Route::get('homework/{id}', [ContentController::class, 'getHomework'])->middleware('perm:homework:item:view');
Route::put('homework/{id}', [ContentController::class, 'updateHomework'])->middleware('perm:homework:item:create');
Route::delete('homework/{id}', [ContentController::class, 'deleteHomework'])->middleware('perm:homework:item:create');
Route::get('homework/{id}/submissions', [ContentController::class, 'submissions'])->middleware('perm:homework:submission:view');
Route::post('homework/{id}/submissions', [ContentController::class, 'submit'])->middleware('perm:homework:submission:create');
Route::post('submissions/{id}/grade', [ContentController::class, 'grade'])->middleware('perm:homework:submission:grade');
