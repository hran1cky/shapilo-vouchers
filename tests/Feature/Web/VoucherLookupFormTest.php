<?php

declare(strict_types=1);

namespace Tests\Feature\Web;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VoucherLookupFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_form_is_rendered_in_slovak(): void
    {
        [$shop] = $this->createShop('Kvetinárstvo');

        $this->get("/{$shop->slug}/poukazka")
            ->assertOk()
            ->assertSee('Zostatok darčekovej poukážky')
            ->assertSee('Kvetinárstvo')
            ->assertSee('Overiť zostatok');
    }

    public function test_unknown_shop_returns_404(): void
    {
        $this->get('/neexistuje/poukazka')->assertNotFound();
    }

    public function test_shows_balance_and_expiration(): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop, 50_00, 'GIFT-WEB-0001', CarbonImmutable::parse('2027-03-31 21:59:59')); // 23:59:59 SELČ
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => $voucher->code, 'order_number' => 'O-1', 'amount' => '25.50'])->assertOk();

        $this->post("/{$shop->slug}/poukazka", ['code' => 'gift-web-0001'])
            ->assertRedirect("/{$shop->slug}/poukazka");

        $this->followingRedirects()
            ->post("/{$shop->slug}/poukazka", ['code' => 'gift-web-0001'])
            ->assertOk()
            ->assertSee("24,50\u{00A0}€")
            ->assertSee('Aktívna')
            ->assertSee('31. 3. 2027 23:59');
    }

    public function test_code_is_not_put_into_url(): void
    {
        [$shop] = $this->createShop();
        $this->createVoucher($shop, 10_00, 'GIFT-URL-0001');

        $response = $this->post("/{$shop->slug}/poukazka", ['code' => 'GIFT-URL-0001']);

        $this->assertStringNotContainsString('GIFT-URL-0001', $response->headers->get('Location'));
    }

    public function test_voucher_without_expiration(): void
    {
        [$shop] = $this->createShop();
        $this->createVoucher($shop, 10_00, 'GIFT-NOEXP-01');

        $this->followingRedirects()->post("/{$shop->slug}/poukazka", ['code' => 'GIFT-NOEXP-01'])
            ->assertSee('Bez časového obmedzenia')
            ->assertSee("10,00\u{00A0}€");
    }

    #[DataProvider('states')]
    public function test_status_badges(string $setup, string $label): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop, 10_00, 'GIFT-STATE-01', CarbonImmutable::parse('2026-12-20 00:00:00'));

        match ($setup) {
            'blocked' => $this->api($key)->postJson('/api/v1/merchant/vouchers/GIFT-STATE-01/block')->assertOk(),
            'depleted' => $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'GIFT-STATE-01', 'order_number' => 'O', 'amount' => '10'])->assertOk(),
            'expired' => Carbon::setTestNow('2026-12-21 10:00:00'),
        };

        $this->followingRedirects()->post("/{$shop->slug}/poukazka", ['code' => $voucher->code])
            ->assertOk()
            ->assertSee($label);
    }

    public static function states(): array
    {
        return [
            'blocked' => ['blocked', 'Zablokovaná'],
            'depleted' => ['depleted', 'Vyčerpaná'],
            'expired' => ['expired', 'Expirovaná'],
        ];
    }

    public function test_unknown_code_shows_slovak_error(): void
    {
        [$shop] = $this->createShop();

        $this->followingRedirects()->post("/{$shop->slug}/poukazka", ['code' => 'GIFT-NOPE-0000'])
            ->assertOk()
            ->assertSee('Poukážka s kódom')
            ->assertSee('v tomto obchode neexistuje');
    }

    public function test_empty_code_shows_validation_error(): void
    {
        [$shop] = $this->createShop();

        $this->followingRedirects()->post("/{$shop->slug}/poukazka", ['code' => ''])
            ->assertSee('Zadajte kód poukážky.');
    }

    public function test_security_headers(): void
    {
        [$shop] = $this->createShop();

        $this->get("/{$shop->slug}/poukazka")
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_lookup_is_rate_limited_per_shop_across_ips(): void
    {
        config(['vouchers.lookup_per_shop_per_hour' => 3]);
        [$shop] = $this->createShop();
        [$other] = $this->createShop('Other');

        foreach (['1.1.1.1', '2.2.2.2', '3.3.3.3'] as $ip) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post("/{$shop->slug}/poukazka", ['code' => 'GUESS'])->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '4.4.4.4'])->post("/{$shop->slug}/poukazka", ['code' => 'GUESS'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '4.4.4.4'])->post("/{$other->slug}/poukazka", ['code' => 'GUESS'])->assertRedirect();
    }

    public function test_lookup_is_rate_limited(): void
    {
        [$shop] = $this->createShop();
        $limit = (int) config('vouchers.lookup_per_ip_per_minute');

        for ($i = 0; $i < $limit; $i++) {
            $this->post("/{$shop->slug}/poukazka", ['code' => "GUESS-{$i}"])->assertRedirect();
        }

        $this->post("/{$shop->slug}/poukazka", ['code' => 'GUESS-31'])->assertTooManyRequests();
    }
}
