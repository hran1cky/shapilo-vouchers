<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\VoucherStatus;
use App\Models\Shop;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;

final class BlockVoucherAction
{
    /** Idempotentné: opakované blokovanie nič nemení a nevracia chybu. */
    public function execute(Shop $shop, string $code, ?string $reason = null): Voucher
    {
        return DB::transaction(function () use ($shop, $code, $reason) {
            $voucher = Voucher::findForShopOrFail($shop, $code, lock: true);

            if (! $voucher->isBlocked()) {
                $voucher->update([
                    'status' => VoucherStatus::Blocked,
                    'blocked_at' => now(),
                    'blocked_reason' => $reason,
                ]);
            }

            return $voucher;
        });
    }
}
