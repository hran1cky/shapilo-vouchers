<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RefundResult;
use App\Enums\TransactionType;
use App\Exceptions\Voucher\InvalidRefundException;
use App\Exceptions\Voucher\RefundReferenceConflictException;
use App\Models\Shop;
use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use LogicException;

final class RefundVoucherAction
{
    /**
     * @param  int|null  $amountCents  null = vrátiť všetko, čo z objednávky ešte nebolo vrátené
     * @param  string|null  $reference  idempotentný kľúč pokladne; rovnaký kľúč = vráti pôvodný výsledok
     */
    public function execute(
        Shop $shop,
        string $code,
        string $orderNumber,
        ?int $amountCents = null,
        ?string $note = null,
        ?string $reference = null,
    ): RefundResult {
        return DB::transaction(function () use ($shop, $code, $orderNumber, $amountCents, $note, $reference) {
            $voucher = Voucher::findForShopOrFail($shop, $code, lock: true);

            // Referencia sa vyhodnocuje prvá: retry s rovnakým kľúčom, ale inou objednávkou je konflikt (409),
            // aj keď tá objednávka poukážku nikdy nepoužila.
            if ($reference !== null) {
                $existing = $voucher->transactions()
                    ->where('type', TransactionType::Refund)
                    ->where('reference', $reference)
                    ->first();

                if ($existing !== null) {
                    $sameRequest = $existing->order_number === $orderNumber
                        && ($amountCents === null || $amountCents === $existing->amount_cents);

                    return $sameRequest
                        ? new RefundResult($voucher, $existing, $this->refundableCents($voucher, $orderNumber), replayed: true)
                        : throw new RefundReferenceConflictException;
                }
            }

            $refundable = $this->refundableCents($voucher, $orderNumber);

            if ($refundable <= 0) {
                throw InvalidRefundException::alreadyRefunded();
            }

            $amountCents ??= $refundable;

            if ($amountCents > $refundable) {
                throw InvalidRefundException::exceedsRedeemed(Money::format($refundable));
            }

            $newBalance = $voucher->balance_cents + $amountCents;

            // Z pravidiel vyššie to nemôže nastať. Ak by áno, radšej hlasná chyba (rollback),
            // než potichu orezaný zostatok, ktorý by nesedel s ledgerom.
            if ($newBalance > $voucher->initial_amount_cents) {
                throw new LogicException("Refund would exceed initial amount of voucher {$voucher->id}.");
            }

            $voucher->balance_cents = $newBalance;
            $voucher->save();

            // Vrátenie je povolené aj na zablokovanú/expirovanú poukážku: zrušenie objednávky je fakt,
            // ktorý musí byť v účtovníctve zaznamenaný, inak by peniaze zákazníka „zmizli".
            $transaction = $voucher->transactions()->create([
                'shop_id' => $shop->id,
                'type' => TransactionType::Refund,
                'amount_cents' => $amountCents,
                'balance_after_cents' => $newBalance,
                'order_number' => $orderNumber,
                'reference' => $reference,
                'note' => $note,
            ]);

            return new RefundResult($voucher, $transaction, $refundable - $amountCents);
        });
    }

    /** Σ redeem − Σ refund pre objednávku. Zámok na poukážke zaručuje konzistentný súčet. */
    private function refundableCents(Voucher $voucher, string $orderNumber): int
    {
        $totals = $voucher->transactions()
            ->reorder()
            ->where('order_number', $orderNumber)
            ->selectRaw('type, SUM(amount_cents) AS total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $redeemed = $this->toInt($totals[TransactionType::Redeem->value] ?? 0);
        $refunded = $this->toInt($totals[TransactionType::Refund->value] ?? 0);

        if ($redeemed === 0) {
            throw InvalidRefundException::orderNotRedeemed();
        }

        // „Všetko už vrátené" kontroluje volajúci až po vyhodnotení referencie,
        // aby retry s rovnakým kľúčom dostal pôvodný výsledok, nie chybu.
        return $redeemed - $refunded;
    }

    /** PostgreSQL SUM(bigint) vracia numeric → PDO string. */
    private function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : throw new LogicException('Unexpected aggregate value.');
    }
}
