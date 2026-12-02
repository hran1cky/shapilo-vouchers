<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

final class RefundReferenceConflictException extends VoucherException
{
    public function __construct(string $message = 'This refund reference was already used with a different order or amount.')
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'refund_reference_conflict';
    }

    public function status(): int
    {
        return 409;
    }
}
