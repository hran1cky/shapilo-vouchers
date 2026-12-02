<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

class VoucherExpiredException extends VoucherException
{
    public function __construct(string $message = 'Voucher has expired.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'voucher_expired';
    }

    public function status(): int
    {
        return 422;
    }
}
