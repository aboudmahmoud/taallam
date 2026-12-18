<?php

declare(strict_types=1);

use App\Modules\Audit\Http\Controllers\AuditController;
use Illuminate\Support\Facades\Route;

/*
| Audit endpoints, mounted under /api/v1 (Kotlin AuditController).
*/

Route::get('audit-events', [AuditController::class, 'search'])->middleware('perm:common:audit:view');
