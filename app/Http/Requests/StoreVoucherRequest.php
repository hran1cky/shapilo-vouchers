<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Rules\MoneyAmount;
use App\Support\Money;
use App\Support\VoucherCode;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;
use Throwable;

final class StoreVoucherRequest extends ShopApiRequest
{
    // Iba ISO 8601: "2027-12-31" alebo "2027-12-31T18:00:00+01:00". Relatívne výrazy ("tomorrow", "+1 week")
    // by uložili dátum závislý od času požiadavky.
    private const ISO_DATE = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/';

    private const MAX_VALIDITY_YEARS = 10;

    private ?CarbonImmutable $parsedExpiresAt = null;

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');

        if (is_string($code) && $code !== '') {
            $this->merge(['code' => VoucherCode::normalize($code)]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'amount' => ['required', new MoneyAmount(config()->integer('vouchers.max_voucher_amount_cents'))],
            'expires_at' => ['nullable', 'string', 'regex:'.self::ISO_DATE],
            'code' => [
                'nullable', 'string', 'regex:'.VoucherCode::PATTERN,
                Rule::unique('vouchers', 'code')->where('shop_id', $this->shop()->id),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function messages(): array
    {
        return [
            'expires_at.regex' => 'The expiration must be an ISO 8601 date (2027-12-31) or date-time (2027-12-31T18:00:00+01:00).',
            'code.regex' => 'The code may contain only letters, digits and dashes (8–32 characters).',
            'code.unique' => 'This code is already used in your shop.',
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('expires_at') || ! $this->filled('expires_at')) {
                return;
            }

            try {
                $expiresAt = $this->expiresAt();
            } catch (Throwable) {
                $validator->errors()->add('expires_at', 'The expiration is not a valid date.');

                return;
            }

            if ($expiresAt === null) {
                return;
            }

            if ($expiresAt->isPast()) {
                $validator->errors()->add('expires_at', 'The expiration must be in the future.');
            } elseif ($expiresAt->greaterThan(now()->addYears(self::MAX_VALIDITY_YEARS))) {
                $validator->errors()->add('expires_at', 'The expiration may be at most '.self::MAX_VALIDITY_YEARS.' years in the future.');
            }
        }];
    }

    public function amountCents(): int
    {
        return Money::toCents($this->input('amount'));
    }

    /**
     * "2026-12-31" = platí celý posledný deň (do 23:59:59 miestneho času).
     * Dátum s časom/zónou sa berie presne.
     */
    public function expiresAt(): ?CarbonImmutable
    {
        $raw = $this->input('expires_at');

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        if ($this->parsedExpiresAt !== null) {
            return $this->parsedExpiresAt;
        }

        $tz = config()->string('vouchers.display_timezone');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw, $tz);
            // createFromFormat potichu pretečie (2027-02-31 → 3. marca) – to nechceme.
            if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $raw) {
                throw new InvalidArgumentException('Invalid date.');
            }
            $parsed = $date->endOfDay();
        } else {
            $parsed = CarbonImmutable::parse($raw, $tz);
            // Aj parse() potichu pretečie (2027-02-31T12:00 → 3. marca, T24:00 → ďalší deň).
            if ($parsed->format('Y-m-d') !== substr($raw, 0, 10)) {
                throw new InvalidArgumentException('Invalid date.');
            }
        }

        return $this->parsedExpiresAt = $parsed->utc();
    }

    public function customCode(): ?string
    {
        $code = $this->validated('code');

        return is_string($code) && $code !== '' ? $code : null;
    }
}
