<?php

declare(strict_types=1);

use App\Platform\Http\Controllers\JobsController;
use Illuminate\Support\Facades\Route;

/*
| Platform endpoints, mounted under /api/v1 by the module loader (03 §4).
*/

Route::get('jobs/{id}', [JobsController::class, 'show'])->middleware('perm:authenticated');
