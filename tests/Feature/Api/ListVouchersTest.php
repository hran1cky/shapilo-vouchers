<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Actions\BlockVoucherAction;
use App\Actions\RedeemVoucherAction;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ListVouchersTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
        [$this->shop, $this->key] = $this->createShop();
    }

    private function list(string $query = '')
    {
        return $this->api($this->key)->getJson('/api/v1/merchant/vouchers'.$query);
    }

    /** Po jednej poukážke v každom stave + blokovaná a zároveň expirovaná. */
    private function seedAllStates(): void
    {
        $this->createVoucher($this->shop, 50_00, 'LIST-ACTIVE-01');
        $this->createVoucher($this->shop, 10_00, 'LIST-DEPLETED-1');
        app(RedeemVoucherAction::class)->execute($this->shop, 'LIST-DEPLETED-1', 'O-1', 10_00);
        $this->createVoucher($this->shop, 20_00, 'LIST-EXPIRED-01', CarbonImmutable::parse('2026-12-03 00:00:00'));
        $this->createVoucher($this->shop, 30_00, 'LIST-BLOCKED-01');
        app(BlockVoucherAction::class)->execute($this->shop, 'LIST-BLOCKED-01');
        // Blokovaná a zároveň expirovaná: stav je „blocked" (rovnaká priorita ako Voucher::state()).
        $this->createVoucher($this->shop, 40_00, 'LIST-BLOCKEXP-1', CarbonImmutable::parse('2026-12-03 00:00:00'));
        app(BlockVoucherAction::class)->execute($this->shop, 'LIST-BLOCKEXP-1');

        Carbon::setTestNow('2026-12-05 10:00:00');
    }

    public function test_lists_own_vouchers_newest_first_without_history(): void
    {
        $this->createVoucher($this->shop, 10_00, 'LIST-OLDER-001');
        $this->createVoucher($this->shop, 20_00, 'LIST-NEWER-001');
        [$other] = $this->createShop('Iný obchod');
        $this->createVoucher($other, 99_00, 'LIST-FOREIGN-01');

        $this->list()
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'LIST-NEWER-001')
            ->assertJsonPath('data.1.code', 'LIST-OLDER-001')
            ->assertJsonMissingPath('data.0.transactions')
            ->assertJsonPath('meta.total', 2);
    }

    #[DataProvider('states')]
    public function test_filter_by_state_matches_computed_state(string $state, array $expectedCodes): void
    {
        $this->seedAllStates();

        $response = $this->list("?state={$state}")->assertOk();

        $this->assertEqualsCanonicalizing($expectedCodes, array_column($response->json('data'), 'code'));
        foreach ($response->json('data') as $row) {
            $this->assertSame($state, $row['state']);
        }
    }

    public static function states(): array
    {
        return [
            'active' => ['active', ['LIST-ACTIVE-01']],
            'depleted' => ['depleted', ['LIST-DEPLETED-1']],
            'expired' => ['expired', ['LIST-EXPIRED-01']],
            'blocked' => ['blocked', ['LIST-BLOCKED-01', 'LIST-BLOCKEXP-1']],
        ];
    }

    public function test_pagination(): void
    {
        foreach (range(1, 5) as $i) {
            $this->createVoucher($this->shop, 10_00, "LIST-PAGE-000{$i}");
        }

        $this->list('?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'LIST-PAGE-0003')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('meta.total', 5);
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_query_is_422(string $query, string $field): void
    {
        $this->list($query)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidQueries(): array
    {
        return [
            'unknown state' => ['?state=deleted', 'state'],
            'per_page too big' => ['?per_page=101', 'per_page'],
            'per_page zero' => ['?per_page=0', 'per_page'],
            'per_page text' => ['?per_page=abc', 'per_page'],
            'page zero' => ['?page=0', 'page'],
        ];
    }

    public function test_requires_api_key(): void
    {
        $this->getJson('/api/v1/merchant/vouchers')->assertUnauthorized();
    }
}
