<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\ConsentsController;
use App\Modules\Identity\Http\Controllers\MfaController;
use App\Modules\Identity\Http\Controllers\OtpController;
use App\Modules\Identity\Http\Controllers\PhoneSignInController;
use App\Modules\Identity\Http\Controllers\SessionsController;
use App\Modules\Identity\Http\Controllers\UsersController;
use Illuminate\Support\Facades\Route;

/*
| Identity endpoints, mounted under /api/v1 (Kotlin AuthController, UsersController), each with
| the permission of its `x-permission`. GET /.well-known/jwks.json is in routes/api.php.
*/

Route::get('public/sign-in-mode', [AuthController::class, 'signInMode'])->middleware('perm:public');
Route::post('auth/token', [AuthController::class, 'token'])->middleware('perm:public');
Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('perm:authenticated');
Route::get('auth/me', [AuthController::class, 'me'])->middleware('perm:authenticated');
Route::post('auth/password/change', [AuthController::class, 'changePassword'])->middleware('perm:authenticated');
Route::post('auth/otp/request', [OtpController::class, 'requestOtp'])->middleware(['throttle:otp-requests', 'perm:public']);
Route::post('auth/mfa/totp', [MfaController::class, 'enrollTotp'])->middleware('perm:authenticated');
Route::post('auth/mfa/totp/verify', [MfaController::class, 'verifyTotp'])->middleware('perm:authenticated');
Route::post('auth/phone/request', [PhoneSignInController::class, 'requestPhoneCode'])->middleware(['throttle:otp-requests', 'perm:public']);
Route::post('auth/phone/accounts', [PhoneSignInController::class, 'phoneAccounts'])->middleware('perm:public');

Route::get('users', [UsersController::class, 'list'])->middleware('perm:identity:user:view');
Route::post('users', [UsersController::class, 'create'])->middleware('perm:identity:user:create');
Route::get('users/{id}', [UsersController::class, 'get'])->middleware('perm:identity:user:view');
Route::patch('users/{id}', [UsersController::class, 'update'])->middleware('perm:identity:user:update');
Route::get('users/{id}/role-assignments', [UsersController::class, 'assignments'])->middleware('perm:identity:role:view');
Route::post('users/{id}/role-assignments', [UsersController::class, 'assign'])->middleware('perm:identity:role:assign');
Route::delete('role-assignments/{id}', [UsersController::class, 'revoke'])->middleware('perm:identity:role:assign');
Route::get('roles', [UsersController::class, 'roles'])->middleware('perm:identity:role:view');
Route::post('roles', [UsersController::class, 'createRole'])->middleware('perm:identity:role:create');
Route::put('roles/{id}', [UsersController::class, 'updateRole'])->middleware('perm:identity:role:update');
Route::delete('roles/{id}', [UsersController::class, 'deleteRole'])->middleware('perm:identity:role:delete');
Route::get('permissions', [UsersController::class, 'permissions'])->middleware('perm:identity:role:view');

Route::post('auth/context', [SessionsController::class, 'switchContext'])->middleware('perm:authenticated');
Route::get('auth/sessions', [SessionsController::class, 'sessions'])->middleware('perm:authenticated');
Route::delete('auth/sessions/{id}', [SessionsController::class, 'revoke'])->middleware('perm:authenticated');
Route::get('consents', [ConsentsController::class, 'list'])->middleware('perm:identity:consent:view');
Route::post('consents', [ConsentsController::class, 'grant'])->middleware('perm:identity:consent:grant');
Route::post('consents/{id}/revoke', [ConsentsController::class, 'revoke'])->middleware('perm:identity:consent:grant');
