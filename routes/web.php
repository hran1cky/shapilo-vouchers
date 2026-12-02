<?php

declare(strict_types=1);

use App\Http\Controllers\Web\VoucherLookupController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response('Shapilo Vouchers – formulár: /{obchod}/poukazka', 200, ['Content-Type' => 'text/plain; charset=utf-8']));

Route::get('/{shop:slug}/poukazka', [VoucherLookupController::class, 'show'])->name('voucher.lookup');
Route::post('/{shop:slug}/poukazka', [VoucherLookupController::class, 'lookup'])
    ->middleware('throttle:voucher-lookup')
    ->name('voucher.lookup.submit');
