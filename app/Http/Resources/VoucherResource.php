<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Voucher;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Voucher */
final class VoucherResource extends JsonResource
{
    public static $wrap = 'data';

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'status' => $this->status->value,
            'state' => $this->state()->value,
            'is_usable' => $this->isUsable(),
            'currency' => config()->string('vouchers.currency'),
            'initial_amount' => Money::format($this->initial_amount_cents),
            'balance' => Money::format($this->balance_cents),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'blocked_at' => $this->blocked_at?->toIso8601String(),
            'blocked_reason' => $this->blocked_reason,
            'created_at' => $this->created_at->toIso8601String(),
            'transactions' => VoucherTransactionResource::collection($this->whenLoaded('transactions')),
        ];
    }
}
