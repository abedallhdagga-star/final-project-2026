<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

Route::resource('members', MemberController::class)->only(['index', 'store']);

Route::prefix('subscriptions')->name('subscriptions.')->group(function () {
    Route::post('/', [SubscriptionController::class, 'store'])->name('store');
    Route::post('/{subscription}/renew', [SubscriptionController::class, 'renew'])->name('renew');
    Route::post('/{subscription}/freeze', [SubscriptionController::class, 'freeze'])->name('freeze');
    Route::post('/{subscription}/unfreeze', [SubscriptionController::class, 'unfreeze'])->name('unfreeze');
});

Route::post('/payments/{payment}/pay', [PaymentController::class, 'pay'])->name('payments.pay');