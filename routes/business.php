<?php

use App\Modules\Access\UI\Http\Controllers\AccessManagementController;
use App\Modules\Accounting\UI\Http\Controllers\AccountingController;
use App\Modules\Accounting\UI\Http\Controllers\MonthlyAccountingController;
use App\Modules\Accounting\UI\Http\Controllers\OperationalAccountingController;
use App\Modules\Partners\UI\Http\Controllers\SupplierController;
use App\Modules\Projects\UI\Http\Controllers\ProjectController;
use App\Modules\Sales\UI\Http\Controllers\CustomerController;
use App\Modules\Sales\UI\Http\Controllers\SalesController;
use App\Modules\Purchasing\UI\Http\Controllers\PurchaseController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active'])->group(function (): void {
    Route::prefix('access')->name('access.')->group(function (): void {
        Route::get('/', [AccessManagementController::class, 'index'])->name('index');
        Route::post('/users', [AccessManagementController::class, 'storeUser'])->name('users.store');
        Route::put('/users/{userId}', [AccessManagementController::class, 'updateUser'])->whereNumber('userId')->name('users.update');
        Route::post('/roles', [AccessManagementController::class, 'storeRole'])->name('roles.store');
        Route::put('/roles/{roleId}', [AccessManagementController::class, 'updateRole'])->whereNumber('roleId')->name('roles.update');
        Route::delete('/users/{userId}', [AccessManagementController::class, 'archiveUser'])->whereNumber('userId')->name('users.archive');
        Route::put('/employees/{employeeId}', [AccessManagementController::class, 'updateEmployee'])->whereNumber('employeeId')->name('employees.update');
        Route::delete('/employees/{employeeId}', [AccessManagementController::class, 'archiveEmployee'])->whereNumber('employeeId')->name('employees.archive');
        Route::post('/employees', [AccessManagementController::class, 'storeEmployee'])->name('employees.store');
        Route::patch('/employees/{employeeId}/active', [AccessManagementController::class, 'toggleEmployee'])->whereNumber('employeeId')->name('employees.active');
    });

    Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
    Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
    Route::patch('/suppliers/{supplierId}/active', [SupplierController::class, 'active'])->whereNumber('supplierId')->name('suppliers.active');

    Route::prefix('purchases')->name('purchases.')->group(function (): void {
        Route::get('/', [PurchaseController::class, 'index'])->name('index');
        Route::get('/create', [PurchaseController::class, 'create'])->name('create');
        Route::post('/', [PurchaseController::class, 'store'])->name('store');
        Route::post('/{purchaseId}/payments', [PurchaseController::class, 'payment'])->whereNumber('purchaseId')->name('payments.store');
    });

    Route::prefix('sales')->name('sales.')->group(function (): void {
        Route::get('/', [SalesController::class, 'index'])->name('index');
        Route::get('/create', [SalesController::class, 'create'])->name('create');
        Route::post('/', [SalesController::class, 'store'])->name('store');
        Route::post('/{saleId}/payments', [SalesController::class, 'payment'])->whereNumber('saleId')->name('payments.store');
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::put('/customers/{customerId}', [CustomerController::class, 'update'])->whereNumber('customerId')->name('customers.update');
        Route::patch('/customers/{customerId}/active', [CustomerController::class, 'active'])->whereNumber('customerId')->name('customers.active');
    });

    Route::prefix('projects')->name('projects.')->group(function (): void {
        Route::get('/', [ProjectController::class, 'index'])->name('index');
        Route::get('/create', [ProjectController::class, 'create'])->name('create');
        Route::post('/', [ProjectController::class, 'store'])->name('store');
        Route::post('/validities', [ProjectController::class, 'validity'])->name('validities.store');
        Route::patch('/validities/{validityId}', [ProjectController::class, 'validity'])->whereNumber('validityId')->name('validities.update');
        Route::get('/quotes/{quoteId}', [ProjectController::class, 'show'])->whereNumber('quoteId')->name('show');
        Route::get('/quotes/{quoteId}/print', [ProjectController::class, 'printQuote'])->whereNumber('quoteId')->name('quotes.print');
        Route::post('/quotes/{quoteId}/sell', [ProjectController::class, 'sell'])->whereNumber('quoteId')->name('sell');
        Route::post('/{projectId}/payments', [ProjectController::class, 'pay'])->whereNumber('projectId')->name('payments.store');
        Route::patch('/{projectId}/materials', [ProjectController::class, 'material'])->whereNumber('projectId')->name('materials.update');
        Route::post('/{projectId}/orders/{kind}', [ProjectController::class, 'order'])->whereNumber('projectId')->whereIn('kind', ['fabrication', 'delivery'])->name('orders.store');
        Route::patch('/{projectId}/orders/{orderId}', [ProjectController::class, 'orderStatus'])->whereNumber(['projectId', 'orderId'])->name('orders.update');
        Route::post('/{projectId}/orders/{orderId}/materials', [ProjectController::class, 'issue'])->whereNumber(['projectId', 'orderId'])->name('orders.materials');
        Route::post('/{projectId}/fiscal', [ProjectController::class, 'fiscal'])->whereNumber('projectId')->name('fiscal.store');
        Route::get('/orders/{orderId}/print', [ProjectController::class, 'printOrder'])->whereNumber('orderId')->name('orders.print');
        Route::get('/payments/{paymentId}/print', [ProjectController::class, 'printLegacyReceipt'])->whereNumber('paymentId')->name('payments.legacy-print');
        Route::get('/receipts/{paymentId}/print', [ProjectController::class, 'printReceipt'])->whereNumber('paymentId')->name('payments.print');
    });

    Route::prefix('accounting')->name('accounting.')->group(function (): void {
        Route::get('/', [AccountingController::class, 'index'])->name('index');
        Route::post('/accounts', [AccountingController::class, 'account'])->name('accounts.store');
        Route::put('/accounts/{accountId}', [AccountingController::class, 'updateAccount'])->whereNumber('accountId')->name('accounts.update');
        Route::patch('/accounts/{accountId}/active', [AccountingController::class, 'toggleAccount'])->whereNumber('accountId')->name('accounts.active');
        Route::post('/periods', [AccountingController::class, 'period'])->name('periods.store');
        Route::patch('/periods/{periodId}/close', [AccountingController::class, 'closePeriod'])->whereNumber('periodId')->name('periods.close');
        Route::post('/journal', [AccountingController::class, 'journal'])->name('journal.store');
        Route::post('/journal/{entryId}/reverse', [AccountingController::class, 'reverseJournal'])->whereNumber('entryId')->name('journal.reverse');
        Route::get('/monthly-close', [MonthlyAccountingController::class, 'index'])->name('monthly-close.index');
        Route::get('/treasury', [OperationalAccountingController::class, 'treasury'])->name('treasury.index');
        Route::post('/treasury', [OperationalAccountingController::class, 'storeTreasury'])->name('treasury.store');
        Route::put('/treasury/{treasuryId}', [OperationalAccountingController::class, 'updateTreasury'])->whereNumber('treasuryId')->name('treasury.update');
        Route::patch('/treasury/{treasuryId}/active', [OperationalAccountingController::class, 'toggleTreasury'])->whereNumber('treasuryId')->name('treasury.active');
        Route::get('/expenses', [OperationalAccountingController::class, 'expenses'])->name('expenses.index');
        Route::post('/expenses', [OperationalAccountingController::class, 'storeExpense'])->name('expenses.store');
        Route::post('/expenses/{expenseId}/payments', [OperationalAccountingController::class, 'payExpense'])->whereNumber('expenseId')->name('expenses.payments.store');
        Route::get('/loans', [OperationalAccountingController::class, 'loans'])->name('loans.index');
        Route::post('/loans', [OperationalAccountingController::class, 'storeLoan'])->name('loans.store');
        Route::post('/loans/{loanId}/payments', [OperationalAccountingController::class, 'payLoan'])->whereNumber('loanId')->name('loans.payments.store');
    });
});
