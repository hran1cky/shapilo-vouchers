<?php

declare(strict_types=1);

namespace Tests;

use App\Actions\CreateShopAction;
use App\Actions\CreateVoucherAction;
use App\Models\Shop;
use App\Models\Voucher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /** @return array{0: Shop, 1: string} */
    protected function createShop(string $name = 'Test Shop'): array
    {
        return app(CreateShopAction::class)->execute($name, Str::slug($name).'-'.Str::lower(Str::random(5)));
    }

    protected function createVoucher(Shop $shop, int $cents = 50_00, ?string $code = null, ?CarbonImmutable $expiresAt = null): Voucher
    {
        return app(CreateVoucherAction::class)->execute($shop, $cents, $expiresAt, $code);
    }

    /**
     * Účtovný invariant: zostatok = issue − Σ redeem + Σ refund a každý riadok ledgeru
     * má balance_after rovné priebežnému súčtu.
     */
    protected function assertLedgerConsistent(Voucher $voucher): void
    {
        $voucher->refresh();
        $running = 0;

        foreach ($voucher->transactions()->get() as $tx) {
            $running += match ($tx->type->value) {
                'issue', 'refund' => $tx->amount_cents,
                'redeem' => -$tx->amount_cents,
            };
            $this->assertSame($running, $tx->balance_after_cents, "Ledger row {$tx->id} has wrong balance_after.");
        }

        $this->assertSame($running, $voucher->balance_cents, 'Voucher balance does not match the ledger.');
    }

    protected function api(string $key): static
    {
        return $this->withHeaders(['Authorization' => "Bearer {$key}", 'Accept' => 'application/json']);
    }
}
