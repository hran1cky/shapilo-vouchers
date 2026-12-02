<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Shop;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class ShopProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_shop_create_prints_a_working_key(): void
    {
        $this->assertSame(0, Artisan::call('shop:create', ['name' => 'Kvetinárstvo Ruža']));
        preg_match('/(shp_[A-Za-z0-9]{40})/', Artisan::output(), $m);

        $shop = Shop::firstWhere('slug', 'kvetinarstvo-ruza');
        $this->assertNotNull($shop);
        $this->assertNotEmpty($m[1] ?? null, 'API key was not printed.');

        $this->api($m[1])->postJson('/api/v1/merchant/vouchers', ['amount' => '5'])->assertCreated();
    }

    public function test_custom_slug_option(): void
    {
        $this->artisan('shop:create', ['name' => 'Ruža', '--slug' => 'ruza'])->assertSuccessful();
        $this->assertDatabaseHas('shops', ['slug' => 'ruza', 'name' => 'Ruža']);
    }

    public function test_reserved_invalid_and_duplicate_slugs_are_rejected(): void
    {
        $this->artisan('shop:create', ['name' => 'X', '--slug' => 'api'])->assertFailed();
        $this->artisan('shop:create', ['name' => 'X', '--slug' => 'Bad Slug!'])->assertFailed();
        $this->artisan('shop:create', ['name' => 'Dup'])->assertSuccessful();
        $this->artisan('shop:create', ['name' => 'Dup'])->assertFailed();

        $this->assertSame(1, Shop::count());
    }

    public function test_demo_seeder_is_idempotent_and_keys_work(): void
    {
        $this->seed();
        $this->seed();

        $this->assertSame(2, Shop::count());
        $this->assertSame(2, Voucher::count());

        $this->api('shp_demo_obchod_a_local_only_0000000000000')
            ->getJson('/api/v1/merchant/vouchers/GIFT-DEMO-AAAA')
            ->assertOk()
            ->assertJsonCount(1, 'data.transactions');
    }

    public function test_demo_seeder_does_nothing_outside_local(): void
    {
        $this->app['env'] = 'staging';

        $this->seed();

        $this->assertSame(0, Shop::count(), 'Public demo keys must never exist on staging/production.');
    }
}
