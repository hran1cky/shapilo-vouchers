<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    #[DataProvider('conversions')]
    public function test_to_cents(mixed $input, ?int $expected): void
    {
        $this->assertSame($expected, Money::tryToCents($input));
    }

    public static function conversions(): array
    {
        return [
            ['50', 5000], [50, 5000], ['24.5', 2450], [24.5, 2450], ['0.01', 1],
            [0.1 + 0.2, null], // 0.30000000000000004 – float chyba sa neprepašuje
            [19.99, 1999], ['19.99', 1999], ['1.999', null], ['-1', null], ['1e3', null],
            ['', null], [null, null], ['12,50', null], [true, null],
        ];
    }

    public function test_format(): void
    {
        $this->assertSame('24.50', Money::format(2450));
        $this->assertSame('0.05', Money::format(5));
        $this->assertSame("1\u{00A0}234,50\u{00A0}€", Money::formatSk(123450));
    }
}
