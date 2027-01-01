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

echo "PASS: login, POS order creation, Kitchen receipt/status update, QR menu/order, customer status, and cross-tenant status isolation."
