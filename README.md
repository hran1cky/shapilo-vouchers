# Shapilo – darčekové poukážky

API a webový formulár pre darčekové poukážky na multi-tenant platforme (veľa obchodov v jednej aplikácii a jednej databáze).

**Stack:** PHP 8.4 (kompatibilné s 8.3+), Laravel 12, PostgreSQL 16, Docker Compose.

Podrobnosti sú v [`docs/`](docs): [API referencia](docs/API.md) · [rozhodnutia a produkcia](docs/DECISIONS.md) · [práca s AI](docs/AI.md).

## TL;DR

- **Hotové:** obchodník vytvára, zobrazuje s históriou, blokuje (a odblokuje) a vypisuje poukážky; pokladňa uplatňuje a vracia sumy; zákazník overuje zostatok na `/{obchod}/poukazka`.
- **Peniaze:** celé centy, nemenný ledger (append-only aj na úrovni DB), `SELECT … FOR UPDATE` proti dvojitému míňaniu – overené 20 paralelnými požiadavkami.
- **Retry pokladne je bezpečný:** uplatnenie je idempotentné cez číslo objednávky, vrátenie cez voliteľnú `reference`.
- **Multi-tenancy:** obchod sa určuje iba z API kľúča, poukážka iného obchodu je `404` ako neexistujúca.
- **Kvalita:** `make check` = Pint + Larastan (level max) + 154 testov proti PostgreSQL; to isté beží v GitHub Actions.

---

## 1. Ako to spustiť

Potrebujete iba Docker:

```bash
make up
```

(`docker compose up -d --build` + počkanie na štart). Kontajner sám vytvorí `.env`, nainštaluje závislosti, spustí migrácie a nasaduje dva demo obchody. Potom otvorte http://localhost:8000/obchod-a/poukazka a zadajte `GIFT-DEMO-AAAA`.

| Obchod | Formulár | API kľúč (iba lokálne) | Demo poukážka (50 €) |
|---|---|---|---|
| Demo Obchod A | `/obchod-a/poukazka` | `shp_demo_obchod_a_local_only_0000000000000` | `GIFT-DEMO-AAAA` |
| Demo Obchod B | `/obchod-b/poukazka` | `shp_demo_obchod_b_local_only_0000000000000` | `GIFT-DEMO-BBBB` |

**Nový testovací obchod** (API kľúč sa vypíše iba raz, v DB je len hash):

```bash
docker compose exec app php artisan shop:create "Kvetinárstvo Ruža"
```

**Testy a kontroly:**

```bash
make check                      # Pint + Larastan (level max) + testy proti PostgreSQL
./scripts/concurrency-check.sh  # 20 paralelných uplatnení 10 € na 50 € poukážku
```

Test súbehu musí skončiť 5× `200`, 15× `422` a zostatkom `0.00`. Bez zámku tá istá poukážka „zaplatila" 170 €.

---

## 2. API

Základ `http://localhost:8000/api/v1`, hlavička `Authorization: Bearer <kľúč>` (alebo `X-Api-Key`). Sumy sa posielajú v EUR (`"24.50"`) a vracajú ako reťazce. Všetky chyby majú tvar `{ "error_code", "message" }`.
**Kompletné požiadavky, odpovede a chybové kódy: [docs/API.md](docs/API.md).**

| Metóda | Endpoint | Kto | Čo robí |
|---|---|---|---|
| POST | `/merchant/vouchers` | obchodník | vytvorí poukážku (`amount`, voliteľne `expires_at`, `code`) |
| GET | `/merchant/vouchers/{code}` | obchodník | detail + história: kedy a na ktoré objednávky |
| POST | `/merchant/vouchers/{code}/block` | obchodník | zablokuje (idempotentné); `/unblock` odblokuje |
| GET | `/merchant/vouchers` | obchodník | zoznam s filtrom stavu a stránkovaním |
| POST | `/pos/vouchers/redeem` | pokladňa | uplatní na objednávku, vráti strhnutú sumu a nový zostatok |
| POST | `/pos/vouchers/refund` | pokladňa | vráti peniaze zrušenej objednávky na poukážku |
| GET/POST | `/{obchod}/poukazka` | zákazník | formulár: zostatok, platnosť, stav |

```bash
export KEY=shp_demo_obchod_a_local_only_0000000000000
H=(-H "Authorization: Bearer $KEY" -H "Content-Type: application/json" -H "Accept: application/json")

# obchodník vytvorí poukážku
curl -s "${H[@]}" -X POST http://localhost:8000/api/v1/merchant/vouchers \
  -d '{"amount":"50.00","expires_at":"2027-12-31","code":"VIANOCE-2026"}'

# pokladňa ju uplatní na objednávku za 80 € → strhne 50 €, zostáva doplatiť 30 €
curl -s "${H[@]}" -X POST http://localhost:8000/api/v1/pos/vouchers/redeem \
  -d '{"code":"VIANOCE-2026","order_number":"OBJ-1001","amount":"80.00"}'
# {"data":{"deducted_amount":"50.00","remaining_balance":"0.00","remaining_to_pay":"30.00",...}}

# objednávka sa čiastočne zruší → 20 € späť na poukážku
curl -s "${H[@]}" -X POST http://localhost:8000/api/v1/pos/vouchers/refund \
  -d '{"code":"VIANOCE-2026","order_number":"OBJ-1001","amount":"20.00","reference":"STORNO-1001"}'

# obchodník vidí históriu
curl -s "${H[@]}" http://localhost:8000/api/v1/merchant/vouchers/VIANOCE-2026
```

---

## 3. Moje rozhodnutia

To, čo zadanie nehovorí a považujem za dôležité. **Zdôvodnenie každého bodu je v [docs/DECISIONS.md](docs/DECISIONS.md).**

- **Peniaze v centoch** (`bigint`), prevod bez floatov, v JSON ako reťazce.
- **Nemenný ledger** `voucher_transactions` – každá zmena zostatku je nový záznam; UPDATE/DELETE zakazuje DB trigger. Zostatok sa dá vždy odvodiť z histórie.
- **`SELECT … FOR UPDATE`** na poukážke pri každej zmene – dve pokladne nemôžu minúť ten istý zostatok.
- **Idempotentné uplatnenie** cez `(poukážka, číslo objednávky)` – retry po timeoute nestrhne dvakrát; iná suma pre tú istú objednávku je `409`.
- **Vrátenie počítané per objednávka** (Σ uplatnené − Σ vrátené) – nedá sa vrátiť viac ani dvakrát; povolené aj na zablokovanú/expirovanú poukážku, aby peniaze zákazníka nezmizli.
- **Tenant izolácia** – obchod iba z API kľúča, jediný vstupný bod `Voucher::findForShopOrFail()`, kompozitný FK nedovolí ledger záznam s cudzím obchodom.
- **Invarianty aj v databáze** – CHECK na rozsah zostatku a tvar záznamov, unikátne indexy pre idempotenciu.
- **Bezpečnosť** – API kľúče iba ako SHA-256 hash; kód vo formulári cez POST (nie v URL); rate limit proti hádaniu kódov; žiadny vstup nevráti 500.
- **Dátum bez času** (`2027-12-31`) platí celý ten deň v Europe/Bratislava.
- **Testy proti PostgreSQL**, nie SQLite – zámky, trigger a CHECK by inak netestovali nič.

**Predpoklady:** jedna objednávka použije danú poukážku najviac raz; pokladňa sama rieši doplatok (`remaining_to_pay`); poukážka bez dátumu platí neobmedzene; vrátenie ide na tú istú poukážku.

---

## 4. Čo som vedome vynechal

Keby to išlo zajtra do produkcie, doplnil by som (celý zoznam v [docs/DECISIONS.md](docs/DECISIONS.md#čo-som-vedome-vynechal)):

1. **Oddelené kľúče pre pokladňu a obchodníka** (scope), rotácia a revokácia kľúčov.
2. **Audit a observabilita** – kto poukážku vytvoril/zablokoval, štruktúrované logy, metriky, alert na hádanie kódov.
3. **Silnejšia ochrana proti hádaniu kódov** – CAPTCHA po neúspechoch, limit iba na neúspešné pokusy.
4. **Účtovné veci** – poukážka je záväzok: export ledgeru, reporty nevyčerpaných zostatkov.
5. **Produkčný runtime** – PHP-FPM/FrankenPHP za TLS proxy, Redis, samostatná DB rola s `INSERT`-only právom na ledger.

Vedome som nepridal administráciu, notifikácie, viac mien ani frontend build.

---

## 5. Ako som pracoval s AI

Celé riešenie som robil s **Claude Code** (Claude Opus). Podrobný priebeh a čo ktorý nástroj našiel: [docs/AI.md](docs/AI.md).

1. **Zadanie** – sám som spísal požiadavky a rozhodnutia nad rámec zadania a dal ich AI ako detailný prompt.
2. **Implementácia** – AI scaffoldovala aplikáciu, ja som kontroloval návrh. Spúšťanie odhalilo chyby, ktoré by inak prešli (napr. test súbehu „prechádzal" aj bez zámku, lebo server obsluhoval požiadavky sériovo).
3. **Review** – štyria špecializovaní recenzenti (PHP, bezpečnosť, PostgreSQL, pokrytie testami) a potom ďalšie tri pluginy (Laravel best practices, LeadLens, OWASP audit). Našli napr. dvojité pripísanie pri retry vrátenia a vstupy, ktoré vracali 500.
4. **Statická analýza** – Larastan na úrovni max; našiel `env()`, ktoré by v produkcii po `config:cache` potichu prestalo fungovať.
5. **Ku každej oprave test** – nálezy, ktoré som neprijal, sú zdôvodnené v [docs/AI.md](docs/AI.md).

---

## 6. Koľko času som reálne strávil

Približne **3 hodiny** čistého času:

- ~30 min – rozbor zadania, rozhodnutia nad jeho rámec a prompt pre AI,
- ~1,5 h – implementácia s AI, spúšťanie a opravy, review cez pluginy a Larastan,
- ~1 h – prechod kódu a testov, overenie príkazov z README, úprava dokumentácie.
