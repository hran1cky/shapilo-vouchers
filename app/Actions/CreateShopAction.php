<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Shop;
use App\Support\ApiKey;

final class CreateShopAction
{
    /**
     * @return array{0: Shop, 1: string} obchod a plaintext API kľúč (zobrazí sa iba raz)
     */
    public function execute(string $name, string $slug, ?string $apiKey = null): array
    {
        $apiKey ??= ApiKey::generate();

        $shop = Shop::create([
            'name' => $name,
            'slug' => $slug,
            'api_key_hash' => ApiKey::hash($apiKey),
            'api_key_prefix' => ApiKey::displayPrefix($apiKey),
        ]);

        return [$shop, $apiKey];
    }
}
