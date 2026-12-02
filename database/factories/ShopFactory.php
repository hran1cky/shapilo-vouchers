<?php

namespace Database\Factories;

use App\Models\Shop;
use App\Support\ApiKey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Shop> */
final class ShopFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->company();
        $key = ApiKey::generate();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'api_key_hash' => ApiKey::hash($key),
            'api_key_prefix' => ApiKey::displayPrefix($key),
        ];
    }
}
