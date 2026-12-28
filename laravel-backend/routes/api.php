<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Controllers\JwksController;
use Illuminate\Support\Facades\Route;

/*
| Routes outside /api/v1.
| Module endpoints live in routes/api/{module}.php and are mounted under /api/v1
| by App\Providers\ModuleServiceProvider.
*/

Route::get('.well-known/jwks.json', JwksController::class)->middleware('perm:public');
