<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\Voucher;
use App\Models\VoucherTransaction;
use App\Support\Money;

final readonly class RedemptionResult
{
    public function __construct(
        public Voucher $voucher,
        public VoucherTransaction $transaction,
        public bool $replayed = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $requested = $this->transaction->order_amount_cents ?? $this->transaction->amount_cents;
        $deducted = $this->transaction->amount_cents;

        return [
            'code' => $this->voucher->code,
            'order_number' => $this->transaction->order_number,
            'currency' => config()->string('vouchers.currency'),
            'requested_amount' => Money::format($requested),
            'deducted_amount' => Money::format($deducted),
            'remaining_balance' => Money::format($this->transaction->balance_after_cents),
            'remaining_to_pay' => Money::format($requested - $deducted),
            'transaction_id' => $this->transaction->id,
            'redeemed_at' => $this->transaction->created_at->toIso8601String(),
            'idempotent_replay' => $this->replayed,
        ];
    }
}
