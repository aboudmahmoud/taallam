<?php

declare(strict_types=1);

use App\Modules\Finance\Http\Controllers\BackOfficeController;
use App\Modules\Finance\Http\Controllers\FeesController;
use App\Modules\Finance\Http\Controllers\FinanceDocumentsController;
use App\Modules\Finance\Http\Controllers\OnlinePaymentsController;
use App\Modules\Finance\Http\Controllers\PaymentsController;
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

Route::get('payments', [PaymentsController::class, 'index'])->middleware('perm:finance:payment:view');
Route::post('payments', [PaymentsController::class, 'record'])->middleware('perm:finance:payment:collect');
Route::post('payments/{id}/reversals', [PaymentsController::class, 'requestReversal'])->middleware('perm:finance:payment:reverse-request');
Route::get('payment-reversals', [PaymentsController::class, 'reversals'])->middleware('perm:finance:payment:view');
Route::post('payment-reversals/{id}/review', [PaymentsController::class, 'reviewReversal'])->middleware('perm:finance:payment:reverse-approve');
Route::post('receipts/{id}/send', [PaymentsController::class, 'sendReceipt'])->middleware('perm:finance:payment:collect');
Route::post('receipt-blocks', [PaymentsController::class, 'reserveBlock'])->middleware('perm:finance:payment:collect');
Route::get('cashier-shifts', [PaymentsController::class, 'shifts'])->middleware('perm:finance:shift:view');
Route::post('cashier-shifts', [PaymentsController::class, 'openShift'])->middleware('perm:finance:shift:operate');
Route::post('cashier-shifts/{id}/close', [PaymentsController::class, 'closeShift'])->middleware('perm:finance:shift:operate');

Route::get('exchange-rates', [BackOfficeController::class, 'rates'])->middleware('perm:finance:exchange-rate:view');
Route::post('exchange-rates', [BackOfficeController::class, 'createRate'])->middleware('perm:finance:exchange-rate:update');
Route::get('expense-categories', [BackOfficeController::class, 'categories'])->middleware('perm:finance:expense:view');
Route::post('expense-categories', [BackOfficeController::class, 'createCategory'])->middleware('perm:finance:expense:create');
Route::get('expenses', [BackOfficeController::class, 'expenses'])->middleware('perm:finance:expense:view');
Route::post('expenses', [BackOfficeController::class, 'createExpense'])->middleware('perm:finance:expense:create');
Route::post('expenses/{id}/review', [BackOfficeController::class, 'reviewExpense'])->middleware('perm:finance:expense:approve');
Route::get('payroll-runs', [BackOfficeController::class, 'runs'])->middleware('perm:finance:payroll:view');
Route::post('payroll-runs', [BackOfficeController::class, 'prepare'])->middleware('perm:finance:payroll:create');
Route::post('payroll-runs/{id}/workflow', [BackOfficeController::class, 'workflow'])->middleware('perm:finance:payroll:approve');

Route::get('payment-gateways', [OnlinePaymentsController::class, 'gateways'])->middleware('perm:finance:payment:pay-online');
Route::post('payments/online', [OnlinePaymentsController::class, 'start'])->middleware('perm:finance:payment:pay-online');
Route::post('payments/webhooks/{gateway}', [OnlinePaymentsController::class, 'webhook'])->middleware('perm:public');

Route::get('receipts/{id}', [FinanceDocumentsController::class, 'receipt'])->middleware('perm:finance:payment:view');
Route::get('finance/reports/{report}', [FinanceDocumentsController::class, 'report'])->middleware('perm:finance:report:view');
