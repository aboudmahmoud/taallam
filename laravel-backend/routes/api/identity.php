<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

/*
| Identity endpoints, mounted under /api/v1 (Kotlin AuthController, UsersController).
| GET /.well-known/jwks.json is in routes/api.php (outside /api/v1).
*/

Route::get('public/sign-in-mode', [AuthController::class, 'signInMode']);
