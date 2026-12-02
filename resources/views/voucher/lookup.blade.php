@php
    use App\Enums\VoucherState;
    use App\Support\Money;
    $tz = config('vouchers.display_timezone');
@endphp
<!DOCTYPE html>
<html lang="sk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Zostatok darčekovej poukážky – {{ $shop->name }}</title>
    <style>
        :root { --fg:#1d1d1f; --muted:#6e6e73; --line:#d2d2d7; --bg:#f5f5f7; --accent:#0a66c2; }
        * { box-sizing: border-box; }
        body { margin:0; font:16px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; color:var(--fg); background:var(--bg); }
        main { max-width:440px; margin:48px auto; padding:0 16px; }
        .card { background:#fff; border:1px solid var(--line); border-radius:12px; padding:24px; margin-bottom:16px; }
        h1 { font-size:1.25rem; margin:0 0 4px; }
        p.shop { margin:0 0 20px; color:var(--muted); }
        label { display:block; font-weight:600; margin-bottom:6px; }
        input { width:100%; padding:10px 12px; font:inherit; font-family:ui-monospace, monospace; letter-spacing:.05em; text-transform:uppercase; border:1px solid var(--line); border-radius:8px; }
        input:focus { outline:2px solid var(--accent); outline-offset:1px; }
        button { margin-top:12px; width:100%; padding:10px; font:inherit; font-weight:600; color:#fff; background:var(--accent); border:0; border-radius:8px; cursor:pointer; }
        .error { color:#b3261e; margin:8px 0 0; }
        .alert { background:#fdecea; border-color:#f5c2bd; color:#8c1d18; }
        dl { display:grid; grid-template-columns:auto 1fr; gap:8px 16px; margin:16px 0 0; }
        dt { color:var(--muted); } dd { margin:0; text-align:right; font-weight:600; }
        .balance { font-size:2rem; font-weight:700; margin:4px 0 0; }
        .badge { display:inline-block; padding:2px 10px; border-radius:999px; font-size:.85rem; font-weight:600; }
        .badge-active { background:#e3f4e8; color:#1b6b34; }
        .badge-depleted { background:#eee; color:#555; }
        .badge-expired { background:#fff3d6; color:#7a5300; }
        .badge-blocked { background:#fdecea; color:#8c1d18; }
        code { font-family:ui-monospace, monospace; }
    </style>
</head>
<body>
<main>
    <div class="card">
        <h1>Zostatok darčekovej poukážky</h1>
        <p class="shop">{{ $shop->name }}</p>

        <form method="POST" action="{{ route('voucher.lookup.submit', $shop) }}" novalidate>
            @csrf
            <label for="code">Kód poukážky</label>
            <input id="code" name="code" value="{{ old('code', $code) }}" placeholder="GIFT-XXXX-XXXX"
                   autocomplete="off" autocapitalize="characters" spellcheck="false" required maxlength="64">
            @error('code') <p class="error" role="alert">{{ $message }}</p> @enderror
            <button type="submit">Overiť zostatok</button>
        </form>
    </div>

    @if ($notFound)
        <div class="card alert" role="alert">
            Poukážka s kódom <code>{{ $code }}</code> v tomto obchode neexistuje. Skontrolujte, prosím, či ste kód zadali správne.
        </div>
    @endif

    @if ($voucher)
        @php $state = $voucher->state(); @endphp
        <div class="card" aria-live="polite">
            <span class="badge badge-{{ $state->value }}">{{ $state->label() }}</span>
            <p class="balance">{{ Money::formatSk($voucher->balance_cents) }}</p>
            <dl>
                <dt>Kód</dt>
                <dd><code>{{ $voucher->code }}</code></dd>
                <dt>Pôvodná hodnota</dt>
                <dd>{{ Money::formatSk($voucher->initial_amount_cents) }}</dd>
                <dt>Platnosť</dt>
                <dd>
                    @if ($voucher->expires_at)
                        {{ $state === VoucherState::Expired ? 'Platnosť vypršala' : 'do' }}
                        {{ $voucher->expires_at->setTimezone($tz)->format('j. n. Y H:i') }}
                    @else
                        Bez časového obmedzenia
                    @endif
                </dd>
            </dl>
            @if ($state === VoucherState::Blocked)
                <p class="error">Poukážka bola zablokovaná. Pre viac informácií kontaktujte obchod.</p>
            @endif
        </div>
    @endif
</main>
</body>
</html>
