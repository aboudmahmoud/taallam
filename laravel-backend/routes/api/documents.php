<?php

declare(strict_types=1);

use App\Modules\Documents\Http\Controllers\DocumentTemplatesController;
use Illuminate\Support\Facades\Route;

Route::get('document-templates', [DocumentTemplatesController::class, 'index'])->middleware('perm:common:template:view');
Route::post('document-templates', [DocumentTemplatesController::class, 'store'])->middleware('perm:common:template:update');
Route::get('document-templates/kinds', [DocumentTemplatesController::class, 'kinds'])->middleware('perm:common:template:view');
Route::post('document-templates/preview', [DocumentTemplatesController::class, 'previewDraft'])->middleware('perm:common:template:view');
Route::get('document-templates/{id}', [DocumentTemplatesController::class, 'show'])->middleware('perm:common:template:view');
Route::put('document-templates/{id}', [DocumentTemplatesController::class, 'update'])->middleware('perm:common:template:update');
Route::delete('document-templates/{id}', [DocumentTemplatesController::class, 'destroy'])->middleware('perm:common:template:update');
Route::post('document-templates/{id}/preview', [DocumentTemplatesController::class, 'preview'])->middleware('perm:common:template:view');
