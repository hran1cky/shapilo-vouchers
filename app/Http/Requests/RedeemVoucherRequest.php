<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Rules\MoneyAmount;
use App\Support\Money;

final class RedeemVoucherRequest extends ShopApiRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:64'],
            'order_number' => $this->orderNumberRules(),
            'amount' => ['required', new MoneyAmount(config()->integer('vouchers.max_order_amount_cents'))],
        ];
    }

    public function amountCents(): int
    {
        return Money::toCents($this->input('amount'));
    }
}
