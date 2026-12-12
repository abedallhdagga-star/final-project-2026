<?php

use App\Http\Controllers\AccountPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CashClosingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiscountController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\SubscriptionAlertController;
use App\Http\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

// Interface language switch (phase E-3): open to guests and to every
// signed-in account (also during a forced password change), so it sits
// outside the auth group. POST only, CSRF protected, rate limited, no Gate.
Route::post('/locale', [LocaleController::class, 'update'])
    ->middleware('throttle:locale')
    ->name('locale.update');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
});

// auth.session: a session ends when the account's password changes.
// active: a deactivated account is signed out on its next request.
// password.changed: after an admin sets a password, the staff member must
// choose their own before doing anything else.
Route::middleware(['auth', 'auth.session', 'active', 'password.changed'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/account/password', [AccountPasswordController::class, 'edit'])
        ->middleware('can:change-own-password')
        ->name('account.password.edit');

    // Staff accounts (admins only). There is no delete route.
    Route::get('/staff', [StaffController::class, 'index'])
        ->middleware('can:manage-staff')
        ->name('staff.index');

    Route::get('/', [DashboardController::class, 'index'])
        ->middleware('can:view-dashboard')
        ->name('dashboard');

    // Member search and details: read only, every staff member. Deleted
    // members are shown to admins only (view-deleted-members, checked in
    // the controller); the details route binds them so that check can run.
    Route::get('/members', [MemberController::class, 'index'])
        ->middleware('can:view-members')
        ->name('members.index');
    Route::get('/members/{member}', [MemberController::class, 'show'])
        ->middleware('can:view-members')
        ->whereNumber('member')
        ->withTrashed()
        ->name('members.show');

    // Subscriptions ending soon / ended without renewal: read only, every
    // staff member (phase 9A). No action forms on the page.
    Route::get('/subscription-alerts', [SubscriptionAlertController::class, 'index'])
        ->middleware('can:view-subscription-alerts')
        ->name('subscription-alerts.index');

    // Printable receipts: read only, nothing is written when a receipt is
    // shown or printed. Only paid invoices have a payment receipt; deleted
    // members' receipts are for admins only (404 for anyone else, checked in
    // the controller, like the member details page).
    Route::get('/receipts/payments/{payment}', [ReceiptController::class, 'payment'])
        ->middleware('can:view-payment-receipt')
        ->whereNumber('payment')
        ->name('receipts.payment');
    Route::get('/receipts/refunds/{refund}', [ReceiptController::class, 'refund'])
        ->middleware('can:view-refund-receipt')
        ->whereNumber('refund')
        ->name('receipts.refund');

    // Discount catalogue (admins only, phase 11-1). Discounts are not
    // applied to invoices yet.
    Route::get('/discounts', [DiscountController::class, 'index'])
        ->middleware('can:manage-discounts')
        ->name('discounts.index');

    // Financial reports: read only, admins only.
    Route::get('/reports', [ReportController::class, 'index'])
        ->middleware('can:view-reports')
        ->name('reports.index');
    Route::get('/reports/export', [ReportController::class, 'export'])
        ->middleware('can:export-reports')
        ->name('reports.export');

    // Daily cash closing. Staff see their own drawer; admins see every
    // closing. A single closing is shown to its owner and to admins
    // (view-cash-closing, checked in the controller).
    Route::get('/cash-closing', [CashClosingController::class, 'own'])
        ->middleware('can:close-own-cash')
        ->name('cash-closing.own');
    Route::get('/cash-closings', [CashClosingController::class, 'index'])
        ->middleware('can:view-cash-closings')
        ->name('cash-closings.index');
    Route::get('/cash-closings/{closing}', [CashClosingController::class, 'show'])
        ->middleware('can:close-own-cash')
        ->name('cash-closings.show');

    // Every state-changing route needs a permission and is rate limited.
    Route::middleware('throttle:staff-writes')->group(function () {
        Route::put('/account/password', [AccountPasswordController::class, 'update'])
            ->middleware('can:change-own-password')
            ->name('account.password.update');

        Route::post('/staff', [StaffController::class, 'store'])
            ->middleware('can:manage-staff')
            ->name('staff.store');
        Route::put('/staff/{user}', [StaffController::class, 'update'])
            ->middleware('can:manage-staff')
            ->name('staff.update');
        Route::post('/staff/{user}/status', [StaffController::class, 'updateStatus'])
            ->middleware('can:manage-staff')
            ->name('staff.status');
        Route::post('/staff/{user}/password', [StaffController::class, 'resetPassword'])
            ->middleware('can:manage-staff')
            ->name('staff.password');

        Route::post('/members', [MemberController::class, 'store'])
            ->middleware('can:create-member')
            ->name('members.store');
        Route::put('/members/{member}', [MemberController::class, 'update'])
            ->middleware('can:manage-members')
            ->name('members.update');
        Route::post('/members/{member}/status', [MemberController::class, 'updateStatus'])
            ->middleware('can:change-member-status')
            ->name('members.status');
        Route::delete('/members/{member}', [MemberController::class, 'destroy'])
            ->middleware('can:manage-members')
            ->name('members.destroy');

        Route::post('/plans', [PlanController::class, 'store'])
            ->middleware('can:manage-plans')
            ->name('plans.store');
        Route::put('/plans/{plan}', [PlanController::class, 'update'])
            ->middleware('can:manage-plans')
            ->name('plans.update');
        Route::post('/plans/{plan}/status', [PlanController::class, 'updateStatus'])
            ->middleware('can:manage-plans')
            ->name('plans.status');
        Route::delete('/plans/{plan}', [PlanController::class, 'destroy'])
            ->middleware('can:manage-plans')
            ->name('plans.destroy');

        Route::post('/discounts', [DiscountController::class, 'store'])
            ->middleware('can:manage-discounts')
            ->name('discounts.store');
        Route::put('/discounts/{discount}', [DiscountController::class, 'update'])
            ->middleware('can:manage-discounts')
            ->whereNumber('discount')
            ->name('discounts.update');
        Route::post('/discounts/{discount}/status', [DiscountController::class, 'updateStatus'])
            ->middleware('can:manage-discounts')
            ->whereNumber('discount')
            ->name('discounts.status');
        Route::delete('/discounts/{discount}', [DiscountController::class, 'destroy'])
            ->middleware('can:manage-discounts')
            ->whereNumber('discount')
            ->name('discounts.destroy');

        Route::prefix('subscriptions')->name('subscriptions.')->group(function () {
            Route::post('/', [SubscriptionController::class, 'store'])
                ->middleware('can:create-subscription')
                ->name('store');
            Route::post('/{subscription}/renew', [SubscriptionController::class, 'renew'])
                ->middleware('can:renew-subscription')
                ->name('renew');
            Route::post('/{subscription}/freeze', [SubscriptionController::class, 'freeze'])
                ->middleware('can:freeze-subscription')
                ->name('freeze');
            Route::post('/{subscription}/unfreeze', [SubscriptionController::class, 'unfreeze'])
                ->middleware('can:freeze-subscription')
                ->name('unfreeze');
            Route::post('/{subscription}/cancel', [SubscriptionController::class, 'cancel'])
                ->middleware('can:cancel-subscription')
                ->name('cancel');
        });

        Route::post('/payments/{payment}/pay', [PaymentController::class, 'pay'])
            ->middleware('can:record-payment')
            ->name('payments.pay');
        Route::post('/payments/{payment}/cancel', [PaymentController::class, 'cancel'])
            ->middleware('can:cancel-invoice')
            ->name('payments.cancel');
        Route::post('/payments/{payment}/refunds', [RefundController::class, 'store'])
            ->middleware('can:refund-payment')
            ->name('payments.refunds.store');

        // Cash closings are never edited or deleted: there is no such route.
        Route::post('/cash-closing', [CashClosingController::class, 'storeOwn'])
            ->middleware('can:close-own-cash')
            ->name('cash-closing.store');
        Route::post('/cash-closings/users/{user}', [CashClosingController::class, 'storeFor'])
            ->middleware('can:close-cash-for-others')
            ->name('cash-closings.store-for');
        Route::post('/cash-closings/{closing}/approve', [CashClosingController::class, 'approve'])
            ->middleware('can:approve-cash-closing')
            ->name('cash-closings.approve');
        Route::post('/cash-closings/{closing}/adjustments', [CashClosingController::class, 'storeAdjustment'])
            ->middleware('can:approve-cash-closing')
            ->name('cash-closings.adjustments.store');
    });
});
