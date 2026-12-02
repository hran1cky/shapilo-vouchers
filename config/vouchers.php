<?php

return [
    'currency' => 'EUR',

    // Časové pásmo, v ktorom interpretujeme dátum platnosti bez času a zobrazujeme dátumy zákazníkovi.
    'display_timezone' => env('VOUCHERS_DISPLAY_TIMEZONE', 'Europe/Bratislava'),

    // Horné limity chránia pred preklepmi (5000 namiesto 50.00) aj zneužitím.
    'max_voucher_amount_cents' => (int) env('VOUCHERS_MAX_AMOUNT_CENTS', 1_000_000),   // 10 000 €
    'max_order_amount_cents' => (int) env('VOUCHERS_MAX_ORDER_CENTS', 100_000_000),    // 1 000 000 €

    'code_prefix' => 'GIFT',

    // Za reverse proxy: čiarkou oddelené CIDR (nie "*", ak je aplikácia dostupná aj priamo). Prázdne = nedôverovať.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Limit volaní API na jeden obchod za minútu.
    'api_rate_limit_per_minute' => (int) env('VOUCHERS_API_RATE_LIMIT', 300),

    // Max. neúspešných pokusov o autentifikáciu API z jednej IP za minútu.
    'api_auth_failures_per_minute' => (int) env('VOUCHERS_API_AUTH_FAILURES', 30),

    // Verejný formulár: proti hádaniu kódov. Na IP za minútu a na obchod za hodinu (botnet/rotácia IP).
    'lookup_per_ip_per_minute' => (int) env('VOUCHERS_LOOKUP_PER_IP', 30),
    'lookup_per_shop_per_hour' => (int) env('VOUCHERS_LOOKUP_PER_SHOP', 1000),
];
