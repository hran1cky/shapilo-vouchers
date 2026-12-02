<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

class VoucherCodeTakenException extends VoucherException
{
    public function __construct(string $message = 'Voucher code is already used in this shop.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'voucher_code_taken';
    }

    public function status(): int
    {
        return 422;
    }
}
