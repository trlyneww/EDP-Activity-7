<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PersonnelController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuickEntryController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TelegramController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/quick-entry', [QuickEntryController::class, 'index'])->name('orders.quick-entry');
    Route::post('/orders/quick-entry', [QuickEntryController::class, 'store'])->name('orders.quick-entry.store');
    Route::post('/orders/check-duplicates', [OrderController::class, 'checkDuplicates'])->name('orders.check-duplicates');
    Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
    Route::put('/orders/{order}', [OrderController::class, 'update'])->name('orders.update');
    Route::patch('/orders/{order}/status', [OrderController::class, 'updateStatus'])->name('orders.status');
    Route::patch('/orders/{order}/fulfillment', [OrderController::class, 'updateFulfillment'])->name('orders.fulfillment');
    Route::post('/orders/{order}/close-partial', [OrderController::class, 'closePartial'])->name('orders.closePartial');
    Route::delete('/orders/{order}', [OrderController::class, 'destroy'])->name('orders.destroy');

    Route::post('/deliveries', [DeliveryController::class, 'store'])->name('deliveries.store');
    Route::put('/deliveries/{delivery}/sourcing', [DeliveryController::class, 'updateSourcing'])->name('deliveries.sourcing');
    Route::post('/deliveries/{delivery}/complete', [DeliveryController::class, 'complete'])->name('deliveries.complete');
    Route::delete('/deliveries/{delivery}', [DeliveryController::class, 'destroy'])->name('deliveries.destroy');

    Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
    Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
    Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])->name('suppliers.show');
    Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
    Route::patch('/suppliers/{supplier}/status', [SupplierController::class, 'updateStatus'])->name('suppliers.status');
    Route::put('/suppliers/{supplier}/pricelist', [SupplierController::class, 'updatePricelist'])->name('suppliers.pricelist');
    Route::post('/suppliers/{supplier}/catalog-items', [SupplierController::class, 'storeCatalogItem'])->name('suppliers.catalog.store');
    Route::delete('/suppliers/{supplier}/catalog-items/{catalogItem}', [SupplierController::class, 'destroyCatalogItem'])->name('suppliers.catalog.destroy');
    Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])->name('suppliers.destroy');

    Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
    Route::post('/inventory', [InventoryController::class, 'store'])->name('inventory.store');
    Route::get('/inventory/restocks/recent-check', [InventoryController::class, 'checkRecentRestocks'])->name('inventory.restocks.recent-check');
    Route::post('/inventory/restocks/bulk', [InventoryController::class, 'bulkRestock'])->name('inventory.restocks.bulk');
    Route::delete('/inventory/restocks/{restock}', [InventoryController::class, 'destroyRestock'])->name('inventory.restocks.destroy');
    Route::post('/inventory/losses/bulk', [InventoryController::class, 'bulkLoss'])->name('inventory.losses.bulk');
    Route::delete('/inventory/losses/{plantLoss}', [InventoryController::class, 'destroyLoss'])->name('inventory.losses.destroy');
    Route::put('/inventory/{plant}', [InventoryController::class, 'update'])->name('inventory.update');
    Route::post('/inventory/{plant}/restock', [InventoryController::class, 'restock'])->name('inventory.restock');
    Route::post('/inventory/{plant}/loss', [InventoryController::class, 'recordLoss'])->name('inventory.loss');
    Route::delete('/inventory/{plant}', [InventoryController::class, 'destroy'])->name('inventory.destroy');
    Route::post('/inventory/classifications', [InventoryController::class, 'storeClassification'])->name('inventory.classifications.store');

    Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
    Route::get('/customers/export/csv', [CustomerController::class, 'exportCsv'])->name('customers.export');
    Route::post('/customers/check-duplicates', [CustomerController::class, 'checkDuplicates'])->name('customers.check-duplicates');
    Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
    Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
    Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->name('customers.destroy');

    Route::get('/personnel', [PersonnelController::class, 'index'])->name('personnel.index');
    Route::post('/personnel', [PersonnelController::class, 'store'])->name('personnel.store');
    Route::post('/personnel/payouts', [PersonnelController::class, 'storePayout'])->name('personnel.payouts.store');
    Route::put('/personnel/payouts/{payout}', [PersonnelController::class, 'updatePayout'])->name('personnel.payouts.update');
    Route::delete('/personnel/payouts/{payout}', [PersonnelController::class, 'destroyPayout'])->name('personnel.payouts.destroy');
    Route::get('/personnel/{personnel}', [PersonnelController::class, 'show'])->name('personnel.show');
    Route::get('/personnel/{personnel}/export/csv', [PersonnelController::class, 'exportCsv'])->name('personnel.export');
    Route::put('/personnel/{personnel}', [PersonnelController::class, 'update'])->name('personnel.update');
    Route::patch('/personnel/{personnel}/status', [PersonnelController::class, 'updateStatus'])->name('personnel.status');
    Route::patch('/personnel/{personnel}/rate', [PersonnelController::class, 'updateRate'])->name('personnel.updateRate');
    Route::delete('/personnel/{personnel}', [PersonnelController::class, 'destroy'])->name('personnel.destroy');

    Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
    Route::get('/expenses/export/csv', [ExpenseController::class, 'exportCsv'])->name('expenses.export');
    Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
    Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->name('expenses.update');
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');
    Route::post('/expenses/categories', [ExpenseController::class, 'storeCategory'])->name('expenses.categories.store');

    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::post('/reports/export', [ReportController::class, 'generate'])->name('reports.export');
    Route::get('/reports/exports/{export}/download', [ReportController::class, 'downloadExport'])->name('reports.download');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

    Route::get('/telegram', [TelegramController::class, 'index'])->name('telegram.index');
    Route::put('/telegram/settings', [TelegramController::class, 'updateSettings'])->name('telegram.settings.update');
    Route::post('/telegram/detect-groups', [TelegramController::class, 'detectGroups'])->name('telegram.detect');
    Route::put('/telegram/routes', [TelegramController::class, 'updateRoutes'])->name('telegram.routes.update');
    Route::post('/telegram/routes/{routeKey}/test', [TelegramController::class, 'testRoute'])->name('telegram.routes.test');
    Route::post('/telegram/test-latest-order', [TelegramController::class, 'testLatestOrder'])->name('telegram.test-latest');

    Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('/backups', [BackupController::class, 'store'])->name('backups.store');
    Route::post('/backups/upload-restore', [BackupController::class, 'uploadRestore'])->name('backups.upload-restore');
    Route::get('/backups/{snapshot}/download/{format}', [BackupController::class, 'download'])
        ->where('format', 'sqlite|json|manifest')
        ->name('backups.download');
    Route::post('/backups/{snapshot}/restore', [BackupController::class, 'restore'])->name('backups.restore');
});
