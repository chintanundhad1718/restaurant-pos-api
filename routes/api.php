<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Backoffice\BackofficeController;
use App\Http\Controllers\Backoffice\CashShiftController;
use App\Http\Controllers\Backoffice\CustomerController;
use App\Http\Controllers\Backoffice\InventoryController;
use App\Http\Controllers\Backoffice\ReportController;
use App\Http\Controllers\Backoffice\StaffController;
use App\Http\Controllers\Catalog\BranchController;
use App\Http\Controllers\Catalog\CatalogController;
use App\Http\Controllers\Catalog\DiningTableController;
use App\Http\Controllers\Catalog\MenuCategoryController;
use App\Http\Controllers\Catalog\MenuItemController;
use App\Http\Controllers\Catalog\PrinterController;
use App\Http\Controllers\Catalog\SettingsController;
use App\Http\Controllers\Catalog\TaxClassController;
use App\Http\Controllers\Orders\KotController;
use App\Http\Controllers\Orders\NotificationController;
use App\Http\Controllers\Orders\OrderController;
use App\Http\Controllers\Orders\PaymentController;
use App\Http\Controllers\Orders\PosController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\SampleDataController;
use Illuminate\Support\Facades\Route;

/*
| The frontend first calls GET /sanctum/csrf-cookie, then sends the XSRF-TOKEN
| cookie back as the X-XSRF-TOKEN header on every POST, PUT, PATCH and DELETE.
|
| Records are addressed by their public id (the id the frontend uses). PUT on a
| record URL creates it when it does not exist yet.
*/

Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
// Forgotten password: the email link opens the frontend page /reset-password.
Route::post('/auth/forgot-password', [PasswordController::class, 'forgot'])->middleware('throttle:5,1')->name('auth.forgot-password');
Route::post('/auth/reset-password', [PasswordController::class, 'reset'])->middleware('throttle:10,1')->name('auth.reset-password');

Route::middleware(['auth:sanctum', 'active.staff'])->group(function () {
    Route::post('/auth/pin', [AuthController::class, 'pin'])->name('auth.pin');
    Route::get('/auth/staff', [AuthController::class, 'staff'])->name('auth.staff');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('/me', [AuthController::class, 'me'])->name('me');
    Route::put('/me/password', [PasswordController::class, 'changeOwn'])->name('me.password');
    // Owner only, and only where config pos.allow_sample_reset is on (checked in the controller).
    Route::post('/sample-data/reset', [SampleDataController::class, 'reset'])->name('sample-data.reset');

    // Everything the app loads at start. Any logged in staff member.
    Route::get('/catalog', [CatalogController::class, 'show'])->name('catalog');

    Route::middleware('permission:settings.edit')->group(function () {
        Route::put('/settings/{group}', [SettingsController::class, 'update'])->whereIn('group', ['restaurant', 'billing', 'receipt']);
        Route::put('/tax-classes/{id}', [TaxClassController::class, 'upsert']);
        Route::delete('/tax-classes/{id}', [TaxClassController::class, 'destroy']);
        Route::put('/branches/{id}', [BranchController::class, 'upsert']);
        Route::delete('/branches/{id}', [BranchController::class, 'destroy']);
        Route::put('/branches/{branch}/printers/{id}', [PrinterController::class, 'upsert']);
        Route::delete('/branches/{branch}/printers/{id}', [PrinterController::class, 'destroy']);
        Route::put('/branches/{branch}/tables/{id}', [DiningTableController::class, 'upsert']);
        Route::delete('/branches/{branch}/tables/{id}', [DiningTableController::class, 'destroy']);
        Route::patch('/branches/{branch}/tables/{id}/position', [DiningTableController::class, 'position']);
    });

    Route::middleware('permission:menu.edit')->group(function () {
        Route::put('/menu/category-order', [MenuCategoryController::class, 'order']);
        Route::put('/menu/categories/{id}', [MenuCategoryController::class, 'upsert']);
        Route::delete('/menu/categories/{id}', [MenuCategoryController::class, 'destroy']);
        Route::post('/menu/items/bulk', [MenuItemController::class, 'bulk']);
        Route::put('/menu/items/{id}', [MenuItemController::class, 'upsert']);
        Route::delete('/menu/items/{id}', [MenuItemController::class, 'destroy']);
    });

    // Reservations are taken at the counter.
    Route::middleware('permission:pos.billing')->group(function () {
        Route::put('/branches/{branch}/tables/{id}/reservation', [DiningTableController::class, 'reserve']);
        Route::delete('/branches/{branch}/tables/{id}/reservation', [DiningTableController::class, 'unreserve']);
    });

    // Orders, KOTs and payments of the branch. Any logged in staff member may read them.
    Route::get('/pos', [PosController::class, 'show'])->name('pos');
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'read']);

    Route::middleware('permission:pos.billing')->group(function () {
        Route::put('/orders/{id}', [OrderController::class, 'save']);
        Route::delete('/orders/{id}', [OrderController::class, 'destroy']);
        Route::post('/orders/{id}/kots', [OrderController::class, 'sendKot']);
        Route::post('/orders/{id}/merge', [OrderController::class, 'merge']);
        Route::post('/orders/{id}/complete', [OrderController::class, 'complete']);
        Route::post('/orders/{id}/payments', [PaymentController::class, 'store']);
    });
    Route::post('/orders/{id}/cancel', [OrderController::class, 'cancel'])->middleware('permission:pos.cancel');
    Route::post('/payments/{id}/refund', [PaymentController::class, 'refund'])->middleware('permission:pos.refund');
    Route::patch('/kots/{id}', [KotController::class, 'update'])->middleware('permission:kitchen.view');

    // Back office. The snapshot only holds the parts the staff member may see.
    Route::get('/backoffice', [BackofficeController::class, 'show'])->name('backoffice');

    Route::middleware('permission:inventory.edit')->prefix('inventory')->group(function () {
        Route::put('/ingredients/{id}', [InventoryController::class, 'saveIngredient']);
        Route::delete('/ingredients/{id}', [InventoryController::class, 'deleteIngredient']);
        Route::post('/ingredients/{id}/adjust', [InventoryController::class, 'adjust']);
        Route::put('/suppliers/{id}', [InventoryController::class, 'saveSupplier']);
        Route::delete('/suppliers/{id}', [InventoryController::class, 'deleteSupplier']);
        Route::post('/purchases', [InventoryController::class, 'purchase']);
    });

    Route::middleware('permission:pos.billing')->group(function () {
        Route::put('/customers/{id}', [CustomerController::class, 'save']);
        Route::delete('/customers/{id}', [CustomerController::class, 'destroy']);
        Route::post('/cash-shifts/start', [CashShiftController::class, 'start']);
        Route::post('/cash-shifts/end', [CashShiftController::class, 'end']);
    });
    // Points are worth money (1 point = 1 rupee), so they need the discount permission.
    Route::post('/customers/{id}/points', [CustomerController::class, 'points'])->middleware('permission:pos.discount');

    Route::middleware('permission:staff.manage')->group(function () {
        Route::put('/employees/{id}', [StaffController::class, 'save']);
        // Owner: anyone else. Others with staff.manage: anyone else except owners (checked in the controller).
        Route::put('/employees/{id}/password', [PasswordController::class, 'changeEmployee']);
        Route::post('/employees/{id}/clock-in', [StaffController::class, 'clockIn']);
        Route::post('/employees/{id}/clock-out', [StaffController::class, 'clockOut']);
        Route::put('/roles/{role}/permissions/{permission}', [StaffController::class, 'permission']);
    });

    Route::get('/reports', [ReportController::class, 'index'])->middleware('permission:reports.view');
    // Hourly totals of yesterday for the dashboard, which every staff member can open.
    Route::get('/reports/yesterday', [ReportController::class, 'yesterday']);
});
