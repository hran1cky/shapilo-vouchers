<?php

declare(strict_types=1);

use App\Http\Controllers\Api\MerchantVoucherController;
use App\Http\Controllers\Api\PosVoucherController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->middleware(['auth.shop', 'throttle:shop-api'])
    ->group(function () {
        Route::controller(MerchantVoucherController::class)
            ->prefix('merchant/vouchers')
            ->group(function () {
                Route::get('/', 'index');
                Route::post('/', 'store');
                Route::get('{code}', 'show');
                Route::post('{code}/block', 'block');
                Route::post('{code}/unblock', 'unblock');
            });

        Route::controller(PosVoucherController::class)
            ->prefix('pos/vouchers')
            ->group(function () {
                Route::post('redeem', 'redeem');
                Route::post('refund', 'refund');
            });
    });
