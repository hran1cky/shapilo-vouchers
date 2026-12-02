<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RedemptionResult;
use App\Enums\TransactionType;
use App\Exceptions\Voucher\OrderAlreadyRedeemedException;
use App\Models\Shop;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;

final class RedeemVoucherAction
{
    public function execute(Shop $shop, string $code, string $orderNumber, int $orderAmountCents): RedemptionResult
    {
        return DB::transaction(function () use ($shop, $code, $orderNumber, $orderAmountCents) {
            // SELECT ... FOR UPDATE: súbežné uplatnenia tej istej poukážky sa zoradia za sebou,
            // takže dve pokladne nemôžu minúť ten istý zostatok dvakrát.
            $voucher = Voucher::findForShopOrFail($shop, $code, lock: true);

            // Idempotencia: pokladňa po timeoute pošle tú istú požiadavku znova.
            // Rovnaká objednávka + rovnaká suma = vrátime pôvodný výsledok, nič nestrhneme.
            $existing = $voucher->transactions()
                ->where('type', TransactionType::Redeem)
                ->where('order_number', $orderNumber)
                ->first();

            if ($existing !== null) {
                if ($existing->order_amount_cents === $orderAmountCents) {
                    return new RedemptionResult($voucher, $existing, replayed: true);
                }

                throw new OrderAlreadyRedeemedException;
            }

            $voucher->assertRedeemable();

            $deducted = min($voucher->balance_cents, $orderAmountCents);
            $voucher->balance_cents -= $deducted;
            $voucher->save();

            $transaction = $voucher->transactions()->create([
                'shop_id' => $shop->id,
                'type' => TransactionType::Redeem,
                'amount_cents' => $deducted,
                'balance_after_cents' => $voucher->balance_cents,
                'order_number' => $orderNumber,
                'order_amount_cents' => $orderAmountCents,
            ]);

            return new RedemptionResult($voucher, $transaction);
        });
    }
}
