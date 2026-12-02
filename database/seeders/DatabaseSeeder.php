<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\CreateShopAction;
use App\Actions\CreateVoucherAction;
use App\Models\Shop;
use App\Models\Voucher;
use App\Support\ApiKey;
use Illuminate\Database\Seeder;

/**
 * Idempotentný seeder pre lokálny vývoj: dva demo obchody s PEVNÝMI kľúčmi,
 * aby curl príklady v README fungovali hneď po `docker compose up`.
 * V produkcii sa pevné kľúče nikdy nepoužijú.
 */
class DatabaseSeeder extends Seeder
{
    private const DEMO_SHOPS = [
        ['name' => 'Demo Obchod A', 'slug' => 'obchod-a', 'key' => 'shp_demo_obchod_a_local_only_0000000000000', 'voucher' => 'GIFT-DEMO-AAAA'],
        ['name' => 'Demo Obchod B', 'slug' => 'obchod-b', 'key' => 'shp_demo_obchod_b_local_only_0000000000000', 'voucher' => 'GIFT-DEMO-BBBB'],
    ];

    public function run(CreateShopAction $createShop, CreateVoucherAction $createVoucher): void
    {
        // Kľúče demo obchodov sú verejné (README) – nikdy ich nevytvárať mimo lokálneho vývoja/testov,
        // ani na stagingu.
        if (! app()->environment('local', 'testing')) {
            $this->command->warn('Demo seeder beží iba v APP_ENV=local. Obchody vytvárajte cez `php artisan shop:create`.');

            return;
        }

        $rows = [];

        foreach (self::DEMO_SHOPS as $demo) {
            $shop = Shop::firstWhere('slug', $demo['slug']);

            if ($shop === null) {
                [$shop] = $createShop->execute($demo['name'], $demo['slug'], $demo['key']);
            } else {
                $shop->update(['api_key_hash' => ApiKey::hash($demo['key']), 'api_key_prefix' => ApiKey::displayPrefix($demo['key'])]);
            }

            if (! Voucher::whereBelongsTo($shop)->where('code', $demo['voucher'])->exists()) {
                $createVoucher->execute($shop, 50_00, code: $demo['voucher']);
            }

            $rows[] = [$shop->name, url("/{$shop->slug}/poukazka"), $demo['key'], $demo['voucher']];
        }

        $this->command->info('Demo obchody (iba lokálne):');
        $this->command->table(['Obchod', 'Formulár', 'API kľúč', 'Demo poukážka (50 €)'], $rows);
    }
}
