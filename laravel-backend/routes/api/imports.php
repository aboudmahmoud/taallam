<?php

declare(strict_types=1);

use App\Modules\Imports\Http\Controllers\ImportsController;
use Illuminate\Support\Facades\Route;

Route::post('imports', [ImportsController::class, 'start'])->middleware('perm:common:import:run');
Route::get('imports/templates/{entity}', [ImportsController::class, 'template'])->middleware('perm:common:import:run');
Route::get('imports/{id}/report', [ImportsController::class, 'report'])->middleware('perm:common:import:run');
Route::post('imports/{id}/commit', [ImportsController::class, 'commit'])->middleware('perm:common:import:run');
