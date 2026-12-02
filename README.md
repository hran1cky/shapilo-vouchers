# Shapilo – darčekové poukážky

Malé API a webový formulár pre darčekové poukážky na multi-tenant platforme (veľa obchodov v jednej aplikácii a jednej databáze).

**Stack:** PHP 8.4 (kompatibilné s 8.3+), Laravel 12, PostgreSQL 16, Docker Compose.

## TL;DR

- **Spustenie:** `make up` → http://localhost:8000/obchod-a/poukazka (kód `GIFT-DEMO-AAAA`). API kľúče demo obchodov sú v [sekcii 1](#demo-obchody), curl príklady v [sekcii 2](#2-api).
- **Hotové:** obchodník vytvára, vypisuje (filter podľa stavu, stránkovanie), zobrazuje s históriou, blokuje a odblokuje poukážky; pokladňa uplatňuje a vracia sumy; zákazník overuje zostatok na `/{obchod}/poukazka`.
- **Peniaze:** celé centy, nemenný ledger (append-only aj na úrovni DB triggera), `SELECT … FOR UPDATE` proti dvojitému míňaniu – overené skriptom s 20 paralelnými požiadavkami.
- **Retry pokladne je bezpečný:** uplatnenie je idempotentné cez číslo objednávky, vrátenie cez voliteľnú `reference`.
- **Multi-tenancy:** obchod iba z API kľúča, poukážka iného obchodu je `404` ako neexistujúca.
- **Kvalita:** `make check` = Pint + Larastan (level max) + 154 testov proti PostgreSQL; to isté beží v GitHub Actions (`.github/workflows/ci.yml`).

---

## 1. Ako to spustiť

Potrebujete iba Docker.

```bash
docker compose up -d --build
```

(alebo `make up`, ktorý navyše počká, kým aplikácia odpovie)

Pri štarte kontajner sám: skopíruje `.env.example` → `.env`, nainštaluje Composer závislosti, vygeneruje `APP_KEY`, spustí migrácie a **seeder s dvomi demo obchodmi**.

| | |
|---|---|
| Aplikácia | http://localhost:8000 |
| Formulár obchodu A | http://localhost:8000/obchod-a/poukazka |
| Formulár obchodu B | http://localhost:8000/obchod-b/poukazka |
| PostgreSQL (z hosta) | `localhost:5433`, user `vouchers` / heslo `secret` |

### Demo obchody

Seeder je idempotentný a v lokálnom prostredí používa **pevné** API kľúče, aby príklady nižšie fungovali bez kopírovania z logov (v produkcii sa demo seeder nespustí vôbec):

| Obchod | Slug | API kľúč | Demo poukážka (50 €) |
|---|---|---|---|
| Demo Obchod A | `obchod-a` | `shp_demo_obchod_a_local_only_0000000000000` | `GIFT-DEMO-AAAA` |
| Demo Obchod B | `obchod-b` | `shp_demo_obchod_b_local_only_0000000000000` | `GIFT-DEMO-BBBB` |

Tabuľku vypíše aj `docker compose logs app`.

### Nový testovací obchod

```bash
docker compose exec app php artisan shop:create "Kvetinárstvo Ruža"
```

```
Obchod „Kvetinárstvo Ruža“ vytvorený (id 3).
  Formulár:  http://localhost:8000/kvetinarstvo-ruza/poukazka
  API kľúč:  shp_lKNKtgnRYzPW5sksHOlKVxUYq1Nnba2q3kAHPEYM
  Kľúč si uložte – v databáze je iba jeho hash a znova ho nezobrazíme.
```

Voliteľne `--slug=ruza`.

### Testy

```bash
docker compose exec app php artisan test
```

Testy bežia proti **PostgreSQL** (samostatná databáza `vouchers_test`, vytvorí ju init skript), nie SQLite – CHECK constrainty, partial unique index, trigger a `FOR UPDATE` sa správajú len v skutočnom Postgres. Aktuálne: **154 testov, 610 asercií**.

Statická analýza (Larastan / PHPStan na najprísnejšej úrovni `max`, bez výnimiek a baseline):

```bash
make analyse
```

Všetko naraz – Pint, Larastan, testy (to isté beží v GitHub Actions, `.github/workflows/ci.yml`):

```bash
make check
```

Test súbehu (20 paralelných HTTP požiadaviek na jednu poukážku):

```bash
./scripts/concurrency-check.sh
```

```
Poukážka: GIFT-XHZZ-YR27 (50.00 €)
   5 200
  15 422
Zostatok: 0.00 €, počet uplatnení: 5, strhnuté spolu: 50.00 €
```

Pre kontrolu som zámok dočasne vypol – tá istá 50 € poukážka potom „zaplatila" **170 €** (17 úspešných uplatnení). Preto je zámok v kóde a skript je v repozitári.

---

## 2. API

Základná URL: `http://localhost:8000/api/v1`

**Autentifikácia:** každý obchod má vlastný API kľúč, ktorý sa posiela v hlavičke
`Authorization: Bearer <kľúč>` alebo `X-Api-Key: <kľúč>`. Obchod sa určuje **výhradne z kľúča** – nikdy z URL ani tela požiadavky.

**Sumy:** v požiadavkách číslo alebo reťazec v EUR s max. 2 desatinnými miestami (`50`, `24.5`, `"24.50"`). V odpovediach vždy **reťazec** `"24.50"` (aby klient nedostal float). V databáze celé centy.

**Kód poukážky** je nezávislý od veľkosti písmen a medzier (`gift-demo-aaaa` = `GIFT-DEMO-AAAA`).

Pre pohodlie v príkladoch:

```bash
export KEY=shp_demo_obchod_a_local_only_0000000000000
```

### Prehľad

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

### POST `/merchant/vouchers` – vytvorenie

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

### GET `/merchant/vouchers` – zoznam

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

### GET `/merchant/vouchers/{code}` – detail a história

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

### POST `/merchant/vouchers/{code}/block` – zablokovanie

Voliteľne `reason`. Opakované volanie je bezpečné (nemení `blocked_at` ani dôvod).

```bash
curl -s -X POST http://localhost:8000/api/v1/merchant/vouchers/VIANOCE-2026/block \
  -H "Authorization: Bearer $KEY" -H "Content-Type: application/json" -H "Accept: application/json" \
  -d '{"reason":"Zákazník stratil kartičku"}'
```

`200 OK` – detail poukážky so `"status": "blocked"`, `"is_usable": false`.

### POST `/merchant/vouchers/{code}/unblock` – odblokovanie

```bash
curl -s -X POST http://localhost:8000/api/v1/merchant/vouchers/VIANOCE-2026/unblock \
  -H "Authorization: Bearer $KEY" -H "Accept: application/json"
```

`200 OK` – detail so `"status": "active"`, `blocked_at` a `blocked_reason` sú `null`. Odblokovanie aktívnej poukážky nič nezmení. Expiráciu ani zostatok neobnovuje: vyčerpaná poukážka zostane `depleted`.

### POST `/pos/vouchers/redeem` – uplatnenie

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

### POST `/pos/vouchers/refund` – vrátenie pri zrušení objednávky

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

### Chyby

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

### Webový formulár pre zákazníka

`GET /{slug}/poukazka` – formulár, `POST /{slug}/poukazka` – overenie. Zobrazí zostatok (`24,50 €`), pôvodnú hodnotu, platnosť (alebo „Bez časového obmedzenia") a stav (Aktívna / Vyčerpaná / Expirovaná / Zablokovaná). Neznámy kód: „Poukážka s kódom … v tomto obchode neexistuje."

Skúste http://localhost:8000/obchod-a/poukazka s kódom `GIFT-DEMO-AAAA`.

---

## 3. Moje rozhodnutia

### Peniaze a dáta

- **Sumy v centoch (`bigint`)**, na vstupe a výstupe desatinné EUR. Prevod v `App\Support\Money` ide cez reťazce, nie floaty (`0.1 + 0.2` je odmietnuté, nie zaokrúhlené). V JSON vraciam sumy ako reťazce `"24.50"`, aby si ich klient nepokazil parsovaním na float.
- **Nemenný ledger `voucher_transactions`** (`issue` / `redeem` / `refund`) so `balance_after_cents`. `vouchers.balance_cents` je len rýchly cache – v každom okamihu sa dá z ledgeru odvodiť a overiť. Nemennosť nestráži iba model, ale aj **Postgres trigger**, ktorý zakáže `UPDATE` a `DELETE` – ani ručný SQL zásah ani budúci bug históriu neprepíše.
- **Invarianty aj v databáze:** `CHECK (balance_cents BETWEEN 0 AND initial_amount_cents)`, kladné sumy, povolené hodnoty `status`/`type`, tvar záznamov (issue bez objednávky a najviac jeden na poukážku; redeem má sumu objednávky a strhnuté ≤ suma objednávky), `status = blocked` ⇔ `blocked_at` vyplnené, kód iba veľkými písmenami. Aplikácia je prvá obrana, databáza posledná.
- **Ledger záznam nemôže patriť inému obchodu než jeho poukážka** – kompozitný FK `(voucher_id, shop_id) → vouchers(id, shop_id)`. Denormalizovaný `shop_id` tak nikdy nezačne „klamať" v reportoch.
- **Poradie histórie podľa `id`**, nie `created_at` – v rámci poukážky je `id` monotónne vďaka zámku. Refund nikdy potichu neoreže zostatok: keby sa to niekedy stalo, je to `LogicException` a rollback, nie nesúlad s ledgerom.
- **Do ledgeru ukladám aj sumu objednávky** (`order_amount_cents`) – obchodník vidí „objednávka 80 €, poukážka pokryla 50 €" a umožňuje to idempotentné opakovanie (nižšie).

### Súbeh a idempotencia

- **`SELECT … FOR UPDATE`** na riadku poukážky v `DB::transaction()` pri redeem, refund aj block. Overené testom s 20 paralelnými požiadavkami – bez zámku poukážka za 50 € zaplatila 170 €.
- **Idempotencia redeem cez `(poukážka, order_number)`**: pokladňa volá API cez internet a po timeoute pošle požiadavku znova. Rovnaká objednávka + rovnaká suma = vrátim pôvodný výsledok (`idempotent_replay: true`), nič sa nestrhne dvakrát. Rovnaká objednávka s inou sumou = `409`, lebo to je skôr chyba pokladne než retry. Garantuje to aj **partial unique index** `(voucher_id, order_number) WHERE type = 'redeem'`. Zvolil som to namiesto hlavičky `Idempotency-Key`, lebo číslo objednávky je prirodzený kľúč, ktorý pokladňa už má – nemusí nič generovať ani ukladať.
- **Refund sa počíta per objednávka:** `vrátiteľné = Σ redeem − Σ refund` pre daný `order_number`. Nedá sa vrátiť viac, než sa na tú objednávku strhlo, ani tú istú zrušenú objednávku vrátiť dvakrát, ani refundovať objednávku, ktorá poukážku nepoužila. Čiastočné refundy fungujú (čiastočné storno).
- **Refund je idempotentný cez voliteľnú `reference`** (partial unique index `(voucher_id, reference)`), lebo retry čiastočného storna by inak pripísal peniaze dvakrát.
- **Refund je povolený aj na zablokovanú/expirovanú poukážku.** Zrušenie objednávky je fakt, ktorý musí byť zaznamenaný – inak by peniaze zákazníka zmizli. Či ich obchodník potom zákazníkovi vydá inak, je jeho obchodné rozhodnutie; blokácia aj expirácia naďalej bránia ďalšiemu míňaniu.

### Multi-tenancy a bezpečnosť

- **Obchod sa určuje iba z API kľúča** (middleware `AuthenticateShop`) a všetky dotazy idú cez jediný vstupný bod `Voucher::findForShopOrFail($shop, $code)`. Poukážka iného obchodu vracia `404` rovnako ako neexistujúca – útočník sa nedozvie ani to, že kód niekde existuje.
- **Kód je unikátny v rámci obchodu**, nie globálne (`UNIQUE (shop_id, code)`). Dva obchody môžu mať `VIANOCE-2026` a nikdy sa nepomiešajú – testované.
- **API kľúče** `shp_` + 40 náhodných znakov; v DB len **SHA-256 hash** (kľúč má ~238 bitov entropie, takže pomalý bcrypt netreba a hash sa dá hľadať indexom) + prefix na identifikáciu v logoch. Plaintext sa zobrazí iba raz pri `shop:create`.
- **Generované kódy** `GIFT-XXXX-XXXX` z `random_int` (CSPRNG), bez zameniteľných znakov `0/O`, `1/I/L` – kód sa prepisuje z vytlačenej kartičky. Kolíziu rieši unikátny index + opakovanie, nie nádej.
- **Verejný formulár:** rate limit 30/min na IP **a** 1000/hod na obchod (proti hádaniu z botnetu / rotácie IP); kód sa posiela cez **POST + redirect (PRG)**, nie v URL – kód je v podstate heslo k peniazom a do histórie prehliadača, access logov a `Referer` nepatrí. Hlavičky `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, CSP, `noindex`; session je šifrovaná. Vlastné kódy musia mať aspoň 8 znakov.
- **API rate limit** 300/min **na obchod** (nie na IP – viac pokladní môže byť za jednou NAT adresou); poradie `auth → throttle` je zafixované v priority liste, nie náhodou. Neúspešné prihlásenia sa navyše počítajú na IP (30/min) – brzdia však iba neplatné kľúče; platný kľúč z tej istej IP prejde vždy.
- **Žiadny vstup nevráti 500:** obrovské čísla, polia namiesto reťazcov, `2027-02-31` (aj s časom), `T24:00` či `tomorrow` sú `422`; kód mimo formátu (aj neplatné UTF-8) je „nenájdené" ešte pred dotazom do DB. Neočakávané chyby majú v API rovnaký tvar (`server_error`) a v produkcii neprezradia detaily. Doménové chyby (vyčerpaná, expirovaná…) sa nelogujú ako chyby aplikácie.
- **Demo seeder s verejnými kľúčmi beží iba v `APP_ENV=local`** – na stagingu ani v produkcii nikdy nevzniknú obchody so známym kľúčom. Docker publikuje porty iba na `127.0.0.1`.

### Drobnosti

- **Dátum platnosti bez času** (`2027-12-31`) znamená „platí celý ten deň" v Europe/Bratislava. Obchodník napíše „platí do Silvestra" a nečaká, že poukážka prestane platiť o polnoci na začiatku dňa. Ukladá sa ako `timestamptz` v UTC.
- **Vypočítaný stav** (`state`) s prioritou blokovaná > expirovaná > vyčerpaná > aktívna – zákazník aj pokladňa dostanú najužitočnejší dôvod.
- **Testy proti Postgres**, nie SQLite – zámky, partial index, CHECK a trigger by v SQLite netestovali nič.
- `declare(strict_types=1)` všade, `final` triedy, controllery berú iba validované vstupy. **Larastan na úrovni `max`** bez baseline – modely majú typované `@property` a generické relácie, hodnoty z `config()`/`session()` sa nikdy len „nepretypujú".
- Štruktúra: `Actions` (biznis logika, transakcie), `Http/Requests` (validácia), `Http/Resources` (tvar JSON), doménové výnimky s `error_code` renderované centrálne v `bootstrap/app.php`.

---

## 4. Čo som vedome vynechal

Čo by som doplnil, keby to išlo zajtra do produkcie (zhruba podľa priority):

1. **Oddelené oprávnenia kľúčov.** Teraz má obchod jeden kľúč na všetko. Pokladňa by nemala vedieť vytvárať poukážky – kľúče so scope (`merchant`, `pos`), viac kľúčov na obchod, rotácia a revokácia (`shop:rotate-key`), `last_used_at`.
2. **Audit a observabilita.** Kto poukážku vytvoril/zablokoval (používateľ v administrácii, nie len obchod), štruktúrované logy s `shop_id` a `request_id`, metriky (počet uplatnení, zamietnutí, 429), alert na podozrivé hádanie kódov.
3. **Lepšia ochrana proti hádaniu kódov:** limit aj per kód/obchod, CAPTCHA po N neúspechoch, prípadne dlhšie kódy (12 znakov) pre obchody s veľkými hodnotami. Daň za súčasný limit 1000/hod na obchod: jeden klient (30/min z IP) ho vie za ~35 minút vyčerpať a formulár obchodu potom do konca hodiny vracia 429 aj skutočným zákazníkom – do produkcie by som na obchod počítal iba neúspešné pokusy.
4. **Ďalšie operácie obchodníka:** predĺženie platnosti, manuálna korekcia zostatku (ako ďalší záznam v ledgeri, nikdy UPDATE), hromadné generovanie kódov pre tlač kartičiek.
5. **Webhooky / notifikácie** (poukážka uplatnená, blíži sa expirácia) cez frontu, e-mail zákazníkovi s kódom.
6. **Účtovné a právne veci:** poukážka je z pohľadu DPH a účtovníctva záväzok – export ledgeru, reporty nevyčerpaných zostatkov, pravidlá pre expirované zostatky. Retencia a GDPR (ak sa k poukážke viaže e-mail príjemcu).
7. **Silnejšia ochrana dát v DB:** samostatná DB rola pre aplikáciu s `GRANT SELECT, INSERT` na ledger (trigger chráni pred bugmi, nie pred kompromitovanou aplikáciou, ktorá je vlastníkom tabuľky); deferred constraint trigger, ktorý pri commite overí `vouchers.balance_cents` = posledný `balance_after_cents`; kódy poukážok uložené ako HMAC (lookup) + šifrovaný stĺpec (zobrazenie), aby únik DB neodhalil všetky platné kódy; `GET /merchant/vouchers/{code}` presunúť na POST, aby kód nebol v access logoch.
8. **Produkčný runtime:** namiesto vstavaného PHP servera PHP-FPM / FrankenPHP za Nginx/Caddy, Redis pre cache a rate limiter, read replika pre reporting, OpenAPI špecifikácia, Sentry. Odblokovanie zatiaľ nenecháva stopu, kto a kedy blokoval – patrí to do auditu (bod 2).
9. **Viac mien** – teraz natvrdo EUR (stĺpec `currency` by bolo treba pridať skôr, než vznikne prvá produkčná poukážka).
10. **Multi-tenancy na úrovni DB** – pre platformu s tisíckami obchodov by som zvážil Postgres Row-Level Security ako druhú vrstvu nad aplikačným scopingom.

Za reverse proxy treba nastaviť `TRUSTED_PROXIES` na konkrétne CIDR (čítané z `config/vouchers.php` až pri requeste, takže funguje aj po `config:cache`; bez nastavenia sa `X-Forwarded-For` ignoruje – otestované), inak rate limit na IP buď zlúči všetkých zákazníkov do IP proxy, alebo sa dá obísť cez `X-Forwarded-For`. Limit na IP by som pre IPv6 počítal po /64.

Vedome som **nepridal**: soft-deletes (poukážky a ledger sa nemažú vôbec, to je zámer), administráciu, autentifikáciu používateľov, frontend build (Vite/Tailwind) – formulár je čisté Blade s inline CSS.

**Predpoklady**, ktoré som urobil, lebo zadanie ich nehovorí:
- jedna objednávka použije danú poukážku najviac raz (ďalšie uplatnenie tej istej objednávky = retry alebo chyba),
- pokladňa posiela sumu, ktorú treba zaplatiť, a sama si dorieši doplatok (`remaining_to_pay`),
- poukážka bez dátumu platnosti platí neobmedzene,
- refund ide vždy na tú istú poukážku, z ktorej sa platilo.

---

## 5. Ako som pracoval s AI

Celé riešenie som robil s **Claude Code** (Claude Opus) v termináli, zhruba v týchto krokoch:

1. **Architektúra a zadanie** – najprv som si sám spísal požiadavky a rozhodnutia, ktoré zadanie nehovorí (centy, ledger, zámky, idempotencia, refund per objednávka, správanie pri cudzej poukážke), a dal ich AI ako detailný prompt.
2. **Iteratívna implementácia** – AI scaffoldovala Laravel, Docker, migrácie, akcie a controllery; ja som kontroloval návrh (napr. aby lookup poukážky existoval iba v jednej tenant-scoped metóde).
3. **Hardening hraničných prípadov** – CHECK constrainty, trigger na ledger, partial unique index, dátum platnosti „do konca dňa", PRG vo formulári.
4. **Testy a overenie** – testy bežia proti Postgres v Dockeri. Overovanie odhalilo reálne chyby, ktoré by bez spustenia prešli:
   - phpunit `<env force>` neprepísal premennú z Docker prostredia a **prvý beh testov išiel proti dev databáze** → pridal som `<server force>` a samostatnú `vouchers_test` DB,
   - `migrate:fresh` nemaže PL/pgSQL funkcie → `CREATE OR REPLACE`,
   - test súbehu najprv „prechádzal" aj **bez zámku**, lebo `artisan serve` obsluhoval požiadavky sériovo – prešiel som na PHP server s 8 workermi a overil, že bez zámku sa poukážka prečerpá (170 € z 50 €) a so zámkom nie.

5. **Review cez nainštalované pluginy** – na hotový kód som pustil paralelne štyroch špecializovaných recenzentov (Claude Code plugin *ECC*): PHP/Laravel reviewer, security reviewer, PostgreSQL reviewer a analyzátor pokrytia testami. Ich nálezy som zlúčil, vyfiltroval a opravil. Najdôležitejšie:
   - **reálne 500-ky:** `{"amount": 92233720368547758}` pretiekol pri `× 100`, `{"code": ["x"]}` padol na type erroru – teraz 422,
   - **retry čiastočného refundu pripísal peniaze dvakrát** → idempotentná `reference`,
   - **ledger mohol niesť `shop_id` iného obchodu** → kompozitný FK, ďalšie CHECK constrainty, TRUNCATE trigger,
   - **poradie histórie podľa `created_at`** mohlo byť pri súbehu zlé → poradie podľa `id`,
   - **demo kľúče by vznikli aj na stagingu**, relatívne dátumy (`tomorrow`) sa ukladali podľa času požiadavky, chýbali bezpečnostné hlavičky, doménové chyby zaplavovali log.
   - Testy z analýzy pokrytia (127 namiesto 78) hneď odhalili ďalšiu chybu v mojej oprave: IP limit pred autentifikáciou sa kvôli priority listu middleware spúšťal až po nej, takže neplatné kľúče nebrzdil. Prepracoval som to na počítanie neúspešných prihlásení priamo v `AuthenticateShop`.

   - **Larastan (PHPStan, level `max`)** som pridal ako stály nástroj do projektu. Okrem typov našiel aj reálnu chybu: `env('TRUSTED_PROXIES')` v `bootstrap/app.php` by po `php artisan config:cache` (štandard v produkcii) vrátil `null` a proxy nastavenie by potichu prestalo fungovať. Presunul som ho do configu a vlastného `TrustProxies` middleware. Odstránil som aj nepoužitý model `User` zo šablóny a `HasFactory` na modeli bez factory.

   - **Tri ďalšie pluginy** som pustil na hotový projekt v novej relácii: *laravel-best-practices* (rulebook SRP/VAL/AUTH/CONF…), *LeadLens for Laravel* (team-lead PR review, aj ako nezávislý agent) a *OWASP Security Audit* (statický audit podľa OWASP Top 10:2025; voliteľné runtime skeny cudzieho kódu som nespúšťal). Ku každej oprave najprv test, ktorý chybu reprodukoval:
     - **neplatné UTF-8 v kóde** (`code=%FF` vo form-encoded redeem/refund alebo vo verejnom formulári) padlo v Postgres na `SQLSTATE 22021` → 500; `findForShopOrFail` teraz kód mimo formátu odmietne ešte pred dotazom,
     - **dátum s časom pretiekol** – `2027-02-31T12:00:00+01:00` alebo `T24:00` sa potichu uložil ako iný deň (ochrana bola len pri samotnom dátume),
     - **neúspešné prihlásenia z jednej IP blokovali aj platné kľúče** – jedna zle nastavená pokladňa za spoločnou NAT/egress IP by odstavila ostatné obchody; limit teraz brzdí iba neplatné kľúče,
     - retry refundu so známou `reference`, ale preklepom v objednávke dostal `422 order_not_redeemed` namiesto `409 refund_reference_conflict`; história v API teraz ukazuje aj `reference` storna.
     - Podľa vlastného hodnotenia oproti zadaniu som potom doplnil **zoznam poukážok** (filter podľa vypočítaného stavu v SQL s rovnakou prioritou ako `state()`, stránkovanie, index `(shop_id, id)`), **odblokovanie**, **CI workflow** a TL;DR na začiatok README – všetko s testami.
     - **Neprijal som:** Policies namiesto tenant-scoped `findForShopOrFail` (nepridajú ochranu, len vrstvu), presun duplicitného `amountCents()` do spoločnej triedy (kozmetika), stránkovanie histórie v detaile (poukážka má jednotky až desiatky záznamov), `Secure` cookie a HSTS (vec produkčného nasadenia za TLS proxy, lokálne beží HTTP) a zmenu limitu formulára na obchod – trade-off som zdokumentoval v sekcii 4.

   Niektoré nálezy som vedome neprijal alebo len zdokumentoval (napr. oddelené scope kľúčov, HMAC kódov, RLS) – sú v sekcii 4.

Export konverzácie: [DOPLNIŤ: odkaz alebo súbor `docs/ai-conversation.md`]

---

## 6. Koľko času som reálne strávil

[DOPLNIŤ: X hodín]
