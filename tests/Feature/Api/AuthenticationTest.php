<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_without_api_key_is_rejected(): void
    {
        $this->postJson('/api/v1/merchant/vouchers', ['amount' => '10.00'])
            ->assertUnauthorized()
            ->assertJson(['error_code' => 'unauthenticated']);
    }

    public function test_invalid_api_key_is_rejected(): void
    {
        $this->api('shp_wrong')->postJson('/api/v1/pos/vouchers/redeem', [])
            ->assertUnauthorized();
    }

    public function test_x_api_key_header_is_accepted(): void
    {
        [, $key] = $this->createShop();

        $this->withHeader('X-Api-Key', $key)
            ->postJson('/api/v1/merchant/vouchers', ['amount' => '10.00'])
            ->assertCreated();
    }

    public function test_api_key_is_stored_only_as_hash(): void
    {
        [$shop, $key] = $this->createShop();

        $this->assertDatabaseMissing('shops', ['api_key_hash' => $key]);
        $this->assertSame(hash('sha256', $key), $shop->fresh()->api_key_hash);
    }
}
