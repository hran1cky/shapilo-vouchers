<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TransactionType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int $voucher_id
 * @property int $shop_id
 * @property TransactionType $type
 * @property int $amount_cents
 * @property int $balance_after_cents
 * @property ?string $order_number
 * @property ?int $order_amount_cents
 * @property ?string $reference
 * @property ?string $note
 * @property-read CarbonImmutable $created_at
 *
 * Nemenný záznam v ledgeri. Zostatok poukážky je vždy odvoditeľný z týchto záznamov.
 */
class VoucherTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'voucher_id', 'shop_id', 'type', 'amount_cents', 'balance_after_cents',
        'order_number', 'order_amount_cents', 'reference', 'note',
    ];

    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'amount_cents' => 'integer',
            'balance_after_cents' => 'integer',
            'order_amount_cents' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        // Aplikačná poistka; v DB to isto stráži trigger.
        static::updating(fn () => throw new LogicException('Voucher transactions are immutable.'));
        static::deleting(fn () => throw new LogicException('Voucher transactions are immutable.'));
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }
}
