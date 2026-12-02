<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_forwarded_for_is_ignored_without_trusted_proxies(): void
    {
        config(['vouchers.lookup_per_ip_per_minute' => 1, 'vouchers.trusted_proxies' => null]);
        [$shop] = $this->createShop();

        // Útočník mení X-Forwarded-For, aby obišiel limit – nesmie to pomôcť.
        $this->withHeader('X-Forwarded-For', '9.9.9.1')->post("/{$shop->slug}/poukazka", ['code' => 'GUESS'])->assertRedirect();
        $this->withHeader('X-Forwarded-For', '9.9.9.2')->post("/{$shop->slug}/poukazka", ['code' => 'GUESS'])->assertTooManyRequests();
    }

    public function test_forwarded_for_is_used_behind_configured_proxy(): void
    {
        config(['vouchers.lookup_per_ip_per_minute' => 1, 'vouchers.trusted_proxies' => '127.0.0.1']);
        [$shop] = $this->createShop();

        // Dvaja rôzni zákazníci za tou istou proxy nezdieľajú limit.
        $this->withHeader('X-Forwarded-For', '9.9.9.1')->post("/{$shop->slug}/poukazka", ['code' => 'GUESS'])->assertRedirect();
        $this->withHeader('X-Forwarded-For', '9.9.9.2')->post("/{$shop->slug}/poukazka", ['code' => 'GUESS'])->assertRedirect();
    }
}
