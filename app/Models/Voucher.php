<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VoucherState;
use App\Enums\VoucherStatus;
use App\Exceptions\Voucher\VoucherBlockedException;
use App\Exceptions\Voucher\VoucherDepletedException;
use App\Exceptions\Voucher\VoucherExpiredException;
use App\Exceptions\Voucher\VoucherNotFoundException;
use App\Support\VoucherCode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_id
 * @property string $code
 * @property int $initial_amount_cents
 * @property int $balance_cents
 * @property VoucherStatus $status
 * @property ?CarbonImmutable $expires_at
 * @property ?CarbonImmutable $blocked_at
 * @property ?string $blocked_reason
 * @property-read Carbon $created_at
 * @property-read Carbon $updated_at
 */
class Voucher extends Model
{
    protected $fillable = [
        'shop_id', 'code', 'initial_amount_cents', 'balance_cents',
        'status', 'expires_at', 'blocked_at', 'blocked_reason',
    ];

    protected function casts(): array
    {
        return [
            'initial_amount_cents' => 'integer',
            'balance_cents' => 'integer',
            'status' => VoucherStatus::class,
            'expires_at' => 'immutable_datetime',
            'blocked_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /** @return HasMany<VoucherTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(VoucherTransaction::class)->orderBy('id'); // id je v rámci poukážky monotónne (zámok), created_at nemusí byť
    }

    /**
     * Jediný vstupný bod pre vyhľadanie poukážky – vždy v rámci obchodu.
     * Poukážka iného obchodu sa správa rovnako ako neexistujúca (žiadny únik informácie).
     */
    public static function findForShopOrFail(Shop $shop, string $code, bool $lock = false): self
    {
        $code = VoucherCode::normalize($code);

        // Kód mimo formátu v DB byť nemôže (CHECK). Odmietnuť ho pred dotazom je lacnejšie a hlavne
        // bezpečné: neplatné UTF-8 by PostgreSQL v `WHERE code = ?` odmietol chybou 22021 → 500.
        if (preg_match(VoucherCode::PATTERN, $code) !== 1) {
            throw new VoucherNotFoundException;
        }

        return static::query()
            ->whereBelongsTo($shop)
            ->where('code', $code)
            ->when($lock, fn (Builder $q) => $q->lockForUpdate())
            ->first() ?? throw new VoucherNotFoundException;
    }

    /**
     * SQL obdoba state() s rovnakou prioritou (blokovaná > expirovaná > vyčerpaná > aktívna),
     * aby filter v zozname vždy sedel so stavom v odpovedi.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInState(Builder $query, VoucherState $state, ?CarbonInterface $at = null): void
    {
        $at ??= now();

        if ($state === VoucherState::Blocked) {
            $query->where('status', VoucherStatus::Blocked);

            return;
        }

        $query->where('status', VoucherStatus::Active);

        if ($state === VoucherState::Expired) {
            $query->where('expires_at', '<=', $at);

            return;
        }

        $query->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $at))
            ->where('balance_cents', $state === VoucherState::Depleted ? '=' : '>', 0);
    }

    public function isBlocked(): bool
    {
        return $this->status === VoucherStatus::Blocked;
    }

    public function isExpired(?CarbonInterface $at = null): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo($at ?? now());
    }

    public function state(): VoucherState
    {
        return match (true) {
            $this->isBlocked() => VoucherState::Blocked,
            $this->isExpired() => VoucherState::Expired,
            $this->balance_cents <= 0 => VoucherState::Depleted,
            default => VoucherState::Active,
        };
    }

    public function isUsable(): bool
    {
        return $this->state() === VoucherState::Active;
    }

    /** Poradie kontrol = poradie, v akom je chyba pre pokladňu najužitočnejšia. */
    public function assertRedeemable(): void
    {
        match ($this->state()) {
            VoucherState::Blocked => throw new VoucherBlockedException,
            VoucherState::Expired => throw new VoucherExpiredException,
            VoucherState::Depleted => throw new VoucherDepletedException,
            VoucherState::Active => null,
        };
    }
}
