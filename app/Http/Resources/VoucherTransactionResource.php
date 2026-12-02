<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\VoucherTransaction;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VoucherTransaction */
final class VoucherTransactionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'amount' => Money::format($this->amount_cents),
            'balance_after' => Money::format($this->balance_after_cents),
            'order_number' => $this->order_number,
            'order_amount' => $this->order_amount_cents !== null ? Money::format($this->order_amount_cents) : null,
            'reference' => $this->reference,
            'note' => $this->note,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
