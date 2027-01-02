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

# Owner menu management: category creation, item create/update, and availability.
menu_admin="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/menu-admin)"
printf '%s' "$menu_admin" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || !isset($d["categories"],$d["items"])) exit(1);'
category_create="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d '{"name":"CI Menu Category","sort_order":2}' http://127.0.0.1:8080/api/menu-category)"
CATEGORY_ID="$(printf '%s' "$category_create" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["category"]["id"];')"
menu_item_create="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"name":"CI Test Dish","category_id":%s,"description":"Menu management smoke test","price":125.50,"is_available":true}' "$CATEGORY_ID")" http://127.0.0.1:8080/api/menu-item)"
MENU_ITEM_ID="$(printf '%s' "$menu_item_create" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["item_id"];')"
menu_item_update="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"item_id":%s,"name":"CI Test Dish Updated","category_id":%s,"description":"Updated menu smoke test","price":150,"is_available":true}' "$MENU_ITEM_ID" "$CATEGORY_ID")" http://127.0.0.1:8080/api/menu-item)"
printf '%s' "$menu_item_update" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(1);'
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"item_id":%s,"is_available":false}' "$MENU_ITEM_ID")" http://127.0.0.1:8080/api/menu-item-availability >/dev/null
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"item_id":%s,"is_available":true}' "$MENU_ITEM_ID")" http://127.0.0.1:8080/api/menu-item-availability >/dev/null

# Owner staff management: create a cashier and disable/reactivate the account.
staff_create="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d '{"full_name":"CI Cashier","email":"cashier-ci@a.test","password":"ci-cashier-password-123","role":"cashier"}' http://127.0.0.1:8080/api/staff-user)"
STAFF_ID="$(printf '%s' "$staff_create" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["staff"]["id"];')"
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"user_id":%s,"password":"ci-cashier-reset-password-456"}' "$STAFF_ID")" http://127.0.0.1:8080/api/staff-password >/dev/null
CASHIER_COOKIE="/tmp/restora-cashier-cookie.txt"
cashier_csrf="$(curl -fsS -c "$CASHIER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/csrf | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["csrf_token"] ?? "";')"
cashier_login="$(curl -fsS -b "$CASHIER_COOKIE" -c "$CASHIER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $cashier_csrf" -H 'Content-Type: application/json' -d '{"email":"cashier-ci@a.test","password":"ci-cashier-reset-password-456"}' http://127.0.0.1:8080/api/login)"
printf '%s' "$cashier_login" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(($d["user"]["role"]??"")!=="cashier") exit(1);'
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"user_id":%s,"password":"ci-cashier-final-password-789"}' "$STAFF_ID")" http://127.0.0.1:8080/api/staff-password >/dev/null
old_session_code="$(curl -sS -o /tmp/restora-cashier-old-session.json -w '%{http_code}' -b "$CASHIER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/me)"
if [[ "$old_session_code" != "401" ]]; then echo "Staff password reset did not revoke the previous session (HTTP $old_session_code)"; exit 1; fi
cashier_csrf="$(curl -fsS -b "$CASHIER_COOKIE" -c "$CASHIER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/csrf | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["csrf_token"] ?? "";')"
cashier_login="$(curl -fsS -b "$CASHIER_COOKIE" -c "$CASHIER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $cashier_csrf" -H 'Content-Type: application/json' -d '{"email":"cashier-ci@a.test","password":"ci-cashier-final-password-789"}' http://127.0.0.1:8080/api/login)"
printf '%s' "$cashier_login" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(($d["user"]["role"]??"")!=="cashier") exit(1);'
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"user_id":%s,"status":"disabled"}' "$STAFF_ID")" http://127.0.0.1:8080/api/staff-status >/dev/null
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"user_id":%s,"status":"active"}' "$STAFF_ID")" http://127.0.0.1:8080/api/staff-status >/dev/null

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

# Table management: owner creates a four-seat table before waiter service.
table_create="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d '{"table_name":"Table W7","capacity":4}' http://127.0.0.1:8080/api/tables)"
TABLE_ID="$(printf '%s' "$table_create" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || (int)$d["table"]["capacity"]!==4) exit(2); echo $d["table"]["id"];')"
if [[ -z "$TABLE_ID" ]]; then echo "Owner could not create restaurant table"; exit 1; fi
# Waiter app: authenticated waiter creates a table order with instructions; Kitchen receives it.
WAITER_COOKIE="/tmp/restora-waiter-cookie.txt"
WAITER_EMAIL="$(php -r '$f=json_decode(file_get_contents(sys_get_temp_dir()."/restora-fixtures.json"),true); echo $f["waiter_email"];')"
waiter_csrf="$(curl -fsS -c "$WAITER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/csrf | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["csrf_token"] ?? "";')"
waiter_login="$(curl -fsS -b "$WAITER_COOKIE" -c "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"email":"%s","password":"%s"}' "$WAITER_EMAIL" "$PASSWORD")" http://127.0.0.1:8080/api/login)"
waiter_csrf="$(printf '%s' "$waiter_login" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(($d["user"]["role"]??"")!=="waiter") exit(2); echo $d["csrf_token"] ?? "";')"
if [[ -z "$waiter_csrf" ]]; then echo "Waiter account login or role check failed"; exit 1; fi
waiter_menu_admin_code="$(curl -sS -o /tmp/restora-waiter-menu-admin.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/menu-admin)"
if [[ "$waiter_menu_admin_code" != "403" ]]; then echo "Waiter role unexpectedly accessed menu administration (HTTP $waiter_menu_admin_code)"; exit 1; fi
waiter_category_code="$(curl -sS -o /tmp/restora-waiter-category.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d '{"name":"Waiter Must Not Create"}' http://127.0.0.1:8080/api/menu-category)"
if [[ "$waiter_category_code" != "403" ]]; then echo "Waiter role unexpectedly created a menu category (HTTP $waiter_category_code)"; exit 1; fi
waiter_staff_code="$(curl -sS -o /tmp/restora-waiter-staff.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d '{"full_name":"Not Allowed","email":"not-allowed@a.test","password":"not-allowed-password-123","role":"cashier"}' http://127.0.0.1:8080/api/staff-user)"
if [[ "$waiter_staff_code" != "403" ]]; then echo "Waiter role unexpectedly created a staff account (HTTP $waiter_staff_code)"; exit 1; fi
waiter_menu="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/menu)"
waiter_tables="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/tables)"
printf '%s' "$waiter_tables" | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(($d["tables"]??[]) as $t){if(($t["table_name"]??"")==="Table W7" && (int)$t["capacity"]===4) exit(0);} fwrite(STDERR,"Waiter cannot see the tenant table list.\\n"); exit(1);'
printf '%s' "$waiter_menu" | ITEM_ID="$ITEM_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); $id=(int)getenv("ITEM_ID"); foreach(($d["items"]??[]) as $i){if((int)$i["id"]===$id) exit(0);} fwrite(STDERR,"Waiter menu did not load.\\n"); exit(1);'
waiter_body="$(printf '{"order_type":"dine_in","table_label":"Table W7","notes":"No onion, less spicy","idempotency_key":"00000000-0000-4000-8000-000000000021","items":[{"menu_item_id":%s,"quantity":1}]}' "$ITEM_ID")"
waiter_order="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$waiter_body" http://127.0.0.1:8080/api/orders)"
WAITER_ORDER_ID="$(printf '%s' "$waiter_order" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["order"]["id"];')"
if [[ -z "$WAITER_ORDER_ID" ]]; then echo "Waiter order creation failed"; exit 1; fi
kitchen_waiter="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/kitchen)"
printf '%s' "$kitchen_waiter" | WAITER_ORDER_ID="$WAITER_ORDER_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); $id=(int)getenv("WAITER_ORDER_ID"); foreach(($d["tickets"]??[]) as $t){if((int)$t["id"]===$id){if(($t["order_notes"]??"")!=="No onion, less spicy" || ($t["table_label"]??"")!=="Table W7"){fwrite(STDERR,"Waiter instructions or table did not reach Kitchen.\\n");exit(1);}exit(0);}} fwrite(STDERR,"Waiter order did not reach Kitchen.\\n");exit(1);'
waiter_history="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/waiter-orders?view=active)"
printf '%s' "$waiter_history" | WAITER_ORDER_ID="$WAITER_ORDER_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); $id=(int)getenv("WAITER_ORDER_ID"); foreach(($d["orders"]??[]) as $o){if((int)$o["id"]===$id && count($o["items"])===1) exit(0);} fwrite(STDERR,"Waiter active order history did not return the created order.\\n"); exit(1);'
occupied_tables="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/tables)"
printf '%s' "$occupied_tables" | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(($d["tables"]??[]) as $t){if(($t["table_name"]??"")==="Table W7" && !empty($t["current_order_id"])) exit(0);} fwrite(STDERR,"Table occupancy was not reflected.\\n"); exit(1);'
deactivate_code="$(curl -sS -o /tmp/restora-table-deactivate.json -w '%{http_code}' -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"table_id":%s}' "$TABLE_ID")" http://127.0.0.1:8080/api/table-deactivate)"
if [[ "$deactivate_code" != "409" ]]; then echo "Table with active order was deactivated (HTTP $deactivate_code)"; exit 1; fi
rename_body="$(printf '{"table_id":%s,"table_name":"Table W7 Renamed","capacity":4}' "$TABLE_ID")"
rename_code="$(curl -sS -o /tmp/restora-table-rename.json -w '%{http_code}' -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$rename_body" http://127.0.0.1:8080/api/table-update)"
if [[ "$rename_code" != "409" ]]; then echo "Occupied table was renamed (HTTP $rename_code)"; exit 1; fi
unchanged_code="$(curl -sS -o /tmp/restora-table-unchanged.json -w '%{http_code}' -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"table_id":%s,"table_name":"Table W7","capacity":4}' "$TABLE_ID")" http://127.0.0.1:8080/api/table-update)"
if [[ "$unchanged_code" != "200" ]]; then echo "No-change table save did not succeed (HTTP $unchanged_code)"; exit 1; fi
waiter_table_write_code="$(curl -sS -o /tmp/restora-waiter-table-write.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d '{"table_name":"Forbidden table","capacity":2}' http://127.0.0.1:8080/api/tables)"
if [[ "$waiter_table_write_code" != "403" ]]; then echo "Waiter was able to manage restaurant tables (HTTP $waiter_table_write_code)"; exit 1; fi



# Payment ledger: partial payment, idempotent retry, final settlement, and overpayment rejection.
payment_key="00000000-0000-4000-8000-000000000011"
payment_body="$(printf '{"order_id":%s,"amount":50,"method":"cash","idempotency_key":"%s"}' "$ORDER_ID" "$payment_key")"
partial="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$payment_body" http://127.0.0.1:8080/api/payments)"
printf '%s' "$partial" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || $d["payment_status"]!=="partial" || abs((float)$d["due"]-150)>0.001){fwrite(STDERR,"Partial payment balance incorrect.\\n"); exit(1);}'
retry="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$payment_body" http://127.0.0.1:8080/api/payments)"
printf '%s' "$retry" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || empty($d["duplicate"]) || abs((float)$d["paid"]-50)>0.001){fwrite(STDERR,"Payment idempotency retry duplicated or changed the payment.\\n"); exit(1);}'
final_payment="$(printf '{"order_id":%s,"amount":150,"method":"card","idempotency_key":"00000000-0000-4000-8000-000000000012"}' "$ORDER_ID")"
settled="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$final_payment" http://127.0.0.1:8080/api/payments)"
printf '%s' "$settled" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || $d["payment_status"]!=="paid" || abs((float)$d["due"])>0.001){fwrite(STDERR,"Final payment did not settle the order.\\n"); exit(1);}'
overpay_body="$(printf '{"order_id":%s,"amount":1,"method":"cash","idempotency_key":"00000000-0000-4000-8000-000000000013"}' "$ORDER_ID")"
overpay_code="$(curl -sS -o /tmp/restora-overpayment.json -w '%{http_code}' -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$overpay_body" http://127.0.0.1:8080/api/payments)"
if [[ "$overpay_code" != "422" ]]; then echo "Overpayment was not rejected (HTTP $overpay_code)"; exit 1; fi

# Owner dashboard: confirm tenant A metrics include its POS and QR orders.
owner_summary="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/owner-summary)"
printf '%s' "$owner_summary" | ORDER_ID="$ORDER_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || (int)$d["today"]["order_count"]<2 || abs((float)$d["today"]["collected"]-200)>0.001 || abs((float)$d["today"]["outstanding"]-200)>0.001){fwrite(STDERR,"Owner summary collected or outstanding balance is incorrect.\\n"); exit(1);} $found=false; foreach(($d["recent"]??[]) as $o){if((int)$o["order_number"]>0 || $o["order_type"]==="qr"){$found=true;}} if(!$found){fwrite(STDERR,"Owner summary recent orders are empty.\\n"); exit(1);}'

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
cross_payment_body="$(printf '{"order_id":%s,"amount":1,"method":"cash","idempotency_key":"00000000-0000-4000-8000-000000000014"}' "$ORDER_ID")"
cross_payment_code="$(curl -sS -o /tmp/restora-cross-payment.json -w '%{http_code}' -b "$COOKIE_B" -H 'Host: b.test' -H "X-CSRF-Token: $csrf_b" -H 'Content-Type: application/json' -d "$cross_payment_body" http://127.0.0.1:8080/api/payments)"
if [[ "$cross_payment_code" != "422" ]]; then echo "Tenant B could attempt payment against tenant A order (HTTP $cross_payment_code)"; exit 1; fi
tables_b="$(curl -fsS -b "$COOKIE_B" -H 'Host: b.test' http://127.0.0.1:8080/api/tables)"
printf '%s' "$tables_b" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || count($d["tables"]??[])!==0){fwrite(STDERR,"Tenant B table list leaked tenant A tables.\\n");exit(1);}'
inventory_b="$(curl -fsS -b "$COOKIE_B" -H 'Host: b.test' http://127.0.0.1:8080/api/inventory)"
printf '%s' "$inventory_b" | php -r '$d=json_decode(stream_get_contents(STDIN),true); $names=array_column($d["items"]??[],"name"); if(empty($d["ok"]) || in_array("Test Rice",$names,true) || !in_array("B Flour",$names,true)){fwrite(STDERR,"Tenant B inventory is missing its own item or leaked tenant A inventory.\\n"); exit(1);}'
summary_b="$(curl -fsS -b "$COOKIE_B" -H 'Host: b.test' http://127.0.0.1:8080/api/owner-summary)"
printf '%s' "$summary_b" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || (int)$d["today"]["order_count"]!==1){fwrite(STDERR,"Tenant B owner summary has an unexpected order count.\\n"); exit(1);} foreach(($d["recent"]??[]) as $o){if(!str_starts_with($o["order_number"],"B-")){fwrite(STDERR,"Tenant B owner summary leaked a foreign order.\\n"); exit(1);}}'
# Waiter may add an available menu item and adjust a line quantity while the order is unpaid and not in preparation.
waiter_add_item="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s,"operation":"add","menu_item_id":%s,"quantity":1}' "$WAITER_ORDER_ID" "$ITEM_ID")" http://127.0.0.1:8080/api/waiter-order-edit)"
printf '%s' "$waiter_add_item" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || (float)$d["total"]<=0) exit(1);'
waiter_line="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' http://127.0.0.1:8080/api/waiter-orders?view=active)"
WAITER_LINE_ID="$(printf '%s' "$waiter_line" | WAITER_ORDER_ID="$WAITER_ORDER_ID" php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(($d["orders"]??[]) as $o){if((int)$o["id"]===(int)getenv("WAITER_ORDER_ID")){echo $o["items"][0]["id"];exit(0);}}exit(1);')"
if [[ -z "$WAITER_LINE_ID" ]]; then echo "Could not retrieve waiter order line ID"; exit 1; fi
waiter_quantity="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s,"operation":"quantity","item_id":%s,"quantity":3}' "$WAITER_ORDER_ID" "$WAITER_LINE_ID")" http://127.0.0.1:8080/api/waiter-order-edit)"
printf '%s' "$waiter_quantity" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(1);'



# Order edit edge cases: notes update, invalid quantity and empty-order protection.
notes_edit="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s,"operation":"notes","notes":"Allergy: peanuts"}' "$WAITER_ORDER_ID")" http://127.0.0.1:8080/api/waiter-order-edit)"
printf '%s' "$notes_edit" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(1);'
bad_quantity_code="$(curl -sS -o /tmp/restora-bad-quantity.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s,"operation":"quantity","item_id":%s,"quantity":0}' "$WAITER_ORDER_ID" "$WAITER_LINE_ID")" http://127.0.0.1:8080/api/waiter-order-edit)"
if [[ "$bad_quantity_code" != "422" ]]; then echo "Invalid waiter quantity was not rejected (HTTP $bad_quantity_code)"; exit 1; fi
empty_order_code="$(curl -sS -o /tmp/restora-empty-order.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s,"operation":"remove","item_id":%s}' "$WAITER_ORDER_ID" "$WAITER_LINE_ID")" http://127.0.0.1:8080/api/waiter-order-edit)"
if [[ "$empty_order_code" != "422" ]]; then echo "Removing the final order item was not rejected (HTTP $empty_order_code)"; exit 1; fi

# A waiter cannot edit another user's order or void an order after it enters the kitchen workflow.
foreign_edit_code="$(curl -sS -o /tmp/restora-foreign-edit.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s,"operation":"notes","notes":"unauthorized"}' "$ORDER_ID")" http://127.0.0.1:8080/api/waiter-order-edit)"
if [[ "$foreign_edit_code" != "422" ]]; then echo "Waiter edited an order created by another role (HTTP $foreign_edit_code)"; exit 1; fi
second_waiter_body="$(printf '{"order_type":"dine_in","table_label":"Table W7","notes":"Lifecycle test","idempotency_key":"00000000-0000-4000-8000-000000000022","items":[{"menu_item_id":%s,"quantity":1}]}' "$ITEM_ID")"
second_waiter_order="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$second_waiter_body" http://127.0.0.1:8080/api/orders)"
SECOND_WAITER_ORDER_ID="$(printf '%s' "$second_waiter_order" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"])) exit(2); echo $d["order"]["id"];')"
if [[ -z "$SECOND_WAITER_ORDER_ID" ]]; then echo "Second waiter lifecycle order creation failed"; exit 1; fi
accept_body="$(printf '{"order_id":%s,"from":"new","status":"accepted"}' "$SECOND_WAITER_ORDER_ID")"
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$accept_body" http://127.0.0.1:8080/api/kitchen-status >/dev/null
prepare_body="$(printf '{"order_id":%s,"from":"accepted","status":"preparing"}' "$SECOND_WAITER_ORDER_ID")"
curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$prepare_body" http://127.0.0.1:8080/api/kitchen-status >/dev/null
locked_edit_code="$(curl -sS -o /tmp/restora-locked-edit.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s,"operation":"notes","notes":"too late"}' "$SECOND_WAITER_ORDER_ID")" http://127.0.0.1:8080/api/waiter-order-edit)"
if [[ "$locked_edit_code" != "422" ]]; then echo "Waiter edited an order after kitchen acceptance (HTTP $locked_edit_code)"; exit 1; fi
locked_void_code="$(curl -sS -o /tmp/restora-locked-void.json -w '%{http_code}' -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s}' "$SECOND_WAITER_ORDER_ID")" http://127.0.0.1:8080/api/waiter-order-void)"
if [[ "$locked_void_code" != "422" ]]; then echo "Waiter voided an order after kitchen acceptance (HTTP $locked_void_code)"; exit 1; fi
manager_void="$(curl -fsS -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s}' "$SECOND_WAITER_ORDER_ID")" http://127.0.0.1:8080/api/waiter-order-void)"
printf '%s' "$manager_void" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || ($d["status"]??"")!=="cancelled") exit(1);'
paid_void_code="$(curl -sS -o /tmp/restora-paid-void.json -w '%{http_code}' -b "$COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s}' "$ORDER_ID")" http://127.0.0.1:8080/api/waiter-order-void)"
if [[ "$paid_void_code" != "422" ]]; then echo "Paid order was voided (HTTP $paid_void_code)"; exit 1; fi

waiter_void="$(curl -fsS -b "$WAITER_COOKIE" -H 'Host: a.test' -H "X-CSRF-Token: $waiter_csrf" -H 'Content-Type: application/json' -d "$(printf '{"order_id":%s}' "$WAITER_ORDER_ID")" http://127.0.0.1:8080/api/waiter-order-void)"
printf '%s' "$waiter_void" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(empty($d["ok"]) || ($d["status"]??"")!=="cancelled") exit(1);'

echo "PASS: login, POS, Kitchen, QR ordering, customer tracking, waiter table management, order history/edit/void and edit/void edge-case permissions, occupied-table protection, partial/final payments, idempotent retry, overpayment rejection, owner totals, inventory movements, negative-stock rejection, and tenant A/B isolation."
