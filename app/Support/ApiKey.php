<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

final class ApiKey
{
    public const PREFIX = 'shp_';

    public static function generate(): string
    {
        return self::PREFIX.Str::random(40);
    }

    /**
     * Kľúč má ~238 bitov entropie, takže stačí rýchly SHA-256 (bcrypt by bol zbytočne
     * pomalý pri každej požiadavke a neumožnil by vyhľadanie podľa indexu).
     */
    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    public static function displayPrefix(string $key): string
    {
        return substr($key, 0, 10);
    }
}
