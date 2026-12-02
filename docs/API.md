# API – kompletná referencia

← [späť na README](../README.md)

Základná URL: `http://localhost:8000/api/v1`

**Autentifikácia:** každý obchod má vlastný API kľúč, ktorý sa posiela v hlavičke
`Authorization: Bearer <kľúč>` alebo `X-Api-Key: <kľúč>`. Obchod sa určuje **výhradne z kľúča** – nikdy z URL ani tela požiadavky.

**Sumy:** v požiadavkách číslo alebo reťazec v EUR s max. 2 desatinnými miestami (`50`, `24.5`, `"24.50"`). V odpovediach vždy **reťazec** `"24.50"` (aby klient nedostal float). V databáze celé centy.

**Kód poukážky** je nezávislý od veľkosti písmen a medzier (`gift-demo-aaaa` = `GIFT-DEMO-AAAA`).

Pre pohodlie v príkladoch:

```bash
export KEY=shp_demo_obchod_a_local_only_0000000000000
```

## Prehľad

| Metóda | Endpoint | Kto | Popis |
|---|---|---|---|
| GET | `/merchant/vouchers` | obchodník | zoznam (filter podľa stavu, stránkovanie) |
| POST | `/merchant/vouchers` | obchodník | vytvorenie poukážky |
| GET | `/merchant/vouchers/{code}` | obchodník | detail + história použitia |
| POST | `/merchant/vouchers/{code}/block` | obchodník | zablokovanie (idempotentné) |
| POST | `/merchant/vouchers/{code}/unblock` | obchodník | odblokovanie (idempotentné) |
| POST | `/pos/vouchers/redeem` | pokladňa | uplatnenie na objednávku |
| POST | `/pos/vouchers/refund` | pokladňa | vrátenie pri zrušení objednávky |
| GET | `/{obchod}/poukazka` (web) | zákazník | formulár na overenie zostatku |

## POST `/merchant/vouchers` – vytvorenie

| Pole | | |
|---|---|---|
| `amount` | povinné | 0.01 – 10 000.00 |
| `expires_at` | voliteľné | ISO 8601 dátum (`2027-12-31`) alebo dátum s časom (`2027-12-31T18:00:00+01:00`), v budúcnosti, najviac o 10 rokov. Samotný dátum = platí **celý ten deň** do 23:59:59 Europe/Bratislava. Relatívne výrazy (`tomorrow`) sú odmietnuté. |
| `code` | voliteľné | vlastný kód (`A-Z`, `0-9`, `-`, 8–32 znakov), unikátny v rámci obchodu. Bez neho sa vygeneruje `GIFT-XXXX-XXXX`. |

```bash
curl -s -X POST http://localhost:8000/api/v1/merchant/vouchers \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"amount":"50.00","expires_at":"2027-12-31","code":"VIANOCE-2026"}'
```

`201 Created`

```json
{
  "data": {
    "code": "VIANOCE-2026",
    "status": "active",
    "state": "active",
    "is_usable": true,
    "currency": "EUR",
    "initial_amount": "50.00",
    "balance": "50.00",
    "expires_at": "2027-12-31T22:59:59+00:00",
    "blocked_at": null,
    "blocked_reason": null,
    "created_at": "2026-12-02T10:19:21+00:00",
    "transactions": [
      { "id": 57, "type": "issue", "amount": "50.00", "balance_after": "50.00",
        "order_number": null, "order_amount": null, "reference": null, "note": null,
        "created_at": "2026-12-02T10:19:21+00:00" }
    ]
  }
}
```

`status` je uložený stav (`active` / `blocked`), `state` je vypočítaný (`active` / `depleted` / `expired` / `blocked`) a `is_usable` hovorí, či sa dá práve teraz uplatniť.

## GET `/merchant/vouchers` – zoznam

| Parameter | |
|---|---|
| `state` | voliteľný filter: `active` / `depleted` / `expired` / `blocked` (rovnaký vypočítaný stav ako v detaile) |
| `per_page` | 1–100, predvolene 25 |
| `page` | strana od 1 |

```bash
curl -s "http://localhost:8000/api/v1/merchant/vouchers?state=active&per_page=10" \
  -H "Authorization: Bearer $KEY" -H "Accept: application/json"
```

`200 OK` – najnovšie poukážky prvé, rovnaký tvar ako detail, ale **bez `transactions`** (história je v detaile), plus štandardné Laravel `links` a `meta` (`current_page`, `last_page`, `per_page`, `total`).

## GET `/merchant/vouchers/{code}` – detail a história

```bash
curl -s http://localhost:8000/api/v1/merchant/vouchers/VIANOCE-2026 \
  -H "Authorization: Bearer $KEY" -H "Accept: application/json"
```

`200 OK` – rovnaký tvar ako vyššie, `transactions` je chronologický ledger: **kedy** (`created_at`), **na ktorú objednávku** (`order_number`), koľko sa strhlo/vrátilo, zostatok po operácii a pri refunde `reference` zo storna pokladne:

```json
"transactions": [
  { "id": 57, "type": "issue",  "amount": "50.00", "balance_after": "50.00", "order_number": null,       "order_amount": null,    "reference": null,          "created_at": "2026-12-02T10:19:21+00:00" },
  { "id": 58, "type": "redeem", "amount": "50.00", "balance_after": "0.00",  "order_number": "OBJ-1001", "order_amount": "80.00", "reference": null,          "created_at": "2026-12-02T10:19:21+00:00" },
  { "id": 59, "type": "refund", "amount": "20.00", "balance_after": "20.00", "order_number": "OBJ-1001", "order_amount": null,    "reference": "STORNO-1001", "created_at": "2026-12-02T10:19:21+00:00" }
]
```

## POST `/merchant/vouchers/{code}/block` – zablokovanie

Voliteľne `reason`. Opakované volanie je bezpečné (nemení `blocked_at` ani dôvod).

```bash
curl -s -X POST http://localhost:8000/api/v1/merchant/vouchers/VIANOCE-2026/block \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"reason":"Zákazník stratil kartičku"}'
```

`200 OK` – detail poukážky so `"status": "blocked"`, `"is_usable": false`.

## POST `/merchant/vouchers/{code}/unblock` – odblokovanie

```bash
curl -s -X POST http://localhost:8000/api/v1/merchant/vouchers/VIANOCE-2026/unblock \
  -H "Authorization: Bearer $KEY" -H "Accept: application/json"
```

`200 OK` – detail so `"status": "active"`, `blocked_at` a `blocked_reason` sú `null`. Odblokovanie aktívnej poukážky nič nezmení. Expiráciu ani zostatok neobnovuje: vyčerpaná poukážka zostane `depleted`.

## POST `/pos/vouchers/redeem` – uplatnenie

| Pole | |
|---|---|
| `code` | kód poukážky |
| `order_number` | číslo objednávky (max. 64 znakov, `A-Z a-z 0-9 _ - / . #`) |
| `amount` | suma objednávky na zaplatenie |

Strhne sa `min(zostatok, amount)`. Ak poukážka nepokryje celú objednávku, `remaining_to_pay` hovorí, koľko musí zákazník doplatiť inak.

```bash
curl -s -X POST http://localhost:8000/api/v1/pos/vouchers/redeem \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"code":"VIANOCE-2026","order_number":"OBJ-1001","amount":"80.00"}'
```

`200 OK`

```json
{
  "data": {
    "code": "VIANOCE-2026",
    "order_number": "OBJ-1001",
    "currency": "EUR",
    "requested_amount": "80.00",
    "deducted_amount": "50.00",
    "remaining_balance": "0.00",
    "remaining_to_pay": "30.00",
    "transaction_id": 58,
    "redeemed_at": "2026-12-02T10:19:21+00:00",
    "idempotent_replay": false
  }
}
```

**Opakovanie požiadavky** (rovnaký kód + objednávka + suma, napr. po timeoute) vráti pôvodný výsledok s `"idempotent_replay": true` a **nič ďalšie nestrhne**. Rovnaká objednávka s inou sumou → `409 order_already_redeemed`.

## POST `/pos/vouchers/refund` – vrátenie pri zrušení objednávky

| Pole | |
|---|---|
| `code` | kód poukážky |
| `order_number` | objednávka, na ktorú bola poukážka uplatnená |
| `amount` | voliteľné – bez neho sa vráti **všetko, čo z tejto objednávky ešte nebolo vrátené** |
| `note` | voliteľná poznámka do ledgeru |
| `reference` | voliteľný idempotentný kľúč (napr. ID storna v pokladni, max. 64 znakov). Odporúčané. |

```bash
curl -s -X POST http://localhost:8000/api/v1/pos/vouchers/refund \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"code":"VIANOCE-2026","order_number":"OBJ-1001","amount":"20.00","reference":"STORNO-1001"}'
```

`200 OK`

```json
{
  "data": {
    "code": "VIANOCE-2026",
    "order_number": "OBJ-1001",
    "currency": "EUR",
    "refunded_amount": "20.00",
    "new_balance": "20.00",
    "still_refundable_for_order": "30.00",
    "transaction_id": 59,
    "refunded_at": "2026-12-02T10:19:21+00:00",
    "reference": "STORNO-1001",
    "idempotent_replay": false
  }
}
```

**Opakovanie s rovnakou `reference`** vráti pôvodný výsledok (`"idempotent_replay": true`) a nič ďalšie nepripíše, aj keď už je objednávka celá vrátená. Rovnaká `reference` s inou sumou alebo objednávkou → `409 refund_reference_conflict` (aj keď tá objednávka poukážku nikdy nepoužila – referencia sa vyhodnocuje ako prvá). Bez `reference` nie je čiastočné vrátenie odolné voči retry (druhé volanie pripíše znova, kým nevyčerpá vrátiteľnú sumu).

## Chyby

Všetky chyby majú tvar `{ "error_code": "...", "message": "..." }`. Pokladňa sa má rozhodovať podľa `error_code`, text správy sa môže zmeniť.

| HTTP | `error_code` | Kedy |
|---|---|---|
| 401 | `unauthenticated` | chýbajúci / neplatný API kľúč |
| 404 | `voucher_not_found` | kód neexistuje **v tomto obchode** (aj keď existuje v inom) |
| 422 | `validation_failed` | neplatný vstup; navyše pole `errors` |
| 422 | `voucher_blocked` | poukážka je zablokovaná |
| 422 | `voucher_expired` | platnosť vypršala |
| 422 | `voucher_depleted` | zostatok je 0 |
| 422 | `voucher_code_taken` | vlastný kód už v obchode existuje (súbeh) |
| 409 | `order_already_redeemed` | objednávka už poukážku použila s inou sumou |
| 409 | `refund_reference_conflict` | `reference` už bola použitá s inou sumou/objednávkou |
| 422 | `order_not_redeemed` | refund objednávky, na ktorú poukážka nebola použitá |
| 422 | `order_already_refunded` | všetko z objednávky už bolo vrátené |
| 422 | `refund_exceeds_redeemed` | refund väčší než zostáva z objednávky |
| 429 | `too_many_requests` | prekročený limit (300/min na obchod, alebo 30 neúspešných prihlásení/min z jednej IP) |
| 500 | `server_error` | neočakávaná chyba (v produkcii bez detailov) |

```bash
curl -s -X POST http://localhost:8000/api/v1/pos/vouchers/redeem \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"code":"VIANOCE-2026","order_number":"OBJ-1002","amount":"5"}'
# {"error_code":"voucher_blocked","message":"Voucher is blocked."}

curl -s http://localhost:8000/api/v1/merchant/vouchers/GIFT-DEMO-AAAA \
  -H "X-Api-Key: shp_demo_obchod_b_local_only_0000000000000" -H "Accept: application/json"
# {"error_code":"voucher_not_found","message":"Voucher not found."}   ← obchod B nevidí poukážku obchodu A
```

## Webový formulár pre zákazníka

`GET /{slug}/poukazka` – formulár, `POST /{slug}/poukazka` – overenie. Zobrazí zostatok (`24,50 €`), pôvodnú hodnotu, platnosť (alebo „Bez časového obmedzenia") a stav (Aktívna / Vyčerpaná / Expirovaná / Zablokovaná). Neznámy kód: „Poukážka s kódom … v tomto obchode neexistuje."

Skúste http://localhost:8000/obchod-a/poukazka s kódom `GIFT-DEMO-AAAA`.
