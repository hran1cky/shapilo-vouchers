<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RedeemEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private string $key;

    private Voucher $voucher;

    protected function setUp(): void
    {
        parent::setUp();

        [$shop, $this->key] = $this->createShop();
        $this->voucher = $this->createVoucher($shop, 50_00, 'GIFT-EDGE-0001');
    }

    private function redeem(string $order, mixed $amount)
    {
        return $this->api($this->key)->postJson('/api/v1/pos/vouchers/redeem', [
            'code' => 'GIFT-EDGE-0001', 'order_number' => $order, 'amount' => $amount,
        ]);
    }

    #[DataProvider('hostileAmounts')]
    public function test_hostile_amounts_are_422_not_500(mixed $amount): void
    {
        $this->redeem('O-1', $amount)
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'validation_failed');
    }

    public static function hostileAmounts(): array
    {
        return [
            'PHP_INT_MAX' => [PHP_INT_MAX],
            'overflow on *100' => [92233720368547758],
            'huge float' => [1e20],
            '13 digits string' => ['9999999999999'],
            'array' => [['10']],
            'bool' => [true],
            'above order limit' => ['1000000.01'],
        ];
    }

    public function test_order_limit_boundary_is_accepted(): void
    {
        $this->redeem('O-1', '1000000.00')->assertOk()->assertJsonPath('data.remaining_to_pay', '999950.00');
    }

    public function test_replay_after_refund_does_not_deduct_again(): void
    {
        $this->redeem('O-1', '20.00')->assertOk();
        $this->api($this->key)->postJson('/api/v1/pos/vouchers/refund', ['code' => 'GIFT-EDGE-0001', 'order_number' => 'O-1'])->assertOk();

        // Oneskorený retry pôvodného redeem prišiel až po zrušení objednávky.
        $this->redeem('O-1', '20.00')->assertOk()->assertJsonPath('data.idempotent_replay', true);

        $this->assertSame(50_00, $this->voucher->fresh()->balance_cents);
        $this->assertSame(3, $this->voucher->transactions()->count()); // issue, redeem, refund – nič nové
        $this->assertLedgerConsistent($this->voucher);
    }

    #[DataProvider('unusableAfterRedeem')]
    public function test_replay_succeeds_even_if_voucher_became_unusable(string $what): void
    {
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->redeem('O-1', '20.00')->assertOk();

        match ($what) {
            'blocked' => $this->api($this->key)->postJson('/api/v1/merchant/vouchers/GIFT-EDGE-0001/block')->assertOk(),
            'depleted' => $this->redeem('O-2', '30.00')->assertOk(),
        };

        $this->redeem('O-1', '20.00')
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.deducted_amount', '20.00');
    }

    public static function unusableAfterRedeem(): array
    {
        return ['blocked' => ['blocked'], 'depleted' => ['depleted']];
    }

    public function test_expiry_boundary_is_exclusive_at_the_exact_second(): void
    {
        [$shop, $key] = $this->createShop('Boundary');
        Carbon::setTestNow('2026-12-01 00:00:00');
        $voucher = $this->createVoucher($shop, 10_00, expiresAt: CarbonImmutable::parse('2026-12-24 22:59:59'));

        Carbon::setTestNow('2026-12-24 22:59:58');
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => $voucher->code, 'order_number' => 'A', 'amount' => '1'])->assertOk();

        Carbon::setTestNow('2026-12-24 22:59:59');
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => $voucher->code, 'order_number' => 'B', 'amount' => '1'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'voucher_expired');
    }

    public function test_ledger_stays_consistent_through_mixed_operations(): void
    {
        $this->redeem('O-1', '20.00')->assertOk();
        $this->api($this->key)->postJson('/api/v1/pos/vouchers/refund', ['code' => 'GIFT-EDGE-0001', 'order_number' => 'O-1', 'amount' => '5.00'])->assertOk();
        $this->redeem('O-2', '12.34')->assertOk();
        $this->api($this->key)->postJson('/api/v1/pos/vouchers/refund', ['code' => 'GIFT-EDGE-0001', 'order_number' => 'O-1'])->assertOk();
        $this->redeem('O-3', '999.99')->assertOk()->assertJsonPath('data.deducted_amount', '37.66');

        $this->assertLedgerConsistent($this->voucher);
        $this->assertSame(0, $this->voucher->fresh()->balance_cents);
    }
}
