<?php

declare(strict_types=1);

namespace App\Exceptions\Voucher;

use RuntimeException;

/**
 * Doménová chyba s pevným strojovo čitateľným kódom. Pokladňa sa má rozhodovať
 * podľa `error_code`, nie podľa textu správy.
 */
abstract class VoucherException extends RuntimeException
{
    abstract public function errorCode(): string;

    public function status(): int
    {
        return 422;
    }
}
