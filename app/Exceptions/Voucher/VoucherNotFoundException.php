<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

class VoucherNotFoundException extends VoucherException
{
    public function __construct(string $message = 'Voucher not found.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'voucher_not_found';
    }

    public function status(): int
    {
        return 404;
    }
}
