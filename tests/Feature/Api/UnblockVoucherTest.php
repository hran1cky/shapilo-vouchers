<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UnblockVoucherTest extends TestCase
{
    use RefreshDatabase;

    public function test_unblocked_voucher_can_be_redeemed_again(): void
    {
        [$shop, $key] = $this->createShop();
        $this->createVoucher($shop, 50_00, 'UNBLOCK-0001');

        $this->api($key)->postJson('/api/v1/merchant/vouchers/UNBLOCK-0001/block', ['reason' => 'Omyl'])->assertOk();
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'UNBLOCK-0001', 'order_number' => 'O-1', 'amount' => '5'])
            ->assertJsonPath('error_code', 'voucher_blocked');

        $this->api($key)->postJson('/api/v1/merchant/vouchers/unblock-0001/unblock')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.state', 'active')
            ->assertJsonPath('data.is_usable', true)
            ->assertJsonPath('data.blocked_at', null)
            ->assertJsonPath('data.blocked_reason', null);

        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'UNBLOCK-0001', 'order_number' => 'O-1', 'amount' => '5'])
            ->assertOk()
            ->assertJsonPath('data.remaining_balance', '45.00');
    }

    public function test_unblock_is_idempotent_on_active_voucher(): void
    {
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop, 50_00, 'UNBLOCK-0002');
        $updatedAt = $voucher->updated_at;

        $this->api($key)->postJson('/api/v1/merchant/vouchers/UNBLOCK-0002/unblock')
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->assertTrue($updatedAt->equalTo($voucher->fresh()->updated_at), 'Unblocking an active voucher must not write.');
    }

    public function test_unblock_does_not_revive_expired_or_depleted_voucher(): void
    {
        [$shop, $key] = $this->createShop();
        $this->createVoucher($shop, 10_00, 'UNBLOCK-0003');
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'UNBLOCK-0003', 'order_number' => 'O-1', 'amount' => '10'])->assertOk();
        $this->api($key)->postJson('/api/v1/merchant/vouchers/UNBLOCK-0003/block')->assertOk();

        $this->api($key)->postJson('/api/v1/merchant/vouchers/UNBLOCK-0003/unblock')
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.state', 'depleted')
            ->assertJsonPath('data.is_usable', false);
    }

    public function test_shop_cannot_unblock_another_shops_voucher(): void
    {
        [$shopA] = $this->createShop('A');
        [, $keyB] = $this->createShop('B');
        $voucher = $this->createVoucher($shopA, 50_00, 'UNBLOCK-0004');
        $voucher->update(['status' => 'blocked', 'blocked_at' => now()]);

        $this->api($keyB)->postJson('/api/v1/merchant/vouchers/UNBLOCK-0004/unblock')
            ->assertNotFound()
            ->assertJsonPath('error_code', 'voucher_not_found');

        $this->assertTrue($voucher->fresh()->isBlocked());
    }
}
