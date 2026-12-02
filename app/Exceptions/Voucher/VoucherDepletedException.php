<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

class VoucherDepletedException extends VoucherException
{
    public function __construct(string $message = 'Voucher has no remaining balance.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'voucher_depleted';
    }

    public function status(): int
    {
        return 422;
    }
}
