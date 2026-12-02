<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_limit_is_per_shop_not_shared(): void
    {
        config(['vouchers.api_rate_limit_per_minute' => 3]);
        [, $keyA] = $this->createShop('A');
        [, $keyB] = $this->createShop('B');

        for ($i = 0; $i < 3; $i++) {
            $this->api($keyA)->getJson('/api/v1/merchant/vouchers/GIFT-NONE-0000')->assertNotFound();
        }

        $this->api($keyA)->getJson('/api/v1/merchant/vouchers/GIFT-NONE-0000')
            ->assertTooManyRequests()
            ->assertJsonPath('error_code', 'too_many_requests');

        // Obchod B (rovnaká IP) má vlastný bucket.
        $this->api($keyB)->getJson('/api/v1/merchant/vouchers/GIFT-NONE-0000')->assertNotFound();
    }

    public function test_failed_authentication_is_throttled_per_ip(): void
    {
        config(['vouchers.api_auth_failures_per_minute' => 2]);
        [, $key] = $this->createShop();

        $this->api('shp_bad1')->getJson('/api/v1/merchant/vouchers/X')->assertUnauthorized();
        $this->api('shp_bad2')->getJson('/api/v1/merchant/vouchers/X')->assertUnauthorized();
        $this->api('shp_bad3')->getJson('/api/v1/merchant/vouchers/X')->assertTooManyRequests();

        // Z inej IP to stále funguje.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])->api($key)->getJson('/api/v1/merchant/vouchers/X')->assertNotFound();
    }

    public function test_failed_attempts_from_shared_ip_do_not_lock_out_valid_key(): void
    {
        // Viac obchodov/pokladní za jednou NAT/egress IP: chybne nastavený klient s neplatným
        // kľúčom nesmie zablokovať ostatných, ktorí posielajú platný kľúč.
        config(['vouchers.api_auth_failures_per_minute' => 2]);
        [, $key] = $this->createShop();

        $this->api('shp_bad1')->getJson('/api/v1/merchant/vouchers/X')->assertUnauthorized();
        $this->api('shp_bad2')->getJson('/api/v1/merchant/vouchers/X')->assertUnauthorized();
        $this->api('shp_bad3')->getJson('/api/v1/merchant/vouchers/X')->assertTooManyRequests();

        $this->api($key)->getJson('/api/v1/merchant/vouchers/X')->assertNotFound();

        // Neplatné kľúče sú z tej IP naďalej brzdené.
        $this->api('shp_bad4')->getJson('/api/v1/merchant/vouchers/X')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After');
    }
}
