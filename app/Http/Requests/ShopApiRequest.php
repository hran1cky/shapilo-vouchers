<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Http\Middleware\AuthenticateShop;
use App\Models\Shop;
use Illuminate\Foundation\Http\FormRequest;
use LogicException;

abstract class ShopApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->attributes->get(AuthenticateShop::ATTRIBUTE) instanceof Shop;
    }

    public function shop(): Shop
    {
        $shop = $this->attributes->get(AuthenticateShop::ATTRIBUTE);

        return $shop instanceof Shop
            ? $shop
            : throw new LogicException('ShopApiRequest used on a route without the auth.shop middleware.');
    }

    public function validatedString(string $key): string
    {
        $value = $this->validated($key);

        return is_string($value) ? $value : throw new LogicException("Validated field {$key} is not a string.");
    }

    /** @return array<int, string> */
    protected function orderNumberRules(): array
    {
        return ['required', 'string', 'max:64', 'regex:/^[\w\-\/.#]+$/u'];
    }
}
