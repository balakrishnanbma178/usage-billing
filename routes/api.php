<?php

use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\UsageController;
use App\Http\Middleware\AuthenticateMerchant;
use Illuminate\Support\Facades\Route;

Route::middleware(AuthenticateMerchant::class)->group(function () {
    Route::post('/usage', [UsageController::class, 'store'])->middleware('throttle:usage');
    Route::get('/merchants/{merchantId}/dashboard', [DashboardController::class, 'show'])->whereNumber('merchantId');

    Route::get('/plans', [PlanController::class, 'index']);
    Route::post('/plans', [PlanController::class, 'store']);
    Route::put('/plans/{planId}/pricing', [PlanController::class, 'reprice'])->whereNumber('planId');

    Route::get('/customers', [CustomerController::class, 'index']);
    Route::post('/customers', [CustomerController::class, 'store']);
    Route::post('/customers/{customerId}/subscription', [CustomerController::class, 'subscribe'])->whereNumber('customerId');
    Route::put('/customers/{customerId}/subscription', [CustomerController::class, 'changePlan'])->whereNumber('customerId');
    Route::get('/customers/{customerId}/invoices', [InvoiceController::class, 'index'])->whereNumber('customerId');
});
