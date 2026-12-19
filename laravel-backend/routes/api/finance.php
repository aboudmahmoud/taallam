<?php

declare(strict_types=1);

use App\Modules\Finance\Http\Controllers\FeesController;
use Illuminate\Support\Facades\Route;

Route::get('fee-items', [FeesController::class, 'items'])->middleware('perm:finance:fee:view');
Route::post('fee-items', [FeesController::class, 'createItem'])->middleware('perm:finance:fee:create');
Route::get('fee-structures', [FeesController::class, 'structures'])->middleware('perm:finance:fee:view');
Route::post('fee-structures', [FeesController::class, 'createStructure'])->middleware('perm:finance:fee:create');
Route::post('fee-structures/{id}/assign', [FeesController::class, 'assign'])->middleware('perm:finance:fee:assign');
Route::get('discount-rules', [FeesController::class, 'rules'])->middleware('perm:finance:discount:view');
Route::post('discount-rules', [FeesController::class, 'createRule'])->middleware('perm:finance:discount:create');
Route::get('discount-grants', [FeesController::class, 'grants'])->middleware('perm:finance:discount:view');
Route::post('discount-grants', [FeesController::class, 'requestGrant'])->middleware('perm:finance:discount:create');
Route::post('discount-grants/{id}/review', [FeesController::class, 'reviewGrant'])->middleware('perm:finance:discount:approve');
Route::get('students/{id}/ledger', [FeesController::class, 'ledger'])->middleware('perm:finance:ledger:view');
Route::get('invoices', [FeesController::class, 'invoices'])->middleware('perm:finance:invoice:view');
Route::post('invoices', [FeesController::class, 'createInvoice'])->middleware('perm:finance:invoice:create');
Route::get('finance/settings', [FeesController::class, 'getSettings'])->middleware('perm:finance:fee:view');
Route::put('finance/settings', [FeesController::class, 'putSettings'])->middleware('perm:finance:fee:create');
