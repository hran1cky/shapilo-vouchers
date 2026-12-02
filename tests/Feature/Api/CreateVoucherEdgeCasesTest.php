<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CreateVoucherEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00:00');
        [, $this->key] = $this->createShop();
    }

    private function create(array $payload)
    {
        return $this->api($this->key)->postJson('/api/v1/merchant/vouchers', $payload + ['amount' => '10']);
    }

    #[DataProvider('invalid')]
    public function test_rejected_with_422_not_500(array $payload, string $field): void
    {
        $this->create($payload)->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalid(): array
    {
        return [
            'code as array' => [['code' => ['GIFT-1234-5678']], 'code'],
            'code as number' => [['code' => 12345678], 'code'],
            'short guessable code' => [['code' => 'SALE1'], 'code'],
            'relative date' => [['expires_at' => 'tomorrow'], 'expires_at'],
            'relative interval' => [['expires_at' => '+1 week'], 'expires_at'],
            'overflowing date' => [['expires_at' => '2027-02-31'], 'expires_at'],
            'overflowing date-time' => [['expires_at' => '2027-02-31T12:00:00+01:00'], 'expires_at'],
            'hour 24 rolls to next day' => [['expires_at' => '2027-01-15T24:00:00+01:00'], 'expires_at'],
            'more than 10 years' => [['expires_at' => '2037-12-31'], 'expires_at'],
            'absurd year' => [['expires_at' => '99999-01-01'], 'expires_at'],
            'expires_at as array' => [['expires_at' => ['2027-01-01']], 'expires_at'],
        ];
    }

    public function test_max_amount_boundary_is_accepted(): void
    {
        $this->create(['amount' => '10000.00'])->assertCreated()->assertJsonPath('data.initial_amount', '10000.00');
    }

    public function test_iso_datetime_with_offset_is_stored_exactly(): void
    {
        $this->create(['expires_at' => '2027-01-15T18:30:00+01:00'])
            ->assertCreated()
            ->assertJsonPath('data.expires_at', '2027-01-15T17:30:00+00:00');
    }

    public function test_date_only_respects_summer_time(): void
    {
        // V lete je Bratislava UTC+2 → koniec dňa = 21:59:59 UTC.
        $this->create(['expires_at' => '2027-07-15'])
            ->assertCreated()
            ->assertJsonPath('data.expires_at', '2027-07-15T21:59:59+00:00');
    }

    public function test_date_only_voucher_is_usable_until_last_second_of_local_day(): void
    {
        $code = $this->create(['expires_at' => '2026-12-24'])->assertCreated()->json('data.code');

        Carbon::setTestNow('2026-12-24 22:59:58'); // 23:59:58 v Bratislave
        $this->api($this->key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => $code, 'order_number' => 'A', 'amount' => '1'])->assertOk();

        Carbon::setTestNow('2026-12-24 23:00:00'); // polnoc v Bratislave
        $this->api($this->key)->postJson('/api/v1/pos/vouchers/redeem', ['code' => $code, 'order_number' => 'B', 'amount' => '1'])
            ->assertJsonPath('error_code', 'voucher_expired');
    }

    public function test_unknown_api_route_has_uniform_error_shape(): void
    {
        $this->api($this->key)->getJson('/api/v1/nope')
            ->assertNotFound()
            ->assertExactJson(['error_code' => 'not_found', 'message' => 'Not Found']);
    }
}
