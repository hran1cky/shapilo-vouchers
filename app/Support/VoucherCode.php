<?php

declare(strict_types=1);

namespace App\Support;

final class VoucherCode
{
    // Bez 0/O a 1/I/L – kód sa prepisuje z vytlačenej kartičky.
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    // 8–32 znakov: krátke vlastné kódy typu SALE1 by sa dali na verejnom formulári ľahko uhádnuť.
    public const PATTERN = '/^[A-Z0-9][A-Z0-9-]{6,30}[A-Z0-9]$/';

    /** GIFT-XXXX-XXXX, 31^8 ≈ 8,5 × 10^11 kombinácií na obchod. */
    public static function generate(): string
    {
        $chars = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < 8; $i++) {
            $chars .= self::ALPHABET[random_int(0, $max)];
        }

        return sprintf('%s-%s-%s', config()->string('vouchers.code_prefix'), substr($chars, 0, 4), substr($chars, 4, 4));
    }

    /** Tolerantné k tomu, ako zákazník kód napíše: malé písmená, medzery. */
    public static function normalize(mixed $code): string
    {
        return is_string($code) ? strtoupper((string) preg_replace('/\s+/', '', $code)) : '';
    }
}
