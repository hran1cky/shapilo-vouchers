<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Money;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Kladná suma v EUR s najviac 2 desatinnými miestami a horným limitom. */
final class MoneyAmount implements ValidationRule
{
    public function __construct(private readonly int $maxCents) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $cents = Money::tryToCents($value);

        if ($cents === null) {
            $fail('The :attribute must be a positive amount with at most 2 decimal places (e.g. 24.50).');
        } elseif ($cents <= 0) {
            $fail('The :attribute must be greater than 0.');
        } elseif ($cents > $this->maxCents) {
            $fail('The :attribute may not be greater than '.Money::format($this->maxCents).'.');
        }
    }
}
