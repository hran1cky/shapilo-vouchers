<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MerchantVoucherTest extends TestCase
{
    use RefreshDatabase;

    public function test_merchant_creates_voucher_without_expiration(): void
    {
        [$shop, $key] = $this->createShop();

        $response = $this->api($key)->postJson('/api/v1/merchant/vouchers', ['amount' => 50])
            ->assertCreated()
            ->assertJsonPath('data.initial_amount', '50.00')
            ->assertJsonPath('data.balance', '50.00')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_usable', true)
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('data.transactions.0.type', 'issue')
            ->assertJsonPath('data.transactions.0.amount', '50.00');

        $this->assertMatchesRegularExpression('/^GIFT-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $response->json('data.code'));
        $this->assertDatabaseHas('vouchers', [
            'shop_id' => $shop->id,
            'code' => $response->json('data.code'),
            'initial_amount_cents' => 5000,
            'balance_cents' => 5000,
        ]);
    }

    public function test_date_only_expiration_is_valid_until_end_of_that_day_in_shop_timezone(): void
    {
        [, $key] = $this->createShop();

        $this->api($key)->postJson('/api/v1/merchant/vouchers', ['amount' => '24.99', 'expires_at' => '2030-12-31'])
            ->assertCreated()
            ->assertJsonPath('data.balance', '24.99')
            // 23:59:59 v Bratislave (CET) = 22:59:59 UTC
            ->assertJsonPath('data.expires_at', '2030-12-31T22:59:59+00:00');
    }

    public function test_merchant_can_choose_own_code_which_is_normalized(): void
    {
        [, $key] = $this->createShop();

        $this->api($key)->postJson('/api/v1/merchant/vouchers', ['amount' => '10', 'code' => 'vianoce-2026'])
            ->assertCreated()
            ->assertJsonPath('data.code', 'VIANOCE-2026');

        $this->api($key)->postJson('/api/v1/merchant/vouchers', ['amount' => '10', 'code' => 'VIANOCE-2026'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'validation_failed')
            ->assertJsonValidationErrors('code');
    }

    public function test_same_custom_code_can_exist_in_two_shops(): void
    {
        [, $keyA] = $this->createShop('A');
        [, $keyB] = $this->createShop('B');

        $this->api($keyA)->postJson('/api/v1/merchant/vouchers', ['amount' => '10', 'code' => 'SHARED-CODE'])->assertCreated();
        $this->api($keyB)->postJson('/api/v1/merchant/vouchers', ['amount' => '10', 'code' => 'SHARED-CODE'])->assertCreated();
    }

    #[DataProvider('invalidCreatePayloads')]
    public function test_create_validation(array $payload, string $field): void
    {
        [, $key] = $this->createShop();

        $this->api($key)->postJson('/api/v1/merchant/vouchers', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    public static function invalidCreatePayloads(): array
    {
        return [
            'missing amount' => [[], 'amount'],
            'zero' => [['amount' => 0], 'amount'],
            'negative' => [['amount' => '-5'], 'amount'],
            'three decimals' => [['amount' => '10.001'], 'amount'],
            'float with three decimals' => [['amount' => 10.125], 'amount'],
            'not a number' => [['amount' => 'abc'], 'amount'],
            'exponent' => [['amount' => '1e3'], 'amount'],
            'above limit' => [['amount' => '10000.01'], 'amount'],
            'past expiration' => [['amount' => 10, 'expires_at' => '2020-01-01'], 'expires_at'],
            'garbage expiration' => [['amount' => 10, 'expires_at' => 'tomorrow-ish'], 'expires_at'],
            'invalid code chars' => [['amount' => 10, 'code' => 'ab$cd!'], 'code'],
        ];
    }

    public function test_merchant_sees_history_with_order_numbers_in_chronological_order(): void
    {
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop, 100_00, 'HIST-0001');

        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'HIST-0001', 'order_number' => 'OBJ-1', 'amount' => '30.00'])->assertOk();
        Carbon::setTestNow('2026-12-11 12:00:00');
        $this->api($key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => 'HIST-0001', 'order_number' => 'OBJ-2', 'amount' => '20.00'])->assertOk();
        Carbon::setTestNow('2026-12-12 08:00:00');
        $this->api($key)->postJson('/api/v1/pos/vouchers/refund', ['code' => 'HIST-0001', 'order_number' => 'OBJ-1'])->assertOk();

        $this->api($key)->getJson("/api/v1/merchant/vouchers/{$voucher->code}")
            ->assertOk()
            ->assertJsonPath('data.balance', '80.00')
            ->assertJsonCount(4, 'data.transactions')
            ->assertJson(['data' => ['transactions' => [
                ['type' => 'issue', 'amount' => '100.00', 'order_number' => null],
                ['type' => 'redeem', 'amount' => '30.00', 'order_number' => 'OBJ-1', 'balance_after' => '70.00', 'created_at' => '2026-12-10T10:00:00+00:00'],
                ['type' => 'redeem', 'amount' => '20.00', 'order_number' => 'OBJ-2', 'balance_after' => '50.00', 'created_at' => '2026-12-11T12:00:00+00:00'],
                ['type' => 'refund', 'amount' => '30.00', 'order_number' => 'OBJ-1', 'balance_after' => '80.00'],
            ]]]);
    }

    public function test_lookup_is_case_insensitive(): void
    {
        [$shop, $key] = $this->createShop();
        $this->createVoucher($shop, 10_00, 'CASE-TEST');

        $this->api($key)->getJson('/api/v1/merchant/vouchers/case-test')->assertOk()->assertJsonPath('data.code', 'CASE-TEST');
    }

    public function test_unknown_voucher_returns_404_with_error_code(): void
    {
        [, $key] = $this->createShop();

        $this->api($key)->getJson('/api/v1/merchant/vouchers/NOPE-0000')
            ->assertNotFound()
            ->assertJson(['error_code' => 'voucher_not_found']);
    }

    public function test_merchant_blocks_voucher_idempotently(): void
    {
        [$shop, $key] = $this->createShop();
        $voucher = $this->createVoucher($shop);

        $this->api($key)->postJson("/api/v1/merchant/vouchers/{$voucher->code}/block", ['reason' => 'Zákazník stratil kartičku'])
            ->assertOk()
            ->assertJsonPath('data.status', 'blocked')
            ->assertJsonPath('data.state', 'blocked')
            ->assertJsonPath('data.is_usable', false)
            ->assertJsonPath('data.blocked_reason', 'Zákazník stratil kartičku');

        $blockedAt = $voucher->fresh()->blocked_at;
        Carbon::setTestNow(now()->addHour());

        $this->api($key)->postJson("/api/v1/merchant/vouchers/{$voucher->code}/block")
            ->assertOk()
            ->assertJsonPath('data.status', 'blocked')
            ->assertJsonPath('data.blocked_reason', 'Zákazník stratil kartičku');

        $this->assertTrue($blockedAt->equalTo($voucher->fresh()->blocked_at), 'Repeated block must not change blocked_at.');
    }
}
