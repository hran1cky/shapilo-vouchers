<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Support\Money;

final readonly class RefundResult
{
    public function __construct(
        public Voucher $voucher,
        public VoucherTransaction $transaction,
        public int $stillRefundableCents,
        public bool $replayed = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'code' => $this->voucher->code,
            'order_number' => $this->transaction->order_number,
            'currency' => config()->string('vouchers.currency'),
            'refunded_amount' => Money::format($this->transaction->amount_cents),
            'new_balance' => Money::format($this->transaction->balance_after_cents),
            'still_refundable_for_order' => Money::format($this->stillRefundableCents),
            'transaction_id' => $this->transaction->id,
            'refunded_at' => $this->transaction->created_at->toIso8601String(),
            'reference' => $this->transaction->reference,
            'idempotent_replay' => $this->replayed,
        ];
    }
}
