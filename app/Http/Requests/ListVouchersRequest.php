<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\VoucherState;
use Illuminate\Validation\Rule;

final class ListVouchersRequest extends ShopApiRequest
{
    public const MAX_PER_PAGE = 100;

    private const DEFAULT_PER_PAGE = 25;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'state' => ['nullable', Rule::enum(VoucherState::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function state(): ?VoucherState
    {
        $state = $this->validated('state');

        return is_string($state) ? VoucherState::from($state) : null;
    }

    public function perPage(): int
    {
        $perPage = $this->validated('per_page');

        return is_numeric($perPage) ? (int) $perPage : self::DEFAULT_PER_PAGE;
    }
}
