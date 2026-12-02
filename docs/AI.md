# Ako som pracoval s AI – podrobne

← [späť na README](../README.md)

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
     - **Neprijal som:** Policies namiesto tenant-scoped `findForShopOrFail` (nepridajú ochranu, len vrstvu), presun duplicitného `amountCents()` do spoločnej triedy (kozmetika), stránkovanie histórie v detaile (poukážka má jednotky až desiatky záznamov), `Secure` cookie a HSTS (vec produkčného nasadenia za TLS proxy, lokálne beží HTTP) a zmenu limitu formulára na obchod – trade-off som zdokumentoval v [DECISIONS.md](DECISIONS.md#čo-som-vedome-vynechal).

   Niektoré nálezy som vedome neprijal alebo len zdokumentoval (napr. oddelené scope kľúčov, HMAC kódov, RLS) – sú v [DECISIONS.md](DECISIONS.md#čo-som-vedome-vynechal).
