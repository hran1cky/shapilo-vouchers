<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Rules\MoneyAmount;
use App\Support\Money;

final class RefundVoucherRequest extends ShopApiRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:64'],
            'order_number' => $this->orderNumberRules(),
            'amount' => ['nullable', new MoneyAmount(config()->integer('vouchers.max_order_amount_cents'))],
            'note' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:64', 'regex:/^[\w\-\/.#:]+$/u'],
        ];
    }

    public function amountCents(): ?int
    {
        return $this->filled('amount') ? Money::toCents($this->input('amount')) : null;
    }
}
