<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RefundVoucherTest extends TestCase
{
    use RefreshDatabase;

    private string $key;

    private Voucher $voucher;

    protected function setUp(): void
    {
        parent::setUp();

        [$shop, $this->key] = $this->createShop();
        $this->voucher = $this->createVoucher($shop, 100_00, 'GIFT-REFUND-01');

        $this->pos('redeem', ['order_number' => 'OBJ-1', 'amount' => '40.00'])->assertOk();
        $this->pos('redeem', ['order_number' => 'OBJ-2', 'amount' => '25.00'])->assertOk();
    }

    private function pos(string $action, array $payload)
    {
        return $this->api($this->key)->postJson("/api/v1/pos/vouchers/{$action}", $payload + ['code' => 'GIFT-REFUND-01']);
    }

    public function test_full_refund_when_amount_is_omitted(): void
    {
        $this->pos('refund', ['order_number' => 'OBJ-1'])
            ->assertOk()
            ->assertJson(['data' => [
                'code' => 'GIFT-REFUND-01',
                'order_number' => 'OBJ-1',
                'refunded_amount' => '40.00',
                'new_balance' => '75.00',
                'still_refundable_for_order' => '0.00',
            ]]);
    }

    public function test_double_refund_of_cancelled_order_is_rejected(): void
    {
        $this->pos('refund', ['order_number' => 'OBJ-1'])->assertOk();

        $this->pos('refund', ['order_number' => 'OBJ-1'])
            ->assertUnprocessable()
            ->assertJson(['error_code' => 'order_already_refunded']);

        $this->assertSame(75_00, $this->voucher->fresh()->balance_cents);
    }

    public function test_partial_refunds_cannot_exceed_redeemed_amount(): void
    {
        $this->pos('refund', ['order_number' => 'OBJ-1', 'amount' => '15.00'])
            ->assertOk()
            ->assertJsonPath('data.refunded_amount', '15.00')
            ->assertJsonPath('data.still_refundable_for_order', '25.00');

        $this->pos('refund', ['order_number' => 'OBJ-1', 'amount' => '25.01'])
            ->assertUnprocessable()
            ->assertJson(['error_code' => 'refund_exceeds_redeemed']);

        // Bez sumy vráti presne zvyšok.
        $this->pos('refund', ['order_number' => 'OBJ-1'])
            ->assertOk()
            ->assertJsonPath('data.refunded_amount', '25.00')
            ->assertJsonPath('data.new_balance', '75.00');
    }

    public function test_refund_for_order_that_never_used_voucher_is_rejected(): void
    {
        $this->pos('refund', ['order_number' => 'OBJ-999'])
            ->assertUnprocessable()
            ->assertJson(['error_code' => 'order_not_redeemed']);
    }

    public function test_refund_of_one_order_does_not_touch_another(): void
    {
        $this->pos('refund', ['order_number' => 'OBJ-2', 'amount' => '40.00'])
            ->assertUnprocessable()
            ->assertJson(['error_code' => 'refund_exceeds_redeemed']);
    }

    public function test_balance_never_exceeds_initial_amount(): void
    {
        $this->pos('refund', ['order_number' => 'OBJ-1'])->assertOk();
        $this->pos('refund', ['order_number' => 'OBJ-2'])->assertOk()->assertJsonPath('data.new_balance', '100.00');

        $voucher = $this->voucher->fresh();
        $this->assertSame($voucher->initial_amount_cents, $voucher->balance_cents);
    }

    public function test_refund_is_allowed_on_blocked_voucher(): void
    {
        $this->api($this->key)->postJson('/api/v1/merchant/vouchers/GIFT-REFUND-01/block')->assertOk();

        $this->pos('refund', ['order_number' => 'OBJ-1'])->assertOk()->assertJsonPath('data.new_balance', '75.00');
    }

    public function test_refund_is_allowed_on_expired_voucher(): void
    {
        [$shop, $key] = $this->createShop('Expiry');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $voucher = $this->createVoucher($shop, 20_00, expiresAt: CarbonImmutable::parse('2026-12-02 00:00:00'));
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => $voucher->code, 'order_number' => 'X-1', 'amount' => '5'])->assertOk();

        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->api($key)->postJson('/api/v1/pos/vouchers/refund', ['code' => $voucher->code, 'order_number' => 'X-1'])
            ->assertOk()
            ->assertJsonPath('data.new_balance', '20.00');
    }
}
