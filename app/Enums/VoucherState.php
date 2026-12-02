<?php

declare(strict_types=1);

namespace App\Enums;

/** Vypočítaný stav pre zobrazenie – kombinuje status, platnosť a zostatok. */
enum VoucherState: string
{
    case Active = 'active';
    case Depleted = 'depleted';
    case Expired = 'expired';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktívna',
            self::Depleted => 'Vyčerpaná',
            self::Expired => 'Expirovaná',
            self::Blocked => 'Zablokovaná',
        };
    }
}
