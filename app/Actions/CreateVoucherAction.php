<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\TransactionType;
use App\Enums\VoucherStatus;
use App\Exceptions\Voucher\VoucherCodeTakenException;
use App\Models\Shop;
use App\Models\Voucher;
use App\Support\VoucherCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CreateVoucherAction
{
    private const MAX_GENERATE_ATTEMPTS = 5;

    public function execute(Shop $shop, int $amountCents, ?CarbonImmutable $expiresAt = null, ?string $code = null): Voucher
    {
        if ($code !== null) {
            try {
                return $this->create($shop, VoucherCode::normalize($code), $amountCents, $expiresAt);
            } catch (UniqueConstraintViolationException) {
                // Súbeh dvoch požiadaviek s rovnakým vlastným kódom – validácia to nestihla zachytiť.
                throw new VoucherCodeTakenException;
            }
        }

        // Kolízia je pri 31^8 kombináciách extrémne nepravdepodobná, ale nespoliehame sa na náhodu:
        // rozhoduje unikátny index (shop_id, code) a pri kolízii skúsime nový kód.
        for ($attempt = 1; $attempt <= self::MAX_GENERATE_ATTEMPTS; $attempt++) {
            try {
                return $this->create($shop, VoucherCode::generate(), $amountCents, $expiresAt);
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        throw new RuntimeException('Could not generate a unique voucher code.');
    }

    private function create(Shop $shop, string $code, int $amountCents, ?CarbonImmutable $expiresAt): Voucher
    {
        return DB::transaction(function () use ($shop, $code, $amountCents, $expiresAt) {
            $voucher = Voucher::create([
                'shop_id' => $shop->id,
                'code' => $code,
                'initial_amount_cents' => $amountCents,
                'balance_cents' => $amountCents,
                'status' => VoucherStatus::Active,
                'expires_at' => $expiresAt,
            ]);

            $voucher->transactions()->create([
                'shop_id' => $shop->id,
                'type' => TransactionType::Issue,
                'amount_cents' => $amountCents,
                'balance_after_cents' => $amountCents,
            ]);

            return $voucher;
        });
    }
}
