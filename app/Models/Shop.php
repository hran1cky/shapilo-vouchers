<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\ApiKey;
use Database\Factories\ShopFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $api_key_hash
 * @property string $api_key_prefix
 * @property-read Carbon $created_at
 * @property-read Carbon $updated_at
 */
class Shop extends Model
{
    /** @use HasFactory<ShopFactory> */
    use HasFactory;

    protected $fillable = ['name', 'slug', 'api_key_hash', 'api_key_prefix'];

    protected $hidden = ['api_key_hash'];

    public static function findByApiKey(string $key): ?self
    {
        return static::query()->where('api_key_hash', ApiKey::hash($key))->first();
    }

    /** @return HasMany<Voucher, $this> */
    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }
}
