<?php

declare(strict_types=1);

namespace App\Enums;

enum TransactionType: string
{
    case Issue = 'issue';
    case Redeem = 'redeem';
    case Refund = 'refund';
}
