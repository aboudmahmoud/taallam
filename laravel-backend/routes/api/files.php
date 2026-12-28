<?php

declare(strict_types=1);

use App\Modules\Files\Http\Controllers\FilesController;
use Illuminate\Support\Facades\Route;

/*
| Files endpoints, mounted under /api/v1 (Kotlin FilesController).
*/

Route::post('files', [FilesController::class, 'createUpload'])->middleware('perm:authenticated');
Route::get('files/{id}', [FilesController::class, 'get'])->middleware('perm:authenticated');
Route::put('files/{id}/content', [FilesController::class, 'upload'])->middleware('perm:authenticated');
Route::get('files/{id}/content', [FilesController::class, 'download'])->middleware('perm:public');
