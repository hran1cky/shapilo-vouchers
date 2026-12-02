<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Dôveryhodné proxy z config('vouchers.trusted_proxies'). Bez nastavenia sa X-Forwarded-* ignoruje,
 * takže rate limit na IP sa nedá obísť podvrhnutou hlavičkou.
 */
final class TrustProxiesFromConfig extends TrustProxies
{
    /** @return array<int, string>|string|null */
    protected function proxies()
    {
        $value = config('vouchers.trusted_proxies');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value) === '*' ? '*' : array_map('trim', explode(',', $value));
    }
}
