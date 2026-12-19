<?php

declare(strict_types=1);

use App\Modules\Addons\Certificates\Http\Controllers\CertificateController;
use Illuminate\Support\Facades\Route;

// Certificates add-on (M34), behind the certificates feature.
Route::middleware('feature:certificates')->prefix('addons/certificates')->group(function (): void {
    Route::get('/', [CertificateController::class, 'list'])->middleware('perm:addons:certificates:view');
    Route::post('/', [CertificateController::class, 'issue'])->middleware('perm:addons:certificates:issue');
    Route::post('{id}/revoke', [CertificateController::class, 'revoke'])->middleware('perm:addons:certificates:issue');
    Route::get('templates', [CertificateController::class, 'templates'])->middleware('perm:addons:certificates:issue');
    Route::post('templates', [CertificateController::class, 'createTemplate'])->middleware('perm:addons:certificates:issue');
    Route::put('templates/{id}', [CertificateController::class, 'updateTemplate'])->middleware('perm:addons:certificates:issue');
    Route::delete('templates/{id}', [CertificateController::class, 'deleteTemplate'])->middleware('perm:addons:certificates:issue');
});

// Public verification: works even after the institution switches the add-on off.
Route::get('public/certificates/{code}', [CertificateController::class, 'verify'])->middleware('perm:public');
