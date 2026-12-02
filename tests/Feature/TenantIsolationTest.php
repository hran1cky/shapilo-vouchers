<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Obchod A nesmie o poukážke obchodu B zistiť ani to, že existuje.
 */
class TenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shopA;

    private Shop $shopB;

    private string $keyA;

    private string $keyB;

    private Voucher $voucherB;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->shopA, $this->keyA] = $this->createShop('Shop A');
        [$this->shopB, $this->keyB] = $this->createShop('Shop B');
        $this->voucherB = $this->createVoucher($this->shopB, 50_00, 'GIFT-SHOP-BBBB');
        // B už poukážku použil – A by nemal vedieť refundovať jeho objednávku.
        $this->api($this->keyB)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'GIFT-SHOP-BBBB', 'order_number' => 'B-1', 'amount' => '10'])->assertOk();
    }

    public function test_shop_a_cannot_view_shop_b_voucher(): void
    {
        $this->api($this->keyA)->getJson('/api/v1/merchant/vouchers/GIFT-SHOP-BBBB')
            ->assertNotFound()
            ->assertJson(['error_code' => 'voucher_not_found']);
    }

    public function test_shop_a_cannot_block_shop_b_voucher(): void
    {
        $this->api($this->keyA)->postJson('/api/v1/merchant/vouchers/GIFT-SHOP-BBBB/block')->assertNotFound();

        $this->assertFalse($this->voucherB->fresh()->isBlocked());
    }

    public function test_shop_a_cannot_redeem_shop_b_voucher(): void
    {
        $this->api($this->keyA)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'GIFT-SHOP-BBBB', 'order_number' => 'A-1', 'amount' => '10'])
            ->assertNotFound()
            ->assertJson(['error_code' => 'voucher_not_found']);

        $this->assertSame(40_00, $this->voucherB->fresh()->balance_cents);
    }

    public function test_shop_a_cannot_refund_shop_b_voucher(): void
    {
        $this->api($this->keyA)->postJson('/api/v1/pos/vouchers/refund', ['code' => 'GIFT-SHOP-BBBB', 'order_number' => 'B-1'])
            ->assertNotFound();

        $this->assertSame(40_00, $this->voucherB->fresh()->balance_cents);
    }

    public function test_same_code_in_both_shops_is_resolved_per_shop(): void
    {
        $voucherA = $this->createVoucher($this->shopA, 99_00, 'GIFT-SHOP-BBBB');

        $this->api($this->keyA)->getJson('/api/v1/merchant/vouchers/GIFT-SHOP-BBBB')
            ->assertOk()->assertJsonPath('data.initial_amount', '99.00');

        $this->api($this->keyA)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'GIFT-SHOP-BBBB', 'order_number' => 'A-1', 'amount' => '9'])->assertOk();

        $this->assertSame(90_00, $voucherA->fresh()->balance_cents);
        $this->assertSame(40_00, $this->voucherB->fresh()->balance_cents);
    }

    public function test_shop_a_public_form_does_not_reveal_shop_b_voucher(): void
    {
        $this->followingRedirects()
            ->post("/{$this->shopA->slug}/poukazka", ['code' => 'GIFT-SHOP-BBBB'])
            ->assertOk()
            ->assertSee('v tomto obchode neexistuje')
            ->assertDontSee('40,00');
    }
}
