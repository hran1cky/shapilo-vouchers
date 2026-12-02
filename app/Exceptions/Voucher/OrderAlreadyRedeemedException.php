<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

class OrderAlreadyRedeemedException extends VoucherException
{
    public function __construct(string $message = 'This voucher was already redeemed on this order with a different amount.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'order_already_redeemed';
    }

    public function status(): int
    {
        return 409;
    }
}
