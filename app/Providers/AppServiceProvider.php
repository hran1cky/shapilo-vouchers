<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\AuthenticateShop;
use App\Models\Shop;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        // Po autentifikácii: na obchod (nie na IP – pokladne môžu byť za jednou NAT adresou).
        // Fallback na IP, aby chybné poradie middleware nikdy nezlialo všetky obchody do jedného bucketu.
        RateLimiter::for('shop-api', function (Request $request) {
            $shop = $request->attributes->get(AuthenticateShop::ATTRIBUTE);

            return Limit::perMinute(config()->integer('vouchers.api_rate_limit_per_minute'))
                ->by($shop instanceof Shop ? 'shop:'.$shop->id : 'ip:'.$request->ip());
        });

        // Verejné vyhľadávanie: na IP proti jednoduchému hádaniu + na obchod proti distribuovanému.
        // (Throttle beží pred route model bindingom, takže {shop} je tu ešte slug.)
        RateLimiter::for('voucher-lookup', function (Request $request) {
            $shop = $request->route('shop');
            $slug = $shop instanceof Shop ? $shop->slug : (string) $shop;

            return [
                Limit::perMinute(config()->integer('vouchers.lookup_per_ip_per_minute'))->by('ip:'.$request->ip()),
                Limit::perHour(config()->integer('vouchers.lookup_per_shop_per_hour'))->by('shop:'.$slug),
            ];
        });
    }
}
