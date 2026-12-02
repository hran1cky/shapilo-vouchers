<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bajty, ktoré nie sú platné UTF-8, PostgreSQL v `WHERE code = ?` odmietne (SQLSTATE 22021).
 * Kód sa musí odmietnuť skôr, než dôjde k dotazu – výsledok je „nenájdené", nikdy 500.
 */
class InvalidUtf8InputTest extends TestCase
{
    use RefreshDatabase;

    public function test_merchant_detail_with_invalid_utf8_code_is_client_error(): void
    {
        [, $key] = $this->createShop();

        // Neplatné UTF-8 v URL odmietne už framework (400); podstatné je, že to nie je 500.
        $this->api($key)->getJson('/api/v1/merchant/vouchers/%FF')->assertClientError();
    }

    public function test_form_encoded_refund_with_invalid_utf8_code_is_404(): void
    {
        [, $key] = $this->createShop();

        $this->api($key)->post('/api/v1/pos/vouchers/refund', ['code' => "\xFF", 'order_number' => 'O-1'])
            ->assertNotFound()
            ->assertJsonPath('error_code', 'voucher_not_found');
    }

    public function test_form_encoded_redeem_with_invalid_utf8_code_is_404(): void
    {
        [, $key] = $this->createShop();

        $this->api($key)->post('/api/v1/pos/vouchers/redeem', ['code' => "\xFF", 'order_number' => 'O-1', 'amount' => '1'])
            ->assertNotFound()
            ->assertJsonPath('error_code', 'voucher_not_found');
    }

    public function test_public_form_with_invalid_utf8_code_shows_not_found(): void
    {
        [$shop] = $this->createShop();

        $this->followingRedirects()->post("/{$shop->slug}/poukazka", ['code' => "\xFF"])
            ->assertOk()
            ->assertSee('v tomto obchode neexistuje');
    }
}
