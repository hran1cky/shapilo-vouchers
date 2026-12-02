<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

class VoucherBlockedException extends VoucherException
{
    public function __construct(string $message = 'Voucher is blocked.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'voucher_blocked';
    }

    public function status(): int
    {
        return 422;
    }
}
