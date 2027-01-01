#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CONFIG="/tmp/restora-test-config.php"
COOKIE="/tmp/restora-test-cookie.txt"
mkdir -p /tmp/restora-test-storage
cat > "$CONFIG" <<'PHP'
<?php
return [
    'app_env' => 'testing',
    'app_key' => 'integration-test-key-not-for-production',
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'restora_test',
        'user' => 'root',
        'pass' => 'root',
        'charset' => 'utf8mb4',
    ],
    'storage_path' => '/tmp/restora-test-storage',
];
PHP

cd "$ROOT"
RESTORA_CONFIG="$CONFIG" php -S 127.0.0.1:8080 -t public public/index.php >/tmp/restora-test-server.log 2>&1 &
SERVER_PID=$!
trap 'rc=$?; if [[ "$rc" -ne 0 ]]; then echo "--- PHP server log ---"; cat /tmp/restora-test-server.log; fi; kill "$SERVER_PID" 2>/dev/null || true' EXIT

ready=0
for _ in $(seq 1 30); do
    if curl -fsS -H 'Host: a.test' http://127.0.0.1:8080/health >/dev/null; then ready=1; break; fi
    sleep 1
done
if [[ "$ready" -ne 1 ]]; then cat /tmp/restora-test-server.log; exit 1; fi

ITEM_ID="$(php -r '$f=json_decode(file_get_contents(sys_get_temp_dir()."/restora-fixtures.json"),true); echo $f["item_a"];')"
EMAIL="$(php -r '$f=json_decode(file_get_contents(sys_get_temp_dir()."/restora-fixtures.json"),true); echo $f["owner_email"];')"
PASSWORD="$(php -r '$f=json_decode(file_get_contents(sys_get_temp_dir()."/restora-fixtures.json"),true); echo $f["owner_password"];')"

csrf="$(curl -fsS -c "$COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/csrf | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["csrf_token"] ?? "";')"
login_body="$(printf '{"email":"%s","password":"%s"}' "$EMAIL" "$PASSWORD")"
login="$(curl -fsS -b "$COOKIE" -c "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$login_body" http://127.0.0.1:8080/api/login)"
csrf="$(printf '%s' "$login" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["csrf_token"] ?? "";')"
if [[ -z "$csrf" ]]; then echo "Login did not return a CSRF token"; exit 1; fi

pos_body="$(printf '{"order_type":"dine_in","table_label":"T1","idempotency_key":"00000000-0000-4000-8000-000000000001","items":[{"menu_item_id":%s,"quantity":2}]}' "$ITEM_ID")"
pos="$(curl -fsS -b "$COOKIE" -c "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$pos_body" http://127.0.0.1:8080/api/orders)"
ORDER_ID="$(printf '%s' "$pos" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["order"]["id"];')"
DISPLAY_KEY="$(printf '%s' "$pos" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["display_key"] ?? "";')"
if [[ -z "$ORDER_ID" || -z "$DISPLAY_KEY" ]]; then echo "POS order response is incomplete"; exit 1; fi

kitchen="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/kitchen)"
printf '%s' "$kitchen" | ORDER_ID="$ORDER_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); $id=(int)getenv("ORDER_ID"); foreach(($d["tickets"]??[]) as $t){if((int)$t["id"]===$id){exit(0);}} fwrite(STDERR,"POS order did not reach Kitchen.\\n"); exit(1);'

status_body="$(printf '{"order_id":%s,"from":"new","status":"accepted"}' "$ORDER_ID")"
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$status_body" http://127.0.0.1:8080/api/kitchen-status >/dev/null

qr_menu="$(curl -fsS -H 'Host: a.test' http://127.0.0.1:8080/api/public-menu)"
printf '%s' "$qr_menu" | ITEM_ID="$ITEM_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); $id=(int)getenv("ITEM_ID"); foreach(($d["items"]??[]) as $i){if((int)$i["id"]===$id){exit(0);}} fwrite(STDERR,"QR menu did not expose the tenant menu item.\\n"); exit(1);'

qr_body="$(printf '{"table_label":"QR-T2","items":[{"menu_item_id":%s,"quantity":1}]}' "$ITEM_ID")"
qr="$(curl -fsS -H 'Host: a.test' -H 'Content-Type: application/json' -d "$qr_body" http://127.0.0.1:8080/api/qr-orders)"
QR_KEY="$(printf '%s' "$qr" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["display_key"] ?? "";')"
if [[ -z "$QR_KEY" ]]; then echo "QR order response is incomplete"; exit 1; fi

curl -fsS -H 'Host: a.test' "http://127.0.0.1:8080/api/public-order-status?key=$QR_KEY" >/dev/null
other_tenant_code="$(curl -sS -o /tmp/restora-other-tenant.json -w '%{http_code}' -H 'Host: b.test' "http://127.0.0.1:8080/api/public-order-status?key=$QR_KEY")"
if [[ "$other_tenant_code" != "404" ]]; then echo "Cross-tenant customer status lookup was not rejected (HTTP $other_tenant_code)"; exit 1; fi

# Owner dashboard: confirm tenant A metrics include its POS and QR orders.
owner_summary="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/owner-summary)"
printf '%s' "$owner_summary" | ORDER_ID="$ORDER_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || (int)$d["today"]["order_count"]<2){fwrite(STDERR,"Owner summary did not report both tenant A orders.\\n"); exit(1);} $found=false; foreach(($d["recent"]??[]) as $o){if((int)$o["order_number"]>0 || $o["order_type"]==="qr"){$found=true;}} if(!$found){fwrite(STDERR,"Owner summary recent orders are empty.\\n"); exit(1);}'

# Inventory API: create item, record purchase/waste/adjustment, and reject negative stock.
inventory_create="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d '{"name":"Test Rice","unit":"kg","opening_stock":0,"low_stock_level":3}' http://127.0.0.1:8080/api/inventory-items)"
INV_ID="$(printf '%s' "$inventory_create" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["id"];')"
if [[ -z "$INV_ID" ]]; then echo "Inventory item creation failed"; exit 1; fi
for movement in '{"movement_type":"purchase","quantity":10}' '{"movement_type":"waste","quantity":2}' '{"movement_type":"adjustment","quantity":1}'; do
  body="$(printf '{"item_id":%s,%s,"note":"Automated integration test"}' "$INV_ID" "$(printf '%s' "$movement" | sed 's/^{//;s/}$//')")"
  curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$body" http://127.0.0.1:8080/api/stock-movement >/dev/null
done
negative_body="$(printf '{"item_id":%s,"movement_type":"waste","quantity":99}' "$INV_ID")"
negative_code="$(curl -sS -o /tmp/restora-negative-stock.json -w '%{http_code}' -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$negative_body" http://127.0.0.1:8080/api/stock-movement)"
if [[ "$negative_code" != "422" ]]; then echo "Negative stock was not rejected (HTTP $negative_code)"; exit 1; fi
inventory_state="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/inventory)"
printf '%s' "$inventory_state" | INV_ID="$INV_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); $id=(int)getenv("INV_ID"); foreach(($d["items"]??[]) as $i){if((int)$i["id"]===$id){if(abs((float)$i["current_stock"]-9)>0.001 || abs((float)$i["purchased_30d"]-10)>0.001){fwrite(STDERR,"Inventory stock totals are incorrect.\\n"); exit(1);} exit(0);}} fwrite(STDERR,"Created inventory item not returned.\\n"); exit(1);'

# Tenant B must not see tenant A's inventory or sales.
COOKIE_B="/tmp/restora-test-cookie-b.txt"
csrf_b="$(curl -fsS -c "$COOKIE_B" -H 'Host: b.test' http://127.0.0.1:8080/api/csrf | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["csrf_token"] ?? "";')"
EMAIL_B="$(php -r '$f=json_decode(file_get_contents(sys_get_temp_dir()."/restora-fixtures.json"),true); echo $f["owner_b_email"];')"
login_b="$(curl -fsS -b "$COOKIE_B" -c "$COOKIE_B" -H 'Host: b.test' -H "X-CSRF-Token: $csrf_b" -H 'Content-Type: application/json' -d "$(printf '{"email":"%s","password":"%s"}' "$EMAIL_B" "$PASSWORD")" http://127.0.0.1:8080/api/login)"
csrf_b="$(printf '%s' "$login_b" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["csrf_token"] ?? "";')"
if [[ -z "$csrf_b" ]]; then echo "Tenant B login failed"; exit 1; fi
inventory_b="$(curl -fsS -b "$COOKIE_B" -H 'Host: b.test' http://127.0.0.1:8080/api/inventory)"
printf '%s' "$inventory_b" | php -r '$d=json_decode(stream_get_contents(STDIN),true); $names=array_column($d["items"]??[],"name"); if(empty($d["ok"]) || in_array("Test Rice",$names,true) || !in_array("B Flour",$names,true)){fwrite(STDERR,"Tenant B inventory is missing its own item or leaked tenant A inventory.\\n"); exit(1);}'
summary_b="$(curl -fsS -b "$COOKIE_B" -H 'Host: b.test' http://127.0.0.1:8080/api/owner-summary)"
printf '%s' "$summary_b" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || (int)$d["today"]["order_count"]!==1){fwrite(STDERR,"Tenant B owner summary has an unexpected order count.\\n"); exit(1);} foreach(($d["recent"]??[]) as $o){if(!str_starts_with($o["order_number"],"B-")){fwrite(STDERR,"Tenant B owner summary leaked a foreign order.\\n"); exit(1);}}'

echo "PASS: login, POS, Kitchen, QR ordering, public tracking isolation, owner dashboard metrics, inventory movements, negative-stock rejection, and tenant A/B data isolation."
