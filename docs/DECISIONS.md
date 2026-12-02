# Rozhodnutia a čo by som doplnil do produkcie

← [späť na README](../README.md)

## Moje rozhodnutia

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

## Čo som vedome vynechal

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
