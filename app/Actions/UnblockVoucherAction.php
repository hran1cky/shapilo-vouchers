<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\VoucherStatus;
use App\Models\Shop;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;

final class UnblockVoucherAction
{
    /**
     * Idempotentné: odblokovanie aktívnej poukážky nič nemení. Expiráciu ani zostatok neobnovuje –
     * vyčerpaná/expirovaná poukážka zostane nepoužiteľná, len už nie je „zablokovaná".
     */
    public function execute(Shop $shop, string $code): Voucher
    {
        return DB::transaction(function () use ($shop, $code) {
            $voucher = Voucher::findForShopOrFail($shop, $code, lock: true);

            if ($voucher->isBlocked()) {
                $voucher->update([
                    'status' => VoucherStatus::Active,
                    'blocked_at' => null,
                    'blocked_reason' => null,
                ]);
            }

            return $voucher;
        });
    }
}
