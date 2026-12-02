<?php

declare(strict_types=1);

namespace App\Enums;

/** Uložený stav – mení ho iba obchodník. */
enum VoucherStatus: string
{
    case Active = 'active';
    case Blocked = 'blocked';
}
