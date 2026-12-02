#!/usr/bin/env bash
# Overí ochranu proti double-spendingu: 20 paralelných uplatnení po 10 € na poukážku s hodnotou 50 €.
# Očakávanie: presne 5 úspešných strhnutí po 10 €, zvyšok voucher_depleted, zostatok 0.00 (nikdy záporný).
set -euo pipefail

BASE=${BASE:-http://localhost:8000}
KEY=${KEY:-shp_demo_obchod_a_local_only_0000000000000}
H=(-H "Authorization: Bearer $KEY" -H "Accept: application/json" -H "Content-Type: application/json")

CODE=$(curl -sf "${H[@]}" -X POST "$BASE/api/v1/merchant/vouchers" -d '{"amount":"50.00"}' | sed -E 's/.*"code":"([^"]+)".*/\1/')
[[ "$CODE" =~ ^[A-Z0-9-]+$ ]] || { echo "Nepodarilo sa vytvoriť poukážku (beží aplikácia? správny KEY?)" >&2; exit 1; }
echo "Poukážka: $CODE (50.00 €)"

seq 1 20 | xargs -P 20 -I{} curl -s -o /dev/null -w "%{http_code}\n" "${H[@]}" \
  -X POST "$BASE/api/v1/pos/vouchers/redeem" -d "{\"code\":\"$CODE\",\"order_number\":\"PAR-{}\",\"amount\":\"10.00\"}" \
  | sort | uniq -c

curl -sf "${H[@]}" "$BASE/api/v1/merchant/vouchers/$CODE" \
  | php -r '$d=json_decode(stream_get_contents(STDIN),true)["data"]; $r=array_filter($d["transactions"],fn($t)=>$t["type"]==="redeem"); printf("Zostatok: %s €, počet uplatnení: %d, strhnuté spolu: %.2f €\n",$d["balance"],count($r),array_sum(array_column($r,"amount")));'
