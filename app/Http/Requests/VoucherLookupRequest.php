<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class VoucherLookupRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['code' => ['required', 'string', 'max:64']];
    }

    /** Pri chybe validácie späť na formulár daného obchodu (nespoliehame sa na Referer). */
    protected function getRedirectUrl(): string
    {
        return route('voucher.lookup', $this->route('shop'));
    }

    /** @return array<string, mixed> */
    public function messages(): array
    {
        return [
            'code.required' => 'Zadajte kód poukážky.',
            'code.max' => 'Kód poukážky je príliš dlhý.',
        ];
    }
}
