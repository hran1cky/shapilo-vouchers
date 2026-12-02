<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Voucher;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RefundEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private string $key;

    private Voucher $voucher;

    protected function setUp(): void
    {
        parent::setUp();

        [$shop, $this->key] = $this->createShop();
        $this->voucher = $this->createVoucher($shop, 10_00, 'GIFT-SHORT-001');
        // Objednávka 80 €, poukážka pokryla iba 10 €.
        $this->pos('redeem', ['order_number' => 'O-80', 'amount' => '80.00'])->assertOk()->assertJsonPath('data.deducted_amount', '10.00');
    }

    private function pos(string $action, array $payload)
    {
        return $this->api($this->key)->postJson("/api/v1/pos/vouchers/{$action}", $payload + ['code' => 'GIFT-SHORT-001']);
    }

    public function test_refund_of_short_paid_order_returns_only_what_voucher_paid(): void
    {
        $this->pos('refund', ['order_number' => 'O-80', 'amount' => '10.01'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'refund_exceeds_redeemed');

        $this->pos('refund', ['order_number' => 'O-80', 'note' => 'Storno'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['code', 'order_number', 'currency', 'refunded_amount', 'new_balance', 'still_refundable_for_order', 'transaction_id', 'refunded_at', 'reference', 'idempotent_replay']])
            ->assertJsonPath('data.refunded_amount', '10.00')
            ->assertJsonPath('data.new_balance', '10.00');

        $this->assertDatabaseHas('voucher_transactions', ['voucher_id' => $this->voucher->id, 'type' => 'refund', 'order_number' => 'O-80', 'note' => 'Storno']);
        $this->assertLedgerConsistent($this->voucher);
    }

    public function test_empty_amount_means_full_refund(): void
    {
        $this->pos('refund', ['order_number' => 'O-80', 'amount' => ''])->assertOk()->assertJsonPath('data.refunded_amount', '10.00');
    }

    #[DataProvider('invalidRefunds')]
    public function test_validation(array $payload, string $field): void
    {
        $this->pos('refund', $payload + ['order_number' => 'O-80'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertSame(0, $this->voucher->fresh()->balance_cents, 'Invalid refund must not credit anything.');
    }

    public static function invalidRefunds(): array
    {
        return [
            'zero' => [['amount' => '0'], 'amount'],
            'negative' => [['amount' => '-5'], 'amount'],
            'three decimals' => [['amount' => '1.001'], 'amount'],
            'overflow' => [['amount' => PHP_INT_MAX], 'amount'],
            'bad order number' => [['order_number' => 'O 80; --'], 'order_number'],
            'note too long' => [['note' => str_repeat('x', 256)], 'note'],
            'bad reference' => [['reference' => 'a b'], 'reference'],
        ];
    }

    public function test_retry_with_same_reference_is_idempotent(): void
    {
        $first = $this->pos('refund', ['order_number' => 'O-80', 'amount' => '4.00', 'reference' => 'STORNO-1'])->assertOk();
        $retry = $this->pos('refund', ['order_number' => 'O-80', 'amount' => '4.00', 'reference' => 'STORNO-1'])->assertOk();

        $retry->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.transaction_id', $first->json('data.transaction_id'));

        $this->assertSame(4_00, $this->voucher->fresh()->balance_cents, 'Partial refund retry must not credit twice.');
    }

    public function test_retry_of_full_refund_with_reference_returns_original_instead_of_error(): void
    {
        $this->pos('refund', ['order_number' => 'O-80', 'reference' => 'STORNO-FULL'])->assertOk();

        $this->pos('refund', ['order_number' => 'O-80', 'reference' => 'STORNO-FULL'])
            ->assertOk()
            ->assertJsonPath('data.idempotent_replay', true)
            ->assertJsonPath('data.refunded_amount', '10.00');

        // Bez referencie je druhé vrátenie stále jasná chyba.
        $this->pos('refund', ['order_number' => 'O-80'])->assertUnprocessable()->assertJsonPath('error_code', 'order_already_refunded');
    }

    public function test_reused_reference_with_different_amount_is_a_conflict(): void
    {
        $this->pos('refund', ['order_number' => 'O-80', 'amount' => '4.00', 'reference' => 'STORNO-1'])->assertOk();

        $this->pos('refund', ['order_number' => 'O-80', 'amount' => '5.00', 'reference' => 'STORNO-1'])
            ->assertConflict()
            ->assertJsonPath('error_code', 'refund_reference_conflict');
    }

    public function test_reused_reference_on_order_never_redeemed_is_a_conflict_not_order_error(): void
    {
        $this->pos('refund', ['order_number' => 'O-80', 'amount' => '4.00', 'reference' => 'STORNO-1'])->assertOk();

        // Retry s rovnakou referenciou, ale preklepom v objednávke: pokladňa má dostať konflikt referencie.
        $this->pos('refund', ['order_number' => 'O-99', 'amount' => '4.00', 'reference' => 'STORNO-1'])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'refund_reference_conflict');
    }

    public function test_merchant_history_shows_refund_reference(): void
    {
        $this->pos('refund', ['order_number' => 'O-80', 'amount' => '4.00', 'reference' => 'STORNO-7'])->assertOk();

        $this->api($this->key)->getJson('/api/v1/merchant/vouchers/GIFT-SHORT-001')
            ->assertOk()
            ->assertJsonPath('data.transactions.0.reference', null)
            ->assertJsonPath('data.transactions.2.type', 'refund')
            ->assertJsonPath('data.transactions.2.reference', 'STORNO-7');
    }

    public function test_ledger_rejects_update_delete_and_truncate(): void
    {
        $tx = $this->voucher->transactions()->first();

        foreach ([
            fn () => DB::table('voucher_transactions')->where('id', $tx->id)->update(['amount_cents' => 1]),
            fn () => DB::table('voucher_transactions')->where('id', $tx->id)->delete(),
            fn () => DB::statement('TRUNCATE voucher_transactions CASCADE'),
        ] as $attack) {
            try {
                DB::transaction($attack);
                $this->fail('Ledger modification should have been rejected.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }

        $this->assertSame($tx->amount_cents, $tx->fresh()->amount_cents);
    }

    public function test_ledger_row_cannot_point_to_another_shops_voucher(): void
    {
        [$other] = $this->createShop('Other');

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('vt_voucher_shop_fk');

        DB::table('voucher_transactions')->insert([
            'voucher_id' => $this->voucher->id, 'shop_id' => $other->id, 'type' => 'refund',
            'amount_cents' => 1, 'balance_after_cents' => 1, 'order_number' => 'X',
        ]);
    }
}
