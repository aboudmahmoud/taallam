<?php

declare(strict_types=1);

use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MfaController;
use App\Modules\Identity\Http\Controllers\OtpController;
use App\Modules\Identity\Http\Controllers\PhoneSignInController;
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
Route::post('auth/otp/request', [OtpController::class, 'requestOtp'])->middleware('perm:public');
Route::post('auth/mfa/totp', [MfaController::class, 'enrollTotp'])->middleware('perm:authenticated');
Route::post('auth/mfa/totp/verify', [MfaController::class, 'verifyTotp'])->middleware('perm:authenticated');
Route::post('auth/phone/request', [PhoneSignInController::class, 'requestPhoneCode'])->middleware('perm:public');
Route::post('auth/phone/accounts', [PhoneSignInController::class, 'phoneAccounts'])->middleware('perm:public');
