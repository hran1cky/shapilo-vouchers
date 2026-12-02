<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RedeemVoucherTest extends TestCase
{
    use RefreshDatabase;

    private function redeem(string $key, string $code, string $order, mixed $amount)
    {
        return $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', [
            'code' => $code, 'order_number' => $order, 'amount' => $amount,
        ]);
    }

    public function test_partial_redemptions_across_orders_until_depleted(): void
    {
        [$shop, $key] = $this->createShop();
        $this->createVoucher($shop, 50_00, 'GIFT-TEST-0001');

        $this->redeem($key, 'GIFT-TEST-0001', 'OBJ-1', '20.00')
            ->assertOk()
            ->assertJson(['data' => [
                'code' => 'GIFT-TEST-0001', 'order_number' => 'OBJ-1',
                'requested_amount' => '20.00', 'deducted_amount' => '20.00',
                'remaining_balance' => '30.00', 'remaining_to_pay' => '0.00',
                'idempotent_replay' => false,
            ]]);

        $this->redeem($key, 'GIFT-TEST-0001', 'OBJ-2', 25.5)
            ->assertOk()
            ->assertJsonPath('data.deducted_amount', '25.50')
            ->assertJsonPath('data.remaining_balance', '4.50');

        // Objednávka 80 €, poukážka pokryje už len 4,50 € – zvyšok doplatí zákazník inak.
        $this->redeem($key, 'GIFT-TEST-0001', 'OBJ-3', '80.00')
            ->assertOk()
            ->assertJsonPath('data.requested_amount', '80.00')
            ->assertJsonPath('data.deducted_amount', '4.50')
            ->assertJsonPath('data.remaining_balance', '0.00')
            ->assertJsonPath('data.remaining_to_pay', '75.50');

        $this->redeem($key, 'GIFT-TEST-0001', 'OBJ-4', '1.00')
            ->assertUnprocessable()
            ->assertJson(['error_code' => 'voucher_depleted']);

        $voucher = Voucher::firstWhere('code', 'GIFT-TEST-0001');
        $this->assertSame(0, $voucher->balance_cents);
        $this->assertLedgerConsistent($voucher);
        $this->assertSame(4, $voucher->transactions()->count()); // issue + 3× redeem
    }

    public function test_code_is_accepted_case_insensitively_with_spaces(): void
    {
        [$shop, $key] = $this->createShop();
        $this->createVoucher($shop, 10_00, 'GIFT-ABCD-EFGH');

        $this->redeem($key, ' gift-abcd-efgh ', 'OBJ-1', '5')->assertOk();
    }

    public function test_blocked_voucher_cannot_be_redeemed(): void
    {
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop);
        $this->api($key)->postJson("/api/v1/merchant/vouchers/{$voucher->code}/block")->assertOk();

        $this->redeem($key, $voucher->code, 'OBJ-1', '10')
            ->assertUnprocessable()
            ->assertJson(['error_code' => 'voucher_blocked']);

        $this->assertSame(50_00, $voucher->fresh()->balance_cents);
    }

    public function test_expired_voucher_cannot_be_redeemed(): void
    {
        [$shop, $key] = $this->createShop();
        Carbon::setTestNow('2026-12-01 12:00:00');
        $voucher = $this->createVoucher($shop, 50_00, expiresAt: CarbonImmutable::parse('2026-12-24 23:59:59'));

        Carbon::setTestNow('2026-12-24 23:59:58');
        $this->redeem($key, $voucher->code, 'OBJ-1', '10')->assertOk();

        Carbon::setTestNow('2026-12-25 00:00:00');
        $this->redeem($key, $voucher->code, 'OBJ-2', '10')
            ->assertUnprocessable()
            ->assertJson(['error_code' => 'voucher_expired']);
    }

    public function test_retry_of_same_request_is_idempotent(): void
    {
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop, 50_00);

        $first = $this->redeem($key, $voucher->code, 'OBJ-1', '20.00')->assertOk();
        $retry = $this->redeem($key, $voucher->code, 'OBJ-1', '20.00')->assertOk();

        $retry->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.transaction_id', $first->json('data.transaction_id'))
            ->assertJsonPath('data.remaining_balance', '30.00');

        $this->assertSame(30_00, $voucher->fresh()->balance_cents, 'Retry must not deduct twice.');
    }

    public function test_same_order_with_different_amount_is_a_conflict(): void
    {
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop, 50_00);

        $this->redeem($key, $voucher->code, 'OBJ-1', '20.00')->assertOk();
        $this->redeem($key, $voucher->code, 'OBJ-1', '25.00')
            ->assertConflict()
            ->assertJson(['error_code' => 'order_already_redeemed']);
    }

    #[DataProvider('invalidPayloads')]
    public function test_validation(array $payload, string $field): void
    {
        [, $key] = $this->createShop();

        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', $payload + ['code' => 'X', 'order_number' => 'O-1', 'amount' => '1'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'validation_failed')
            ->assertJsonValidationErrors($field);
    }

    public static function invalidPayloads(): array
    {
        return [
            'zero amount' => [['amount' => '0'], 'amount'],
            'negative amount' => [['amount' => -10], 'amount'],
            'too many decimals' => [['amount' => '1.999'], 'amount'],
            'missing order' => [['order_number' => ''], 'order_number'],
            'weird order' => [['order_number' => 'DROP TABLE; --'], 'order_number'],
            'missing code' => [['code' => ''], 'code'],
        ];
    }

    public function test_database_rejects_negative_balance_even_if_app_logic_fails(): void
    {
        [$shop] = $this->createShop();
        $voucher = $this->createVoucher($shop, 10_00);

        $this->expectException(QueryException::class);
        Voucher::whereKey($voucher->id)->update(['balance_cents' => -1]);
    }
}
