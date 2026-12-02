<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Shop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Overí API kľúč obchodu (Authorization: Bearer … alebo X-Api-Key) a uloží
 * aktuálny obchod do requestu. Všetky ďalšie dotazy sa scopujú cez tento obchod.
 */
final class AuthenticateShop
{
    public const ATTRIBUTE = 'shop';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->bearerToken() ?: $request->header('X-Api-Key');
        // Lookup podľa unikátneho indexu na SHA-256 je lacný, preto kľúč overíme vždy: platný kľúč nesmie
        // zablokovať niekto iný za tou istou NAT/egress IP (napr. chybne nastavená pokladňa iného obchodu).
        $shop = is_string($key) && $key !== '' ? Shop::findByApiKey($key) : null;

        if ($shop === null) {
            // Neúspešné pokusy sa počítajú na IP – záplava neplatných kľúčov dostane 429 namiesto 401.
            $failureKey = 'api-auth-failures:'.$request->ip();

            if (RateLimiter::tooManyAttempts($failureKey, config()->integer('vouchers.api_auth_failures_per_minute'))) {
                return response()->json([
                    'error_code' => 'too_many_requests',
                    'message' => 'Too many failed authentication attempts.',
                ], 429, ['Retry-After' => (string) RateLimiter::availableIn($failureKey)]);
            }

            RateLimiter::hit($failureKey, 60);

            return response()->json([
                'error_code' => 'unauthenticated',
                'message' => 'Missing or invalid API key.',
            ], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $request->attributes->set(self::ATTRIBUTE, $shop);

        return $next($request);
    }
}
