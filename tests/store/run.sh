#!/bin/bash
# Run:  bash tests/store/run.sh      (needs the local XAMPP MySQL + PHP)
# End-to-end test of the nexapos.cc shop (app/Services/Store.php) against a THROWAWAY local MySQL database, a FAKE
# Paystack + FAKE email service (tests/purchases/fake_paystack.php - nothing here contacts the real ones) and a local
# PHP server: the owner lists products with photos, a customer signs in with an emailed code, orders by request and by
# Paystack, the owner confirms with payment details and moves orders along, stock follows, reviews after delivery.
MYSQL=/c/xampp/mysql/bin/mysql.exe
PHP=/c/xampp/php/php.exe
HERE="$(cd "$(dirname "$0")" && pwd)"
LIC="$(cd "$HERE/../.." && (pwd -W 2>/dev/null || pwd))"
FAKE="$(cd "$HERE/../purchases" && (pwd -W 2>/dev/null || pwd))/fake_paystack.php"
SECRET=scratch-admin-secret-not-real
KEY=sk_test_fake_key
TS=$(date +%s)
DB="nexapos_store_$TS"
FP_PORT=8991; LI_PORT=8992; OFF_PORT=8993; SY_PORT=8994; DA_PORT=8995
DA="http://127.0.0.1:$DA_PORT"
FP="http://127.0.0.1:$FP_PORT"
LI="http://127.0.0.1:$LI_PORT/index.php"
OFF="http://127.0.0.1:$OFF_PORT/index.php"
PASS=0; FAIL=0
curl() { command curl -m 60 "$@"; }
check() { if [[ "$2" == *"$3"* ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   want: $3"; echo "   got:  $2"; fi; }
check_not() { if [[ "$2" != *"$3"* ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   must NOT contain: $3"; echo "   got:  $2"; fi; }
kill_port() { local pid; pid=$(netstat -ano | grep ":$1 " | grep LISTENING | awk '{print $5}' | head -1); [ -n "$pid" ] && taskkill //F //PID "$pid" >/dev/null 2>&1; }
jget() { "$PHP" -r '$v=json_decode($argv[1],true); foreach(explode(".",$argv[2]) as $k){ if(!is_array($v)||!array_key_exists($k,$v)){echo ""; exit;} $v=$v[$k]; } echo is_bool($v)?($v?"true":"false"):(is_null($v)?"null":(is_array($v)?json_encode($v):$v));' "$1" "$2"; }
sql() { "$MYSQL" -u root -N -e "$1" 2>/dev/null; }
mail_last() { curl -s -G "$FP/_test/mail" --data-urlencode "to=$1"; }
mail_count() { jget "$(curl -s -G "$FP/_test/mail_count" --data-urlencode "to=$1")" count; }
ecode() { jget "$(mail_last "$1")" text | grep -o 'code is: [0-9]*' | grep -o '[0-9]*'; }
hmac() { "$PHP" -r 'echo hash_hmac("sha512", $argv[1], $argv[2]);' "$1" "$2"; }
get() { curl -s "$LI?action=$1${2:+&$2}"; }
post() { curl -s -X POST "$LI?action=$1" -H "Content-Type: application/json" -d "$2"; }
aget() { curl -s "$LI?action=$1${2:+&$2}" -H "X-Admin-Secret: $SECRET"; }
apost() { curl -s -X POST "$LI?action=$1" -H "Content-Type: application/json" -H "X-Admin-Secret: $SECRET" -d "$2"; }
cget() { curl -s "$LI?action=$1" -H "Authorization: Bearer $TOKEN"; }
cpost() { curl -s -X POST "$LI?action=$1" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d "$2"; }
stock_of() { sql "SELECT IFNULL(stock,'none') FROM $DB.store_products WHERE id=$1"; }

cleanup() {
  kill_port $FP_PORT; kill_port $LI_PORT; kill_port $OFF_PORT; kill_port $SY_PORT; kill_port $DA_PORT; kill_port 8996
  rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_daraja_state_$DA_PORT.json 2>/dev/null
  rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_sync_state_$SY_PORT.json 2>/dev/null
  sql "DROP DATABASE IF EXISTS $DB;"
  rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_paystack_state_$FP_PORT.json 2>/dev/null
}
trap cleanup EXIT
for p in $FP_PORT $LI_PORT $OFF_PORT $SY_PORT $DA_PORT; do kill_port $p; done
rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_daraja_state_$DA_PORT.json 2>/dev/null
rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_sync_state_$SY_PORT.json 2>/dev/null
rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_paystack_state_$FP_PORT.json 2>/dev/null
sleep 1
FAKE_PAYSTACK_HTTPS=1 "$PHP" -S 127.0.0.1:$FP_PORT "$FAKE" >/tmp/store_fp.log 2>&1 &
"$PHP" -S 127.0.0.1:$DA_PORT "$(cd "$HERE" && (pwd -W 2>/dev/null || pwd))/fake_daraja.php" >/tmp/store_da.log 2>&1 &
FAKE_SYNC_SECRET="$SECRET" "$PHP" -S 127.0.0.1:$SY_PORT "$(cd "$HERE" && (pwd -W 2>/dev/null || pwd))/fake_sync.php" >/tmp/store_sy.log 2>&1 &
start_license() { local port=$1; shift
  env DB_NAME="$DB" LICENSE_ADMIN_SECRET="$SECRET" PAYSTACK_BASE_URL="$FP" BREVO_API_KEY=fake-brevo-key MAIL_FROM=noreply@nexapos.test BREVO_BASE_URL="$FP" NOTIFY_EMAIL=owner@nexapos.test NEXAPOS_PLATFORM_BASE_URL="http://127.0.0.1:$SY_PORT/index.php" "$@" \
    "$PHP" -S 127.0.0.1:$port -t "$LIC/public" >/tmp/store_li_$port.log 2>&1 &
}
start_license $LI_PORT PAYSTACK_SECRET_KEY=$KEY PURCHASE_VERIFY_EVERY_SECONDS=0 DARAJA_CONSUMER_KEY=testkey DARAJA_CONSUMER_SECRET=testsecret DARAJA_SHORTCODE=174379 DARAJA_TILL=5551234 DARAJA_PASSKEY=testpasskey DARAJA_BASE_URL="$DA" LICENSE_PUBLIC_BASE_URL="http://127.0.0.1:$LI_PORT/index.php"
start_license $OFF_PORT
sleep 3
get health >/dev/null; sleep 1

PNG=$("$PHP" -r 'echo base64_encode(base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMAAAA0IAQH3pXFYAAAAAElFTkSuQmCC"));')

echo "=== the shop is empty, the owner's actions need the secret ==="
r=$(get store_products); check "an empty shop" "$r" '"products":[]'
check "Paystack is not offered until the owner switches it on" "$(jget "$r" paystack)" "false"
r=$(curl -s -X POST "$OFF?action=store_admin_save_mpesa_settings" -H "Content-Type: application/json" -H "X-Admin-Secret: $SECRET" -d '{"shop_id":0,"paystack_offered":true}'); check "...it cannot be switched on without a Paystack key" "$r" "not set up"
r=$(apost store_admin_save_mpesa_settings '{"shop_id":0,"paystack_offered":true}'); check "the owner switches Paystack on" "$(jget "$r" paystack_offered)" "true"
r=$(get store_products); check "paystack on"
check "with no Paystack key the shop says so" "$(jget "$(curl -s "$OFF?action=store_products")" paystack)" "false"
r=$(curl -s -X POST "$LI?action=store_admin_save_product" -H "Content-Type: application/json" -d '{"name":"X","price_cents":100}'); check "no secret: refused" "$r" "admin secret"
r=$(curl -s -X POST "$LI?action=store_admin_save_product" -H "Content-Type: application/json" -H "X-Admin-Secret: wrong" -d '{"name":"X","price_cents":100}'); check "wrong secret: refused" "$r" "admin secret"
r=$(curl -s "$LI?action=store_admin_orders"); check "admin orders without secret: refused" "$r" "admin secret"

echo "=== photos ==="
r=$(apost store_admin_upload_image "{\"data\":\"data:image/png;base64,$PNG\"}"); check "a PNG is taken" "$(jget "$r" success)" "true"; IMG1=$(jget "$r" id)
r=$(apost store_admin_upload_image "{\"data\":\"$PNG\"}"); IMG2=$(jget "$r" id); check "plain base64 too" "$(jget "$r" success)" "true"
r=$(apost store_admin_upload_image "{\"data\":\"$("$PHP" -r 'echo base64_encode("<?php echo 1; ?> not a picture");')\"}"); check "not a picture: refused" "$r" "JPEG, PNG or WebP"
r=$(apost store_admin_upload_image '{"data":"%%%"}'); check "not base64: refused" "$r" "could not be read"
code=$(curl -s -o /dev/null -w "%{http_code} %{content_type}" "$LI?action=store_image&id=$IMG1"); check "the photo is served as a PNG" "$code" "200 image/png"
h=$(curl -s -D - -o /dev/null "$LI?action=store_image&id=$IMG1"); check "never sniffed as anything else" "$h" "nosniff"; check "...and sandboxed" "$h" "sandbox"
check "...kept by browsers" "$h" "immutable"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_image&id=999999"); check "an unknown photo: 404" "$code" "404"

echo "=== products ==="
r=$(apost store_admin_save_product '{"name":"  ","price_cents":100}'); check "no name: refused" "$r" "Give the product a name"
r=$(apost store_admin_save_product '{"name":"A","price_cents":0}'); check "price 0: refused" "$r" "price above 0"
r=$(apost store_admin_save_product '{"name":"A","price_cents":"100"}'); check "price as text: refused" "$r" "price above 0"
r=$(apost store_admin_save_product '{"name":"A","price_cents":100,"stock":-1}'); check "stock below 0: refused" "$r" "Stock is a whole number"
r=$(apost store_admin_save_product '{"name":"A","price_cents":100,"status":"gone"}'); check "odd status: refused" "$r" "shown or hidden"
r=$(apost store_admin_save_product '{"name":"A","price_cents":100,"images":[1,2,3,4,5,6,7,8,9,10,11,12]}'); check "12 photos: refused" "$r" "At most 11"
r=$(apost store_admin_save_product '{"name":"A","price_cents":100,"images":[424242]}'); check "an unknown photo: refused" "$r" "could not be found"
r=$(apost store_admin_save_product "{\"name\":\"Receipt printer 58mm\",\"description\":\"Bluetooth thermal printer.\\nWorks with NexaPOS.\",\"price_cents\":450000,\"stock\":3,\"images\":[$IMG2,$IMG1]}")
check "a product with stock and two photos" "$(jget "$r" success)" "true"; P1=$(jget "$r" id)
r=$(apost store_admin_save_product '{"name":"Barcode scanner","description":"USB","price_cents":250050}'); P2=$(jget "$r" id); check "a product without a count" "$(jget "$r" success)" "true"
r=$(apost store_admin_save_product '{"name":"Secret item","description":"","price_cents":100,"status":"hidden"}'); P3=$(jget "$r" id)
r=$(apost store_admin_save_product "{\"name\":\"Steal\",\"price_cents\":100,\"images\":[$IMG1]}"); check "a photo of another product cannot be taken" "$r" "could not be found"
r=$(get store_products)
check "the shop lists the printer" "$r" '"name":"Receipt printer 58mm"'
check "photos in the order given" "$r" "\"images\":[$IMG2,$IMG1]"
check "few left shown" "$r" '"few_left":3'
check "the scanner, price with cents" "$r" '"price_cents":250050'
check_not "a hidden product is not shown" "$r" "Secret item"
check_not "the exact stock is not published" "$r" '"stock"'
r=$(get store_product "id=$P3"); check "a hidden product's page: not available" "$r" "not available"
r=$(get store_product "id=$P1"); check "a product's page" "$(jget "$r" product.name)" "Receipt printer 58mm"
check "description kept with its new line" "$(jget "$r" product.description)" "Works with NexaPOS."
r=$(aget store_admin_products); check "the owner sees all three with stock" "$r" '"stock":3'; check "...hidden ones too" "$r" "Secret item"

echo "=== signing in ==="
BROWSER="browser-$TS-abcdefgh"
r=$(post store_sign_in_code '{"email":"buyer@example.com"}'); check "no browser id: refused" "$r" "Reload the page"
r=$(post store_sign_in_code "{\"email\":\"nope\",\"browser_id\":\"$BROWSER\"}"); check "bad email: refused" "$r" "valid email"
r=$(post store_sign_in_code "{\"email\":\"Buyer@Example.com\",\"browser_id\":\"$BROWSER\"}"); check "a code is sent" "$(jget "$r" success)" "true"
C=$(ecode buyer@example.com); check "a 4-digit code arrived" "${#C}" "4"
check "the email talks about signing in" "$(jget "$(mail_last buyer@example.com)" text)" "sign in to your NexaPOS account"
SH=$(jget "$(mail_last buyer@example.com)" html); check "...the glass HTML says sign-in code" "$SH" "Your sign-in code"; check "...with the code in it" "$SH" ">$C</td>"
WRONG=$(printf "%04d" $(( (10#$C + 1) % 10000 )))
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\",\"code\":\"$WRONG\"}"); check "a wrong code: refused" "$r" "not right"
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"other-browser-$TS-xyz\"}"); check "another browser without a code: code needed" "$r" "email_code_required"
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\",\"code\":\"$C\"}"); check "the right code signs in" "$(jget "$r" success)" "true"
TOKEN=$(jget "$r" token); check "a 64-character token" "${#TOKEN}" "64"
check "no token stored in plain text" "$(sql "SELECT COUNT(*) FROM $DB.store_sessions WHERE token_hash='$TOKEN'")" "0"
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\"}"); check "the same browser again: a code is still needed (never signed in without one)" "$r" "email_code_required"
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\",\"code\":\"$C\"}"); check "...and a used code does not work twice" "$r" "not right"
r=$(post store_sign_in_code "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\"}"); check "asking again sends a fresh code (no 'already confirmed' shortcut)" "$(jget "$r" confirmed)" ""
check "...the fresh code arrived" "$(ecode buyer@example.com | grep -c .)" "1"
r=$(curl -s "$LI?action=store_me"); check "no token: sign in again" "$r" '"signed_out":true'
r=$(curl -s "$LI?action=store_me" -H "Authorization: Bearer $(printf 'a%.0s' {1..64})"); check "a made-up token: sign in again" "$r" '"signed_out":true'
r=$(cget store_me); check "me" "$(jget "$r" customer.email)" "buyer@example.com"
r=$(cpost store_update_me '{"name":"Wanjiru Kamau","phone":"0712 345 678","address":"Moi Avenue 12","town":"Kisii"}'); check "details saved, phone tidied" "$(jget "$r" customer.phone)" "0712345678"
r=$(cpost store_update_me '{"phone":"12345"}'); check "a bad phone: refused" "$r" "valid phone"

echo "=== an order request ==="
r=$(get store_products); check "the shop lists the owner's delivery places" "$r" '"region":"Makueni","phone":100000,"laptop":75000'
check "Kisii is added once at KSh 350 (owner 2026-12-21)" "$r" '"region":"Kisii","phone":35000,"laptop":null'
check "...after the owner's places" "$r" '"region":"Mombasa","phone":null,"laptop":100000},{"region":"Kisii"'
check "...only once" "$(sql "SELECT value FROM $DB.store_settings WHERE name = 'delivery_kisii_added'")" "1"
check "...and the choice for other places" "$(jget "$r" delivery.other)" "Somewhere else"
# the tests below deliver to "Testville", free, so their totals stay the items' prices (last-mile tests further down)
r=$(apost store_admin_save_delivery_fees '{"regions":[{"region":"Testville","phone":0,"laptop":0},{"region":"Nairobi","phone":35000,"laptop":75000},{"region":"Mombasa","phone":null,"laptop":100000}]}'); check "delivery places saved" "$(jget "$r" success)" "true"
DEL='"delivery":{"name":"Wanjiru Kamau","phone":"+254712345678","address":"Moi Avenue 12","town":"Kisii","region":"Testville","notes":"Call first"}'
r=$(cpost store_place_order "{\"payment\":\"cash\",\"items\":[{\"product_id\":$P1,\"quantity\":1}],$DEL}"); check "an odd payment: refused" "$r" "how you will pay"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[],$DEL}"); check "an empty cart: refused" "$r" "cart is empty"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":1.5}],$DEL}"); check "half an item: refused" "$r" "could not be read"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P3,\"quantity\":1}],$DEL}"); check "a hidden product: refused" "$r" "no longer for sale"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":4}],$DEL}"); check "more than in stock: refused" "$r" "Only 3"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":2},{\"product_id\":$P1,\"quantity\":2}],$DEL}"); check "the same item twice adds up (4 > 3): refused" "$r" "Only 3"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":1}],\"delivery\":{\"name\":\"W\",\"phone\":\"123\",\"address\":\"a\",\"town\":\"b\"}}"); check "a bad delivery phone: refused" "$r" "valid phone"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":1}],\"delivery\":{\"name\":\"W\",\"phone\":\"0712345678\",\"address\":\"\",\"town\":\"b\"}}"); check "no address: refused" "$r" "delivery address"
OWNER_MAILS=$(mail_count owner@nexapos.test)
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":2},{\"product_id\":$P2,\"quantity\":1}],$DEL}")
check "the request is placed" "$(jget "$r" order.status)" "requested"
N1=$(jget "$r" order.number); check "an order number" "$N1" "NX"
check "the total is worked out by the server (2 x 4500 + 2500.50)" "$(jget "$r" order.total_cents)" "1150050"
check "the delivery phone is tidied" "$(jget "$r" order.delivery.phone)" "0712345678"
check "the owner is emailed" "$(mail_count owner@nexapos.test)" "$((OWNER_MAILS+1))"
check "...about a request" "$(jget "$(mail_last owner@nexapos.test)" subject)" "New order request $N1"
check "the customer is emailed" "$(jget "$(mail_last buyer@example.com)" subject)" "order request $N1"
check "nothing is taken off the stock for a request" "$(stock_of $P1)" "3"
r=$(cget store_my_orders); check "the customer's orders" "$(jget "$r" orders.0.number)" "$N1"
check "it can be cancelled" "$(jget "$r" orders.0.can_cancel)" "true"
check "no payment details yet" "$(jget "$r" orders.0.payment_details)" "null"

echo "=== the owner confirms with payment details ==="
r=$(apost store_admin_update_order "{\"number\":\"$N1\",\"status\":\"awaiting_payment\"}"); check "confirming needs payment details" "$r" "payment details"
r=$(apost store_admin_update_order "{\"number\":\"$N1\",\"status\":\"flying\"}"); check "an odd status: refused" "$r" "Choose a status"
r=$(apost store_admin_update_order '{"number":"NX000000-ZZZZ","status":"paid"}'); check "an unknown order: 404" "$r" "not found"
r=$(apost store_admin_update_order "{\"number\":\"$N1\",\"status\":\"awaiting_payment\",\"payment_details\":\"Paybill 123456, account $N1, KSh 11,500.50\",\"note\":\"Delivery is free.\"}")
check "confirmed" "$(jget "$r" order.status)" "awaiting_payment"
check "the stock is set aside" "$(stock_of $P1)" "1"
check "a product without a count stays without one" "$(stock_of $P2)" "none"
M=$(jget "$(mail_last buyer@example.com)" text); check "the customer is emailed the payment details" "$M" "Paybill 123456"; check "...and the note" "$M" "Delivery is free."
r=$(cget store_my_orders); check "the account shows the payment details" "$(jget "$r" orders.0.payment_details)" "Paybill 123456"
check "...and the history with the owner's note" "$r" "Delivery is free."
r=$(cpost store_cancel_order "{\"number\":\"$N1\"}"); check "the customer cancels" "$(jget "$r" order.status)" "cancelled"
check "the stock comes back" "$(stock_of $P1)" "3"
check "the owner hears about it" "$(jget "$(mail_last owner@nexapos.test)" subject)" "cancelled by the customer"
r=$(cpost store_cancel_order "{\"number\":\"$N1\"}"); check "a cancelled order cannot be cancelled again" "$r" "can no longer be cancelled"

echo "=== paying with Paystack ==="
r=$(cpost store_place_order "{\"payment\":\"paystack\",\"items\":[{\"product_id\":$P1,\"quantity\":1}],$DEL}")
check "a Paystack order gives a payment page" "$(jget "$r" authorization_url)" "/pay/nxs-"
N2=$(jget "$r" order.number); check "waiting for payment" "$(jget "$r" order.status)" "pending_payment"
REF2=$(sql "SELECT p.reference FROM $DB.store_payments p JOIN $DB.store_orders o ON o.id=p.order_id WHERE o.number='$N2'")
PL=$(curl -s "$FP/_test/payload?reference=$REF2")
check "Paystack is asked for the exact total in cents" "$(jget "$PL" amount)" "450000"
check "...in KES" "$(jget "$PL" currency)" "KES"
check "...coming back to the account page" "$(jget "$PL" callback_url)" "https://nexapos.cc/account/?paid=$N2"
check "...to the customer's email" "$(jget "$PL" email)" "buyer@example.com"
r=$(cpost store_pay_order "{\"number\":\"$N2\"}"); check "asking to pay again gives the same page" "$(jget "$r" authorization_url)" "$REF2"
r=$(cpost store_check_order "{\"number\":\"$N2\"}"); check "not paid yet" "$(jget "$r" order.status)" "pending_payment"
curl -s -X POST "$FP/_test/set" -d "{\"reference\":\"$REF2\",\"status\":\"success\"}" >/dev/null
r=$(cpost store_check_order "{\"number\":\"$N2\"}"); check "paid once Paystack says so" "$(jget "$r" order.status)" "paid"
check "stock taken" "$(stock_of $P1)" "2"
check "the owner is told about the money" "$(jget "$(mail_last owner@nexapos.test)" subject)" "Shop payment received: $N2"
check "the customer gets a receipt" "$(jget "$(mail_last buyer@example.com)" subject)" "Receipt for your NexaPOS order $N2"
H=$(jget "$(mail_last buyer@example.com)" html); check "...also as an HTML receipt (owner 2026-12-21)" "$H" "Follow your order</a>"
check "...with its badge" "$H" ">PAID</span>"; check "...and the order number" "$H" "$N2"
check "...saying how it was paid" "$(jget "$(mail_last buyer@example.com)" text)" "by Paystack ($REF2)"
r=$(cpost store_check_order "{\"number\":\"$N2\"}"); check "checking again changes nothing" "$(stock_of $P1)" "2"
r=$(cpost store_cancel_order "{\"number\":\"$N2\"}"); check "a paid order cannot be cancelled by the customer" "$r" "can no longer be cancelled"

echo "=== the webhook, and a wrong amount ==="
r=$(cpost store_place_order "{\"payment\":\"paystack\",\"items\":[{\"product_id\":$P2,\"quantity\":2}],$DEL}"); N3=$(jget "$r" order.number)
REF3=$(sql "SELECT p.reference FROM $DB.store_payments p JOIN $DB.store_orders o ON o.id=p.order_id WHERE o.number='$N3'")
BODY="{\"event\":\"charge.success\",\"data\":{\"reference\":\"$REF3\",\"status\":\"success\",\"amount\":500100,\"currency\":\"KES\"}}"
r=$(curl -s -X POST "$LI?action=paystack_webhook" -H "Content-Type: application/json" -H "X-Paystack-Signature: bad" -d "$BODY"); check "a webhook with a bad signature is refused" "$r" "Bad signature"
check "...and records nothing" "$(sql "SELECT status FROM $DB.store_orders WHERE number='$N3'")" "pending_payment"
r=$(curl -s -X POST "$LI?action=paystack_webhook" -H "Content-Type: application/json" -H "X-Paystack-Signature: $(hmac "$BODY" $KEY)" -d "$BODY"); check "a signed webhook is taken" "$r" '"success":true'
check "the order is paid by the webhook" "$(sql "SELECT status FROM $DB.store_orders WHERE number='$N3'")" "paid"
r=$(cpost store_place_order "{\"payment\":\"paystack\",\"items\":[{\"product_id\":$P2,\"quantity\":1}],$DEL}"); N4=$(jget "$r" order.number)
REF4=$(sql "SELECT p.reference FROM $DB.store_payments p JOIN $DB.store_orders o ON o.id=p.order_id WHERE o.number='$N4'")
curl -s -X POST "$FP/_test/set" -d "{\"reference\":\"$REF4\",\"status\":\"success\",\"amount\":100}" >/dev/null
r=$(cpost store_check_order "{\"number\":\"$N4\"}"); check "a payment of the wrong amount does not pay the order" "$(jget "$r" order.status)" "pending_payment"
check "...it is marked as a mismatch" "$(sql "SELECT paystack_status FROM $DB.store_payments WHERE reference='$REF4'")" "amount_mismatch"
r=$(curl -s -X POST "$OFF?action=store_place_order" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" -d "{\"payment\":\"paystack\",\"items\":[{\"product_id\":$P2,\"quantity\":1}],$DEL}")
check "with no Paystack key, paying online is refused" "$r" "not available right now"

echo "=== the owner moves the order along; reviews ==="
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":5,\"body\":\"Great\"}"); check "no review before delivery" "$r" "once it has been delivered"
r=$(apost store_admin_update_order "{\"number\":\"$N2\",\"status\":\"shipped\",\"note\":\"Rider: 0700000000\"}"); check "shipped" "$(jget "$r" order.status)" "shipped"
check "the customer is told it is on the way" "$(jget "$(mail_last buyer@example.com)" subject)" "On the way"
r=$(apost store_admin_update_order "{\"number\":\"$N2\",\"status\":\"delivered\",\"notify\":false}"); check "delivered" "$(jget "$r" order.status)" "delivered"
check "notify:false sends nothing" "$(jget "$(mail_last buyer@example.com)" subject)" "On the way"
check "stock still taken once" "$(stock_of $P1)" "2"
r=$(cget store_my_orders); check "the delivered printer can be reviewed" "$(jget "$r" reviewable.0.product_id)" "$P1"
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":6}"); check "6 stars: refused" "$r" "1 to 5 stars"
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":4,\"body\":\"Prints well <b>fast</b>\"}"); check "a review" "$(jget "$r" success)" "true"
# (owner 2026-12-28 "allow posting of emojis") typed straight in, and as JSON escapes the way browsers may send them
EMO_FILE="$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)/store_emoji_$TS.json"   # (raw UTF-8 from a file: a Windows command line turns emojis into "?")
printf '{"product_id":%s,"rating":5,"body":"Love it 😍👍🏽 sana 🇰🇪"}' "$P1" > "$EMO_FILE"
r=$(command curl -m 60 -s -X POST "$LI?action=store_save_review" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" --data-binary @"$EMO_FILE"); rm -f "$EMO_FILE"
check "a review with emojis is posted" "$(jget "$r" success)" "true"
check "...and kept exactly" "$(jget "$(cget store_my_orders)" reviewable.0.body)" "Love it 😍👍🏽 sana 🇰🇪"
check "...and shown in the shop" "$(jget "$(get store_product "id=$P1")" product.review_list.0.body)" "Love it 😍👍🏽 sana 🇰🇪"
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":5,\"body\":\"Nzuri \\ud83d\\ude0a\"}"); check "...escaped emojis too" "$(jget "$(cget store_my_orders)" reviewable.0.body)" "Nzuri 😊"
r=$(cpost store_upload_review_image "{\"data\":\"$PNG\"}"); RP1=$(jget "$r" id); check "a customer adds a photo for a review" "$(jget "$r" success)" "true"
RP2=$(jget "$(cpost store_upload_review_image "{\"data\":\"$PNG\"}")" id)
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_image&id=$RP1"); check "a customer's photo not yet on a review is not public (no picture hosting)" "$code" "404"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_admin_image&id=$RP1"); check "...the admin link needs the secret" "$code" "401"
code=$(curl -s -o /dev/null -w "%{http_code}" -H "X-Admin-Secret: $SECRET" "$LI?action=store_admin_image&id=$RP1"); check "...the owner can see it" "$code" "200"
h=$(curl -s -D - -o /dev/null -H "X-Admin-Secret: $SECRET" "$LI?action=store_admin_image&id=$RP1"); check "...never kept in between" "$h" "private, no-store"
r=$(curl -s -X POST "$LI?action=store_upload_review_image" -H "Content-Type: application/json" -d "{\"data\":\"$PNG\"}"); check "...only when signed in" "$r" "Sign in again"
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":5,\"body\":\"x\",\"images\":[$IMG1]}"); check "a product's photo cannot go on a review" "$r" "could not be found"
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":5,\"body\":\"x\",\"images\":[1,2,3,4,5]}"); check "at most 4 photos" "$r" "At most 4 photos"
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":5,\"body\":\"Prints well, fast\",\"images\":[$RP2,$RP1]}"); check "changing it keeps one review" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews")" "1"
r=$(apost store_admin_save_product "{\"name\":\"Steal\",\"price_cents\":100,\"images\":[$RP1]}"); check "the owner's product cannot take a customer's photo" "$r" "could not be found"
sql "UPDATE $DB.store_images SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 DAY) WHERE id IN ($RP1, $RP2)"
apost store_admin_upload_image "{\"data\":\"$PNG\"}" >/dev/null
check "review photos are not cleared with unused photos after a day" "$(sql "SELECT COUNT(*) FROM $DB.store_images WHERE id IN ($RP1, $RP2)")" "2"
r=$(get store_product "id=$P1"); check "the product shows the rating" "$(jget "$r" product.rating)" "5"
check "...the review's photos, in order" "$(jget "$r" product.review_list.0.images)" "[$RP2,$RP1]"
check "...how many gave 5 stars" "$(jget "$r" product.rating_counts.5)" "1"
UN=$(jget "$(cget store_me)" customer.username); check "the customer has a username (made at sign-in, from the email before a name was given)" "$(echo "$UN" | grep -cE '^buyer[0-9]{4}$')" "1"
check "...the review shows only its first and last letters" "$(jget "$r" product.review_list.0.name)" "b•••${UN: -1}"; check_not "...no more than that" "$(jget "$r" product.review_list.0.name)" "bu"
check_not "...never the email" "$r" "buyer@example.com"; check_not "...nor the name" "$r" "Wanjiru"; check_not "...nor the whole username" "$r" "$UN"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_image&id=$RP1"); check "the review photo is served" "$code" "200"
h=$(curl -s -D - -o /dev/null "$LI?action=store_image&id=$RP1"); check "...kept for an hour only" "$h" "max-age=3600"
h=$(curl -s -D - -o /dev/null "$LI?action=store_image&id=$IMG1"); check "a product photo is kept for a year" "$h" "max-age=31536000, immutable"
h=$(curl -s -D - -o /dev/null "$LI?action=store_products"); check "the shop's items may be kept 30 seconds" "$h" "public, max-age=30"
h=$(curl -s -D - -o /dev/null "$LI?action=store_my_orders" -H "Authorization: Bearer $TOKEN"); check "...a customer's own orders never" "$h" "no-store"
r=$(cget store_my_orders); check "the customer's own review comes back with its photos" "$(jget "$r" reviewable.0.images)" "[$RP2,$RP1]"
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":5,\"body\":\"Prints well, fast\",\"images\":[$RP1]}"); check "a photo taken off the review is deleted" "$(sql "SELECT COUNT(*) FROM $DB.store_images WHERE id = $RP2")" "0"
r=$(cpost store_save_review "{\"product_id\":$P2,\"rating\":5}"); check "the scanner was not delivered: no review" "$r" "once it has been delivered"
RID=$(sql "SELECT id FROM $DB.store_reviews LIMIT 1")
r=$(apost store_admin_review "{\"id\":$RID,\"do\":\"hide\"}"); r=$(get store_product "id=$P1"); check "a hidden review is not shown" "$(jget "$r" product.reviews)" "0"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_image&id=$RP1"); check "...nor its photo" "$code" "404"
r=$(aget store_admin_reviews); check "the owner still sees it" "$r" '"status":"hidden"'
check "...with its photo" "$(jget "$r" reviews.0.images)" "[$RP1]"; check "...and the whole username" "$(jget "$r" reviews.0.username)" "$UN"
r=$(apost store_admin_review "{\"id\":$RID,\"do\":\"delete\"}"); check "deleted" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews")" "0"
check "...with its photos" "$(sql "SELECT COUNT(*) FROM $DB.store_images WHERE id = $RP1")" "0"

echo "=== cancelling a paid order puts the stock back; overselling is flagged ==="
r=$(apost store_admin_update_order "{\"number\":\"$N2\",\"status\":\"cancelled\",\"note\":\"Refunded\"}"); check "the owner can cancel even a delivered order" "$(jget "$r" order.status)" "cancelled"
check "the stock comes back" "$(stock_of $P1)" "3"
apost store_admin_save_product "{\"id\":$P1,\"name\":\"Receipt printer 58mm\",\"description\":\"x\",\"price_cents\":450000,\"stock\":1,\"images\":[$IMG2,$IMG1]}" >/dev/null
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":1}],$DEL}"); NA=$(jget "$r" order.number)
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P1,\"quantity\":1}],$DEL}"); NB=$(jget "$r" order.number)
apost store_admin_update_order "{\"number\":\"$NA\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 555\"}" >/dev/null
r=$(apost store_admin_update_order "{\"number\":\"$NB\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 555\"}")
check "confirming more than is left warns the owner" "$(jget "$r" warnings.0)" "Only 0 Receipt printer 58mm"
check "...the stock shows it went below zero" "$(stock_of $P1)" "-1"
r=$(aget store_admin_orders "status=awaiting_payment"); check "the owner filters by status" "$r" "$NA"
r=$(aget store_admin_orders "q=$NB"); check "...and searches by number" "$(jget "$r" orders.0.number)" "$NB"
check "...seeing the customer" "$(jget "$r" orders.0.customer.email)" "buyer@example.com"
r=$(aget store_admin_overview); check "overview counts" "$r" '"awaiting_payment":2'
check "...paid money (the webhook order, 2 x 2500.50)" "$(jget "$r" paid_total_cents)" "500100"
r=$(aget store_admin_customers); check "customers" "$(jget "$r" customers.0.orders)" "6"

echo "=== M-Pesa from the owner's till phone ==="
TOKEN1=$TOKEN
SY="http://127.0.0.1:$SY_PORT"
till_pays() { curl -s -X POST "$SY/_test/add" -d "{\"code\":\"$1\",\"amount_cents\":$2,\"payer_name\":\"$3\",\"payer_phone\":\"$4\",\"account_ref\":${5:-null}}" >/dev/null; }
used_by() { jget "$(curl -s "$SY/_test/payment?code=$1")" payment.used.sale_number; }
B2="browser2-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"second@example.com\",\"browser_id\":\"$B2\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"second@example.com\",\"browser_id\":\"$B2\",\"code\":\"$(ecode second@example.com)\"}")" token)
check "a second customer signs in" "${#TOKEN}" "64"
order_confirmed() { local n; n=$(jget "$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P2,\"quantity\":1}],$DEL}")" order.number); apost store_admin_update_order "{\"number\":\"$n\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 555123\",\"notify\":false}" >/dev/null; echo "$n"; }
status_of() { sql "SELECT status FROM $DB.store_orders WHERE number='$1'"; }
NM1=$(order_confirmed)
r=$(cget store_my_orders); check "no till phone chosen: no M-Pesa box" "$(jget "$r" orders.0.can_pay_mpesa)" "false"
r=$(cpost store_pay_mpesa "{\"number\":\"$NM1\",\"message\":\"QAB1CDE2FG Confirmed.\"}"); check "...and pasting says so" "$r" "cannot be checked here yet"
r=$(apost store_admin_check_mpesa '{}'); check "checking needs the shop chosen first" "$r" "Choose the shop"
r=$(curl -s -X POST "$LI?action=store_admin_check_mpesa" -H "Content-Type: application/json" -d '{}'); check "M-Pesa settings need the admin secret" "$r" "admin secret"
r=$(aget store_admin_mpesa_settings); check "the owner sees the shops with a till phone" "$r" '"name":"Owner Shop"'; check "...none chosen yet" "$(jget "$r" shop_id)" "0"
r=$(apost store_admin_save_mpesa_settings '{"shop_id":99}'); check "a shop without a till phone cannot be chosen" "$r" "no till phone"
# till phones from the admin page (the sync server keeps them; the key comes back once, as the set-up link)
r=$(curl -s "$LI?action=store_admin_till_phones&shop_id=7"); check "till phones need the admin secret" "$r" "admin secret"
r=$(aget store_admin_till_phones); check "with no shop chosen, the owner is asked for a shop number" "$r" "Type the number"
r=$(aget store_admin_till_phones "shop_id=7"); check "the owner sees a shop's till phones" "$r" '"label":"Shop phone"'; check "...never a key" "$(echo "$r" | grep -c npk_)" "0"
r=$(aget store_admin_till_phones "shop_id=55"); check "an unknown shop number is refused" "$r" "no shop number 55"
r=$(apost store_admin_add_till_phone '{"shop_id":7,"label":""}'); check "a till phone needs a name" "$r" "name of up to 60"
r=$(apost store_admin_add_till_phone '{"shop_id":"7","label":"x"}'); check "the shop number must be a number" "$r" "Type the number"
r=$(apost store_admin_add_till_phone '{"shop_id":7,"label":"Owner till phone"}')
check "the owner adds a till phone" "$(jget "$r" success)" "true"
check "...and gets the set-up link once" "$(jget "$r" setup_link | grep -cE '^https://nexapos.cc/lite/phone.html#k=npk_[0-9a-f]{48}$')" "1"
check "...the shop is chosen for website payments (none was)" "$(jget "$r" chosen)" "true"
check "...and the list shows it" "$r" '"label":"Owner till phone"'
r=$(aget store_admin_mpesa_settings); check "...chosen in the settings too" "$(jget "$r" shop_id)" "7"
PHONE_ID=$(aget store_admin_till_phones "shop_id=7" | python -c "import json,sys; print([p['id'] for p in json.load(sys.stdin)['phones'] if p['label']=='Owner till phone'][0])")
r=$(apost store_admin_add_till_phone '{"shop_id":8,"label":"Other"}'); check "adding to another shop keeps the chosen shop" "$(jget "$r" chosen)" "false"
r=$(aget store_admin_mpesa_settings); check "...still shop 7" "$(jget "$r" shop_id)" "7"
for n in 3 4 5; do apost store_admin_add_till_phone "{\"shop_id\":7,\"label\":\"Phone $n\"}" >/dev/null; done
r=$(apost store_admin_add_till_phone '{"shop_id":7,"label":"Phone 6"}'); check "no more than 5 phones a shop" "$r" "already has 5 phones"
r=$(apost store_admin_remove_till_phone "{\"shop_id\":8,\"phone_id\":$PHONE_ID}"); check "a phone cannot be removed through another shop" "$r" "no such phone"
r=$(apost store_admin_remove_till_phone "{\"shop_id\":7,\"phone_id\":$PHONE_ID}"); check "the owner removes a till phone" "$(jget "$r" success)" "true"; check "...it is gone from the list" "$(echo "$r" | grep -c 'Owner till phone')" "0"
r=$(apost store_admin_save_mpesa_settings '{"shop_id":7}'); check "the owner's shop is chosen" "$(jget "$r" shop_id)" "7"
r=$(cget store_my_orders); check "now the customer can paste the M-Pesa message" "$(jget "$r" orders.0.can_pay_mpesa)" "true"
till_pays MPW0RONG1A 250000 "WANJIRU KAMAU" "254712***678"
r=$(apost store_admin_check_mpesa '{}'); check "a different amount from the right phone is not matched" "$(jget "$r" matched)" "0"
check "...the order still waits" "$(status_of $NM1)" "awaiting_payment"
till_pays QAB1CDE2FG 250050 "WANJIRU KAMAU" "254712***678"
r=$(apost store_admin_check_mpesa '{}'); check "the exact total from the order's phone is matched automatically" "$(jget "$r" matched)" "1"
check "...the order is paid" "$(status_of $NM1)" "paid"
check "...and stays at Paid until the owner updates it" "$(sql "SELECT COUNT(*) FROM $DB.store_order_events WHERE order_id = (SELECT id FROM $DB.store_orders WHERE number='$NM1') AND status = 'processing'")" "0"
check "...the payment is used on that order (no till can use it now)" "$(used_by QAB1CDE2FG)" "Website order $NM1"
check "...the other payment is untouched" "$(used_by MPW0RONG1A)" ""
M=$(mail_last second@example.com); check "the customer is emailed a receipt" "$(jget "$M" subject)" "Receipt for your NexaPOS order $NM1"
check "...with the receipt number" "$(jget "$M" text)" "RECEIPT R-$NM1"; check "...and the M-Pesa code" "$(jget "$M" text)" "by M-Pesa (QAB1CDE2FG)"
check "...and the items" "$(jget "$M" text)" "1 x Barcode scanner"
check "the owner is told" "$(jget "$(mail_last owner@nexapos.test)" subject)" "Shop payment received: $NM1"
r=$(cget store_my_orders); check "the account shows the receipt" "$(jget "$r" orders.0.receipt.number)" "R-$NM1"
check "...paid by M-Pesa" "$(jget "$r" orders.0.receipt.method)" "M-Pesa"; check "...with the code" "$(jget "$r" orders.0.receipt.reference)" "QAB1CDE2FG"
# (owner 2026-12-28 "add a qr code" ... "it just shows the reciet is authentic .. it checks against nexapos servers")
CU=$(jget "$r" orders.0.receipt.check_url); check "the receipt has the link its QR code opens" "$CU" "/account/#check=R-$NM1."
RC=${CU##*.}; check "...with a 16-character code" "$(echo "$RC" | grep -cE '^[0-9a-f]{16}$')" "1"
r=$(get store_receipt_check "r=R-$NM1&c=$RC"); check "scanned: the server says the receipt is authentic" "$(jget "$r" authentic)" "true"
check "...with the receipt number and amount to compare" "$(jget "$r" receipt.number) $(jget "$r" receipt.amount_cents)" "R-$NM1 250050"
check_not "...and nothing about the buyer" "$r" "second@example.com"; check_not "...or the phone" "$r" "0712"; check_not "...or the items" "$r" "Barcode"
r=$(get store_receipt_check "r=r-${NM1,,}&c=${RC^^}"); check "...the same in small letters" "$(jget "$r" authentic)" "true"
r=$(get store_receipt_check "r=R-$NM1&c=0000000000000000"); check "a made-up code is not authentic" "$(jget "$r" success) $(jget "$r" authentic)" "false "
r=$(get store_receipt_check "r=R-$NM1"); check "...nor no code" "$(jget "$r" success)" "false"
r=$(get store_receipt_check "r=R-NX000101-ZZZZ&c=$RC"); check "...nor this code on another receipt number" "$(jget "$r" success)" "false"
check "the receipt email names the buyer by the hidden username" "$(jget "$M" html)" "•••"; check_not "...never the email" "$(jget "$M" html)" ">second@example.com<"
r=$(aget store_admin_orders "q=$NM1"); check "the owner sees the M-Pesa payment on the order" "$(jget "$r" orders.0.mpesa.0.code)" "QAB1CDE2FG"
check "...matched automatically" "$(jget "$r" orders.0.mpesa.0.how)" "auto"
r=$(apost store_admin_check_mpesa '{}'); check "checking again pays nothing twice" "$(jget "$r" matched)" "0"
sql "UPDATE $DB.store_settings SET value = UNIX_TIMESTAMP() WHERE name = 'mpesa_checked_at'"
r=$(cpost store_check_order "{\"number\":\"$(sql "SELECT number FROM $DB.store_orders ORDER BY id DESC LIMIT 1")\"}")
check "a customer's check right after another does not ask the sync server again" "$(sql "SELECT value > UNIX_TIMESTAMP() - 5 FROM $DB.store_settings WHERE name = 'mpesa_checked_at'")" "1"
check "...one record" "$(sql "SELECT COUNT(*) FROM $DB.store_mpesa WHERE code='QAB1CDE2FG'")" "1"

NM2=$(order_confirmed); NM3=$(order_confirmed)
till_pays QZZ9YYY8XW 250050 "WANJIRU KAMAU" "254712***678"
r=$(apost store_admin_check_mpesa '{}'); check "two waiting orders of the same amount and phone: not certain, nothing matched" "$(jget "$r" matched)" "0"
r=$(cpost store_pay_mpesa "{\"number\":\"$NM2\",\"message\":\"hello I paid\"}"); check "a message without a code: asked for the whole message" "$r" "Paste the whole M-Pesa message"
r=$(cpost store_pay_mpesa "{\"number\":\"$NM2\",\"message\":\"QN0TYET123 Confirmed. Ksh2,500.50 sent to NEXAPOS\"}"); check "a code the till phone has not passed on: not yet" "$r" "have not received M-Pesa payment QN0TYET123"
check "...the order still waits" "$(status_of $NM2)" "awaiting_payment"
PASTE="QZZ9YYY8XW Confirmed. Ksh2,500.50 sent to NEXAPOS for account 12345 on 19/12/26 at 5:40 PM. New M-PESA balance is Ksh100.00. Transaction cost, Ksh0.00."
r=$(cpost store_pay_mpesa "{\"number\":\"$NM2\",\"message\":\"$PASTE\"}"); check "the customer pastes their M-Pesa message: paid" "$(jget "$r" order.status)" "paid"
check "...with the receipt" "$(jget "$r" order.receipt.reference)" "QZZ9YYY8XW"
check "...recorded as from the customer's message" "$(sql "SELECT how FROM $DB.store_mpesa WHERE code='QZZ9YYY8XW'")" "customer"
r=$(cpost store_pay_mpesa "{\"number\":\"$NM3\",\"message\":\"$PASTE\"}"); check "the same message on another order: already used" "$r" "already used for another purchase"
check "...that order still waits" "$(status_of $NM3)" "awaiting_payment"
r=$(cpost store_pay_mpesa "{\"number\":\"$NM2\",\"message\":\"$PASTE\"}"); check "pasting again on the paid order is fine" "$(jget "$r" success)" "true"
till_pays QSM4LLL5AA 100000 "WANJIRU KAMAU" "254712***678"
r=$(cpost store_pay_mpesa "{\"number\":\"$NM3\",\"message\":\"qsm4lll5aa confirmed\"}"); check "a payment smaller than the order: refused" "$r" "but the order is KSh 2,500.50"
till_pays QPB7ILL8AB 250050 "JOHN OTIENO" "254799999999" "\"$(echo $NM3 | tr -d '-' | tr 'A-Z' 'a-z')\""
r=$(apost store_admin_check_mpesa '{}'); check "a paybill payment with the order number as account: matched from any phone" "$(jget "$r" matched)" "1"
check "...that order is paid" "$(status_of $NM3)" "paid"

NM4=$(jget "$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P2,\"quantity\":1}],$DEL}")" order.number)
r=$(cpost store_pay_mpesa "{\"number\":\"$NM4\",\"message\":\"$PASTE\"}"); check "an order not yet confirmed: wait for the payment details" "$r" "not confirmed this order yet"
apost store_admin_update_order "{\"number\":\"$NM4\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 555123\",\"notify\":false}" >/dev/null
r=$(apost store_admin_use_mpesa "{\"number\":\"$NM4\",\"code\":\"QAB1CDE2FG\"}"); check "the owner cannot use a code already used" "$r" "already used on Website order $NM1"
r=$(apost store_admin_use_mpesa "{\"number\":\"$NM4\",\"code\":\"QUNKNOWN99\"}"); check "...nor one the till phone never passed on" "$r" "has not passed on a message"
till_pays QOW5NER6CD 250050 "MARY W" "254700000001"
r=$(apost store_admin_use_mpesa "{\"number\":\"$NM4\",\"code\":\"qow5ner6cd\"}"); check "the owner types a code: paid" "$(jget "$r" order.status)" "paid"
check "...recorded as the owner's" "$(sql "SELECT how FROM $DB.store_mpesa WHERE code='QOW5NER6CD'")" "owner"
for i in 1 2 3 4 5 6 7 8 9 10; do cpost store_pay_mpesa "{\"number\":\"$NM4\",\"message\":\"x\"}" >/dev/null; done
NM5=$(order_confirmed)
for i in 1 2 3 4 5 6 7 8 9 10; do cpost store_pay_mpesa "{\"number\":\"$NM5\",\"message\":\"QGUESS000$i Confirmed\"}" >/dev/null; done
r=$(cpost store_pay_mpesa "{\"number\":\"$NM5\",\"message\":\"QOW5NER6CD Confirmed\"}"); check "guessing codes is limited" "$r" "Too many tries"
r=$(apost store_admin_update_order "{\"number\":\"$NM5\",\"status\":\"paid\",\"note\":\"Paid in cash at the shop.\"}"); check "the owner marks an order paid by hand" "$(jget "$r" order.status)" "paid"
M=$(mail_last second@example.com); check "...the customer gets a receipt" "$(jget "$M" subject)" "Receipt for your NexaPOS order $NM5"
check "...saying the payment was confirmed by NexaPOS" "$(jget "$M" text)" "Payment confirmed by NexaPOS"; check "...with the owner's note" "$(jget "$M" text)" "Paid in cash at the shop."
echo "=== choices: storage, colour, condition ==="
r=$(apost store_admin_save_product '{"name":"Phone","price_cents":4000000,"options":{"condition":[{"label":"70%","extra_cents":0}]}}'); check "a condition that is not offered: refused" "$r" "Condition is one of 80%, 85%, 90%, 95%, 99%, Used, Good, Very good, Excellent"
r=$(apost store_admin_save_product '{"name":"Phone 85","price_cents":4000000,"status":"hidden","options":{"condition":[{"label":"85%","extra_cents":0}]}}'); check "85% is a condition (owner 2026-12-21)" "$(aget store_admin_products)" '"label":"85%"'
apost store_admin_delete_product "{\"id\":$(jget "$r" id)}" >/dev/null
r=$(apost store_admin_save_product '{"name":"Phone","price_cents":4000000,"options":{"storage":[{"label":"256GB","extra_cents":0},{"label":"256gb","extra_cents":5}]}}'); check "a choice twice: refused" "$r" "is there twice"
r=$(apost store_admin_save_product '{"name":"Phone","price_cents":4000000,"options":{"condition":[{"label":"80%","extra_cents":-4000000}]}}'); check "a choice costing nothing: refused" "$r" "cheapest choice would cost nothing"
r=$(apost store_admin_save_product '{"name":"Phone","price_cents":4000000,"options":{"storage":[{"label":"","extra_cents":0}]}}'); check "a choice without a name: refused" "$r" "give every choice a name"
r=$(apost store_admin_save_product '{"name":"Phone","price_cents":4000000,"options":{"sizes":[]}}'); check "an unknown group: refused" "$r" "Unknown option group"
OPTS='{"storage":[{"label":"256GB","extra_cents":0},{"label":"512GB","extra_cents":800000}],"colour":[{"label":"Mint","extra_cents":0},{"label":"Graphite","extra_cents":0}],"condition":[{"label":"90%","extra_cents":-500000},{"label":"99%","extra_cents":0}]}'
r=$(apost store_admin_save_product "{\"name\":\"Galaxy Z Flip5\",\"description\":\"Foldable\",\"price_cents\":4178000,\"stock\":5,\"options\":$OPTS}"); PH=$(jget "$r" id); check "a phone with choices is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$PH"); check "the shop shows its storage choices" "$(jget "$r" product.options.storage.1.label)" "512GB"
check "...with the price difference" "$(jget "$r" product.options.storage.1.extra_cents)" "800000"; check "...and its conditions" "$(jget "$r" product.options.condition.0.label)" "90%"
r=$(aget store_admin_products); check "the admin page gets the choices back" "$r" '"label":"Graphite"'
r=$(apost store_admin_save_product "{\"id\":$PH,\"name\":\"Galaxy Z Flip5\",\"description\":\"Foldable\",\"price_cents\":4178000,\"stock\":5}"); check "saving without choices keeps them" "$(jget "$(get store_product "id=$PH")" product.options.colour.0.label)" "Mint"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PH,\"quantity\":1}],$DEL}"); check "ordering it without choosing: refused" "$r" "Choose the storage of Galaxy Z Flip5 again"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PH,\"quantity\":1,\"options\":{\"storage\":\"1TB\",\"colour\":\"Mint\",\"condition\":\"99%\"}}],$DEL}"); check "a choice that is not offered: refused" "$r" "Choose the storage"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PH,\"quantity\":1,\"options\":{\"storage\":\"512GB\",\"colour\":\"Mint\"}}],$DEL}"); check "a group not chosen: refused" "$r" "Choose the condition"
apost store_admin_save_mpesa_settings '{"shop_id":7,"paystack_offered":false}' >/dev/null
check "Paystack switched off: the shop says so" "$(jget "$(get store_products)" paystack)" "false"
r=$(cpost store_place_order "{\"payment\":\"paystack\",\"items\":[{\"product_id\":$PH,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"colour\":\"Mint\",\"condition\":\"99%\"}}],$DEL}"); check "...and a Paystack order is refused" "$r" "not available right now"
ITEMS="[{\"product_id\":$PH,\"quantity\":2,\"options\":{\"storage\":\"512GB\",\"colour\":\"Graphite\",\"condition\":\"90%\"}},{\"product_id\":$PH,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"colour\":\"Mint\",\"condition\":\"99%\"}},{\"product_id\":$PH,\"quantity\":1,\"options\":{\"storage\":\"512GB\",\"colour\":\"Graphite\",\"condition\":\"90%\"}}]"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":$ITEMS,$DEL}"); NO=$(jget "$r" order.number); check "an order with choices is placed" "$(jget "$r" success)" "true"
check "...the same choices make one line" "$(jget "$r" order.items.0.quantity)" "3"
check "...named with the choices" "$(jget "$r" order.items.0.name)" "Galaxy Z Flip5 (512GB, Graphite, 90% new)"
check "...priced with the differences" "$(jget "$r" order.items.0.unit_price_cents)" "4478000"
check "...other choices are another line" "$(jget "$r" order.items.1.name)" "Galaxy Z Flip5 (256GB, Mint, 99% new)"
check "...the total adds up" "$(jget "$r" order.total_cents)" "17612000"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PH,\"quantity\":2,\"options\":{\"storage\":\"256GB\",\"colour\":\"Mint\",\"condition\":\"99%\"}},{\"product_id\":$PH,\"quantity\":4,\"options\":{\"storage\":\"512GB\",\"colour\":\"Mint\",\"condition\":\"99%\"}}],$DEL}"); check "the stock counts every choice of the product together" "$r" "Only 5 Galaxy Z Flip5 left"
check "the owner is told the choices" "$(jget "$(mail_last owner@nexapos.test)" text)" "Galaxy Z Flip5 (512GB, Graphite, 90% new)"

echo "=== (2026-12-20) Used condition, shipping time, how many bought and left ==="
r=$(apost store_admin_save_product '{"name":"Old Phone","price_cents":900000,"stock":4,"shipping_time":"'"$(printf 'x%.0s' $(seq 1 81))"'"}'); check "a shipping time over 80 characters: refused" "$r" "at most 80 characters"
r=$(apost store_admin_save_product '{"name":"Old Phone","price_cents":900000,"stock":4,"shipping_time":"  1-2 days in Nairobi  ","options":{"condition":[{"label":"Used","extra_cents":0},{"label":"95%","extra_cents":200000},{"label":"Very good","extra_cents":100000}]}}'); UP=$(jget "$r" id); check "a product with a Used condition and a shipping time is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$UP"); check "the shop shows the shipping time (trimmed)" "$(jget "$r" product.shipping_time)" "1-2 days in Nairobi"
check "...the Used choice" "$(jget "$r" product.options.condition.0.label)" "Used"
check "...how many are left" "$(jget "$r" product.stock_left)" "4"; check "...none bought yet" "$(jget "$r" product.sold)" "0"
r=$(aget store_admin_products); check "the admin page gets the shipping time back" "$r" '"shipping_time":"1-2 days in Nairobi"'
apost store_admin_save_product "{\"id\":$UP,\"name\":\"Old Phone\",\"price_cents\":900000,\"stock\":4}" >/dev/null
check "saving without the shipping time keeps it" "$(jget "$(get store_product "id=$UP")" product.shipping_time)" "1-2 days in Nairobi"
# (owner 2026-12-21) weeks and months typed short are written out; the owner's other words stay as typed
for pair in "2-3 wks|2-3 weeks" "1 mo|1 month" "1 weeks|1 week" "2 to 3 Months in Mombasa|2 to 3 months in Mombasa" "Same day in Nairobi|Same day in Nairobi"; do
  apost store_admin_save_product "{\"id\":$UP,\"name\":\"Old Phone\",\"price_cents\":900000,\"stock\":4,\"shipping_time\":\"${pair%%|*}\"}" >/dev/null
  check "shipping time '${pair%%|*}' shows as '${pair#*|}'" "$(jget "$(get store_product "id=$UP")" product.shipping_time)" "${pair#*|}"
done
apost store_admin_save_product "{\"id\":$UP,\"name\":\"Old Phone\",\"price_cents\":900000,\"stock\":4,\"shipping_time\":\"1-2 days in Nairobi\"}" >/dev/null
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$UP,\"quantity\":3,\"options\":{\"condition\":\"Used\"}}],$DEL}"); UNO=$(jget "$r" order.number)
check "a Used one is ordered, named just Used" "$(jget "$r" order.items.0.name)" "Old Phone (Used)"
check_not "...not 'Used condition'" "$r" "Used condition"
apost store_admin_update_order "{\"number\":\"$UNO\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 555123\"}" >/dev/null
r=$(apost store_admin_update_order "{\"number\":\"$UNO\",\"status\":\"paid\"}"); check "...paid" "$(jget "$r" order.status)" "paid"
r=$(get store_product "id=$UP"); check "the shop counts it as bought" "$(jget "$r" product.sold)" "3"; check "...and 1 left" "$(jget "$r" product.stock_left)" "1"
check "...the shop list says the same" "$(get store_products | "$PHP" -r '$d=json_decode(stream_get_contents(STDIN),true); foreach($d["products"] as $p){ if($p["id"]==$argv[1]) echo $p["sold"], "/", $p["stock_left"]; }' "$UP")" "3/1"
apost store_admin_save_product "{\"id\":$UP,\"name\":\"Old Phone\",\"price_cents\":900000,\"stock\":1,\"shipping_time\":\"\"}" >/dev/null
check "an empty shipping time takes it away" "$(jget "$(get store_product "id=$UP")" product.shipping_time)" ""
check "another product shows its own count" "$(jget "$(get store_product "id=$PH")" product.stock_left)" "5"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$UP,\"quantity\":1,\"options\":{\"condition\":\"Very good\"}}],$DEL}"); check "Very good is named 'Very good condition'" "$(jget "$r" order.items.0.name)" "Old Phone (Very good condition)"
check "...priced with its difference" "$(jget "$r" order.items.0.unit_price_cents)" "1000000"
apost store_admin_update_order "{\"number\":\"$UNO\",\"status\":\"cancelled\"}" >/dev/null
check "a cancelled order no longer counts as bought" "$(jget "$(get store_product "id=$UP")" product.sold)" "0"

echo "=== (2026-12-21) last-mile delivery ==="
sql "UPDATE $DB.store_orders SET created_at = DATE_SUB(created_at, INTERVAL 2 HOUR)"
r=$(apost store_admin_save_delivery_fees '{"regions":[{"region":"Nairobi","phone":35000,"laptop":75000},{"region":"nairobi","phone":1,"laptop":1}]}'); check "a place twice: refused" "$r" "twice"
r=$(apost store_admin_save_delivery_fees '{"regions":[{"region":"Somewhere else","phone":1,"laptop":1}]}'); check "the other-places name: refused" "$r" "always offered"
r=$(apost store_admin_save_delivery_fees '{"regions":[{"region":"Nairobi","phone":-5,"laptop":1}]}'); check "a fee below 0: refused" "$r" "from 0 to 100,000"
r=$(apost store_admin_save_delivery_fees '{"regions":[{"region":"Nairobi","phone":"350","laptop":1}]}'); check "a fee as text: refused" "$r" "from 0 to 100,000"
r=$(apost store_admin_save_delivery_fees '{"regions":[{"region":"","phone":1,"laptop":1}]}'); check "a place without a name: refused" "$r" "a name"
r=$(apost store_admin_save_delivery_fees '{"regions":[{"region":"Testville","phone":0,"laptop":0},{"region":"Nairobi","phone":35000,"laptop":75000},{"region":"Mombasa","phone":null,"laptop":100000}]}')
r=$(get store_admin_delivery_fees); check "the admin fees need the admin" "$r" '"success":false'
r=$(get store_products); check_not "...a Kisii the owner removed is not added back" "$r" '"region":"Kisii"'
r=$(apost store_admin_save_product '{"name":"Test phone","price_cents":2000000,"stock":9,"category":"Phones"}'); DPH=$(jget "$r" id)
r=$(apost store_admin_save_product '{"name":"Test laptop","price_cents":5000000,"stock":9,"category":"Laptops"}'); DLP=$(jget "$r" id)
r=$(get store_product "id=$DLP"); check "a product in Laptops pays the laptop fees" "$(jget "$r" product.delivery_kind)" "laptop"
r=$(get store_product "id=$DPH"); check "...a phone the phone fees" "$(jget "$r" product.delivery_kind)" "phone"
r=$(apost store_admin_save_product "{\"id\":$DPH,\"name\":\"Test phone\",\"price_cents\":2000000,\"stock\":9,\"delivery_kind\":\"truck\"}"); check "an unknown delivery kind: refused" "$r" "which delivery fees"
ND='"delivery":{"name":"Achieng","phone":"0712000111","address":"Ngong Road","town":"Nairobi"'
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND}}"); check "no region: refused" "$r" "Choose the region"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Atlantis\"}}"); check "a region not on the list: refused" "$r" "list has changed"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":2}],$ND,\"region\":\"nairobi\"}}")
check "a phone to Nairobi: KSh 350 last-mile delivery" "$(jget "$r" order.delivery_fee_cents)" "35000"
check "...once for 2 phones, added to the total" "$(jget "$r" order.total_cents)" "4035000"
check "...the items apart" "$(jget "$r" order.items_cents)" "4000000"
check "...the region as written in the list" "$(jget "$r" order.delivery_region)" "Nairobi"
D1=$(jget "$r" order.number)
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1},{\"product_id\":$DLP,\"quantity\":1}],$ND,\"region\":\"Nairobi\"}}")
check "a phone and a laptop: one fee, the highest (KSh 750)" "$(jget "$r" order.delivery_fee_cents)" "75000"
check "...total" "$(jget "$r" order.total_cents)" "7075000"
D2=$(jget "$r" order.number)
apost store_admin_save_mpesa_settings '{"shop_id":7,"paystack_offered":true}' >/dev/null
# (owner 2026-12-21) "allow the client to pay for the order and an invoice will be sent later" for the delivery fee
r=$(cpost store_place_order "{\"payment\":\"paystack\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Mombasa\"}}"); DI=$(jget "$r" order.number)
check "a phone to Mombasa (no fee set): paying now is taken" "$(jget "$r" order.status)" "pending_payment"
check "...for the items" "$(jget "$r" order.total_cents)" "2000000"; check "...the fee still to set" "$(jget "$r" order.delivery_fee_pending)" "true"
REFI=$(sql "SELECT p.reference FROM $DB.store_payments p JOIN $DB.store_orders o ON o.id=p.order_id WHERE o.number='$DI'")
check "...Paystack is asked for the items" "$(jget "$(curl -s "$FP/_test/payload?reference=$REFI")" amount)" "2000000"
curl -s -X POST "$FP/_test/set" -d "{\"reference\":\"$REFI\",\"status\":\"success\"}" >/dev/null
r=$(cpost store_check_order "{\"number\":\"$DI\"}"); check "...paid" "$(jget "$r" order.status)" "paid"
check "...the fee still to set" "$(jget "$r" order.delivery_fee_pending)" "true"
r=$(apost store_admin_update_order "{\"number\":\"$DI\",\"status\":\"processing\"}"); check "the owner cannot move it on without the fee" "$r" "gets an invoice for the delivery"
r=$(apost store_admin_update_order "{\"number\":\"$DI\",\"status\":\"cancelled\",\"delivery_fee_cents\":50000}"); check "...nor set it and cancel at once" "$r" "not both"
BEFORE_INV=$(mail_count "$(jget "$(cget store_me)" customer.email)")
r=$(apost store_admin_update_order "{\"number\":\"$DI\",\"status\":\"paid\",\"delivery_fee_cents\":120000}")
check "the owner sets the fee: invoiced" "$(jget "$r" order.delivery_fee_cents)" "120000"
check "...the total now has it" "$(jget "$r" order.total_cents)" "2120000"
check "...the items are paid" "$(jget "$r" order.paid_cents)" "2000000"; check "...the fee is left to pay" "$(jget "$r" order.balance_cents)" "120000"
check "...due now" "$(jget "$r" order.due_now_cents)" "120000"; check "...still paid (the items)" "$(jget "$r" order.status)" "paid"
check "...the first payment is kept for the receipt" "$(sql "SELECT CONCAT(amount_cents, ' ', method, ' ', reference) FROM $DB.store_order_payments p JOIN $DB.store_orders o ON o.id = p.order_id WHERE o.number = '$DI'")" "2000000 Paystack $REFI"
M=$(mail_last "$(jget "$(cget store_me)" customer.email)")
check "...the customer gets an invoice" "$(jget "$M" subject)" "Invoice for delivery: NexaPOS order $DI (KSh 1,200)"
check "...one email" "$(mail_count "$(jget "$(cget store_me)" customer.email)")" "$((BEFORE_INV + 1))"
check "...saying what to pay" "$(jget "$M" text)" "To pay now: KSh 1,200"; check "...in the new look" "$(jget "$M" html)" "Pay the delivery fee</a>"
r=$(cget store_my_orders); check "the customer can pay it with M-Pesa on the order" "$(echo "$r" | "$PHP" -r '$j=json_decode(stream_get_contents(STDIN),true); foreach ($j["orders"] as $o) if ($o["number"]===$argv[1]) echo json_encode([$o["can_pay_mpesa"], $o["due_now_cents"]]);' "$DI")" "[true,120000]"
r=$(apost store_admin_update_order "{\"number\":\"$DI\",\"status\":\"paid\",\"delivery_fee_cents\":90000}"); check "the fee cannot change once invoiced" "$r" "set already"
r=$(apost store_admin_update_order "{\"number\":\"$DI\",\"status\":\"processing\"}"); check "...the order moves on" "$(jget "$r" order.status)" "processing"
r=$(apost store_admin_update_order "{\"number\":\"$DI\",\"status\":\"paid\"}"); check "the owner marks the delivery fee paid" "$(jget "$r" order.balance_cents)" "0"
M=$(mail_last "$(jget "$(cget store_me)" customer.email)"); check "...the receipt lists both payments" "$(jget "$M" text)" "Payment 2: KSh 1,200 by Confirmed by NexaPOS"
check "...fully paid" "$(jget "$M" text)" "Fully paid"
r=$(cpost store_place_order "{\"payment\":\"paystack\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Mombasa\"}}"); DJ=$(jget "$r" order.number)
r=$(apost store_admin_update_order "{\"number\":\"$DJ\",\"status\":\"paid\"}"); check "the owner may mark a pay-now order paid before the fee" "$(jget "$r" order.status)" "paid"
r=$(apost store_admin_update_order "{\"number\":\"$DJ\",\"status\":\"paid\",\"delivery_fee_cents\":0}"); check "a free delivery: nothing more to pay" "$(jget "$r" order.delivery_fee_cents):$(jget "$r" order.balance_cents):$(jget "$r" order.total_cents)" "0:0:2000000"
check "...not split" "$(sql "SELECT IFNULL(parts,'none') FROM $DB.store_orders WHERE number = '$DJ'")" "none"
check "...the customer is told" "$(jget "$(mail_last "$(jget "$(cget store_me)" customer.email)")" text)" "free. Nothing more to pay."
for n in $DI $DJ; do apost store_admin_update_order "{\"number\":\"$n\",\"status\":\"cancelled\"}" >/dev/null; done
apost store_admin_save_mpesa_settings '{"shop_id":7,"paystack_offered":false}' >/dev/null
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Mombasa\"}}")
check "...as an order request: taken, the fee still to set" "$(jget "$r" order.delivery_fee_pending)" "true"
check "...the total is the items so far" "$(jget "$r" order.total_cents)" "2000000"
D3=$(jget "$r" order.number)
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DLP,\"quantity\":1}],$ND,\"region\":\"Mombasa\"}}"); check "a laptop to Mombasa: KSh 1,000" "$(jget "$r" order.delivery_fee_cents)" "100000"
D4=$(jget "$r" order.number)
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DLP,\"quantity\":1}],$ND,\"region\":\"Somewhere else\"}}"); check "somewhere else: the fee is set by the owner" "$(jget "$r" order.delivery_fee_pending)" "true"
D5=$(jget "$r" order.number)
check "the owner's email says the fee is still to set" "$(jget "$(mail_last owner@nexapos.test)" text)" "we tell you the fee when we confirm"
r=$(apost store_admin_update_order "{\"number\":\"$D3\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 123456\"}"); check "approving without the fee: refused" "$r" "delivery fee to Mombasa first"
r=$(apost store_admin_update_order "{\"number\":\"$D3\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 123456\",\"delivery_fee_cents\":\"500\"}"); check "a fee as text: refused" "$r" "from 0 to 100,000"
r=$(apost store_admin_update_order "{\"number\":\"$D3\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 123456\",\"delivery_fee_cents\":120000}")
check "approved with the fee" "$(jget "$r" order.delivery_fee_cents)" "120000"
check "...added to the total" "$(jget "$r" order.total_cents)" "2120000"
check "...no longer pending" "$(jget "$r" order.delivery_fee_pending)" "false"
check "...the update says it" "$r" "Last-mile delivery to Mombasa: KSh 1,200. Total to pay: KSh 21,200."
r=$(apost store_admin_update_order "{\"number\":\"$D3\",\"status\":\"awaiting_payment\",\"delivery_fee_cents\":100000}"); check "the fee can change before paying" "$(jget "$r" order.total_cents)" "2100000"
r=$(apost store_admin_update_order "{\"number\":\"$D5\",\"status\":\"paid\"}"); check "marking paid without the fee: refused" "$r" "delivery fee first"
r=$(apost store_admin_update_order "{\"number\":\"$D5\",\"status\":\"cancelled\"}"); check "cancelling without the fee: fine" "$(jget "$r" order.status)" "cancelled"
r=$(apost store_admin_update_order "{\"number\":\"$D1\",\"status\":\"paid\"}"); check "a known fee: paid as usual" "$(jget "$r" order.status)" "paid"
check "the receipt shows the delivery" "$(jget "$(mail_last "$(jget "$(cget store_me)" customer.email)")" text)" "Last-mile delivery (Nairobi): KSh 350"
r=$(apost store_admin_update_order "{\"number\":\"$D1\",\"status\":\"paid\",\"delivery_fee_cents\":0}"); check "after paying the fee stays" "$r" "set already (KSh 350)"
for n in $D2 $D3 $D4; do apost store_admin_update_order "{\"number\":\"$n\",\"status\":\"cancelled\"}" >/dev/null; done
echo "--- (2026-12-21) every Kenyan town in the delivery choice"
sql "UPDATE $DB.store_orders SET created_at = DATE_SUB(created_at, INTERVAL 2 HOUR)"   # earlier test orders do not count towards the hourly limit
r=$(get store_products); check "the shop lists the Kenyan towns by county" "$(jget "$r" delivery.towns.0.county)" "Nairobi"; check "...Naivasha among them" "$r" '"Naivasha"'
check "...Makueni's fee covers its towns" "$(jget "$r" delivery.county_wide)" '"Makueni"'; check_not "...Nakuru's does not (it is the town)" "$(jget "$r" delivery.county_wide)" '"Nakuru"'
apost store_admin_save_delivery_fees '{"regions":[{"region":"Testville","phone":0,"laptop":0},{"region":"Nairobi","phone":35000,"laptop":75000},{"region":"Mombasa","phone":null,"laptop":100000},{"region":"Makueni","phone":100000,"laptop":75000},{"region":"Nakuru","phone":35000,"laptop":75000},{"region":"Gilgil","phone":60000,"laptop":null}]}' >/dev/null
TW=()
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Westlands\"}}"); TW+=("$(jget "$r" order.number)")
check "an area of Nairobi pays the Nairobi fee" "$(jget "$r" order.delivery_fee_cents)" "35000"; check "...the town is kept on the order" "$(jget "$r" order.delivery_region)" "Westlands"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"wote\"}}"); TW+=("$(jget "$r" order.number)")
check "a town in Makueni county pays the Makueni fee" "$(jget "$r" order.delivery_fee_cents)" "100000"; check "...written as on the list" "$(jget "$r" order.delivery_region)" "Wote"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Naivasha\"}}"); TW+=("$(jget "$r" order.number)")
check "Naivasha does not take Nakuru town's fee: the owner confirms it" "$(jget "$r" order.delivery_fee_pending)" "true"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Gilgil\"}}"); TW+=("$(jget "$r" order.number)")
check "a town with its own fee pays it" "$(jget "$r" order.delivery_fee_cents)" "60000"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DLP,\"quantity\":1}],$ND,\"region\":\"Gilgil\"}}"); TW+=("$(jget "$r" order.number)")
check "...its empty laptop fee is confirmed first (not taken from Nakuru)" "$(jget "$r" order.delivery_fee_pending)" "true"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$DPH,\"quantity\":1}],$ND,\"region\":\"Garissa\"}}"); TW+=("$(jget "$r" order.number)")
check "a town with no fee anywhere: the owner confirms it" "$(jget "$r" order.delivery_fee_pending)" "true"; check "...for Garissa" "$(jget "$r" order.delivery_region)" "Garissa"
for n in "${TW[@]}"; do apost store_admin_update_order "{\"number\":\"$n\",\"status\":\"cancelled\",\"notify\":false}" >/dev/null; done
apost store_admin_save_delivery_fees '{"regions":[{"region":"Testville","phone":0,"laptop":0},{"region":"Nairobi","phone":35000,"laptop":75000},{"region":"Mombasa","phone":null,"laptop":100000}]}' >/dev/null

echo "=== (2026-12-20) RAM choices ==="
# (the customer has placed many test orders by now: the 10-orders-an-hour limit would refuse the next ones)
sql "UPDATE $DB.store_orders SET created_at = DATE_SUB(created_at, INTERVAL 2 HOUR)"
r=$(apost store_admin_save_product '{"name":"Laptop","price_cents":3000000,"stock":3,"options":{"storage":[{"label":"256GB","extra_cents":0}],"ram":[{"label":"8GB","extra_cents":0},{"label":"16GB RAM","extra_cents":500000}]}}'); LP=$(jget "$r" id); check "a product with RAM choices is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$LP"); check "the shop shows the RAM choices" "$(jget "$r" product.options.ram.1.label)" "16GB RAM"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$LP,\"quantity\":1,\"options\":{\"storage\":\"256GB\"}}],$DEL}"); check "ordering without the RAM: refused" "$r" "Choose the ram of Laptop"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$LP,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"ram\":\"8GB\"}},{\"product_id\":$LP,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"ram\":\"16GB RAM\"}}],$DEL}")
check "the RAM is named after the storage, with the word RAM" "$(jget "$r" order.items.0.name)" "Laptop (256GB, 8GB RAM)"
check "...not twice when the choice already says RAM" "$(jget "$r" order.items.1.name)" "Laptop (256GB, 16GB RAM)"
check "...priced with its difference" "$(jget "$r" order.items.1.unit_price_cents)" "3500000"
apost store_admin_update_order "{\"number\":\"$(jget "$r" order.number)\",\"status\":\"cancelled\"}" >/dev/null

echo "=== (2026-12-21) a price for each storage + condition pair; "80% new" ==="
PT_OPTS='"storage":[{"label":"128GB","extra_cents":0},{"label":"256GB","extra_cents":0}],"condition":[{"label":"80%","extra_cents":0},{"label":"95%","extra_cents":0},{"label":"Good","extra_cents":0}]'
r=$(apost store_admin_save_product "{\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"options\":{\"condition\":[{\"label\":\"80%\",\"extra_cents\":0}],\"prices\":[{\"storage\":\"128GB\",\"condition\":\"80%\",\"extra_cents\":0}]}}"); check "a price table without storage sizes: refused" "$r" "has no storage choices"
r=$(apost store_admin_save_product "{\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"options\":{$PT_OPTS,\"prices\":[{\"storage\":\"512GB\",\"condition\":\"80%\",\"extra_cents\":0}]}}"); check "a price for a storage size it does not have: refused" "$r" "does not have"
r=$(apost store_admin_save_product "{\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"options\":{$PT_OPTS,\"prices\":[{\"storage\":\"128GB\",\"condition\":\"80%\",\"extra_cents\":0},{\"storage\":\"128GB\",\"condition\":\"80%\",\"extra_cents\":5}]}}"); check "a pair priced twice: refused" "$r" "128GB 80% new has two prices"
r=$(apost store_admin_save_product "{\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"options\":{$PT_OPTS,\"prices\":[{\"storage\":\"128GB\",\"condition\":\"80%\",\"extra_cents\":\"x\"}]}}"); check "a price that is not a number: refused" "$r" "could not be read"
r=$(apost store_admin_save_product "{\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"options\":{$PT_OPTS,\"prices\":[{\"storage\":\"128GB\",\"condition\":\"80%\",\"extra_cents\":-3000000}]}}"); check "a pair costing nothing: refused" "$r" "cheapest choice would cost nothing"
# 128GB: 80% 30,000 / 95% 36,000 / Good not sold; 256GB: 80% 38,000 / 95% 45,000 / Good 41,000; the storage+condition extras sent are ignored
PT_OPTS2='"storage":[{"label":"128GB","extra_cents":0},{"label":"256GB","extra_cents":900000}],"colour":[{"label":"Blue","extra_cents":0},{"label":"Gold","extra_cents":50000}],"condition":[{"label":"80%","extra_cents":0},{"label":"95%","extra_cents":100},{"label":"Good","extra_cents":0}]'
PRICES='[{"storage":"128GB","condition":"80%","extra_cents":0},{"storage":"128GB","condition":"95%","extra_cents":600000},{"storage":"256GB","condition":"80%","extra_cents":800000},{"storage":"256GB","condition":"95%","extra_cents":1500000},{"storage":"256GB","condition":"Good","extra_cents":1100000}]'
r=$(apost store_admin_save_product "{\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"options\":{$PT_OPTS2,\"prices\":$PRICES}}"); PP=$(jget "$r" id); check "a product with a price for each pair is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$PP")
check "the shop is given the pairs" "$(jget "$r" product.options.prices.3.extra_cents)" "1500000"
check "...and the storage choice itself adds nothing" "$(jget "$r" product.options.storage.1.extra_cents)" "0"
check "...nor the condition choice" "$(jget "$r" product.options.condition.1.extra_cents)" "0"
check "...the colour keeps its own difference" "$(jget "$r" product.options.colour.1.extra_cents)" "50000"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PP,\"quantity\":1,\"options\":{\"storage\":\"128GB\",\"colour\":\"Blue\",\"condition\":\"Good\"}}],$DEL}"); check "a pair that is not sold: refused" "$r" "is no longer sold in 128GB Good condition"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PP,\"quantity\":1,\"options\":{\"storage\":\"128GB\",\"colour\":\"Blue\",\"condition\":\"95%\"}},{\"product_id\":$PP,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"colour\":\"Gold\",\"condition\":\"80%\"}},{\"product_id\":$PP,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"colour\":\"Blue\",\"condition\":\"Good\"}}],$DEL}")
check "128GB 95% costs its own price" "$(jget "$r" order.items.0.unit_price_cents)" "3600000"
check "...and is worded 95% new" "$(jget "$r" order.items.0.name)" "Pair Phone (128GB, Blue, 95% new)"
check "256GB 80% in Gold: the pair's price plus the colour's" "$(jget "$r" order.items.1.unit_price_cents)" "3850000"
check "...worded 80% new" "$(jget "$r" order.items.1.name)" "Pair Phone (256GB, Gold, 80% new)"
check "a worded condition keeps 'condition'" "$(jget "$r" order.items.2.name)" "Pair Phone (256GB, Blue, Good condition)"
check "...at its own price" "$(jget "$r" order.items.2.unit_price_cents)" "4100000"
apost store_admin_update_order "{\"number\":\"$(jget "$r" order.number)\",\"status\":\"cancelled\"}" >/dev/null
r=$(apost store_admin_save_product "{\"id\":$PP,\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"sale_price_cents\":2500000}"); check "a discount on a product with pairs is saved" "$(jget "$r" success)" "true"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PP,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"colour\":\"Blue\",\"condition\":\"95%\"}}],$DEL}")
check "...and takes the same shillings off each pair" "$(jget "$r" order.items.0.unit_price_cents)" "4000000"
apost store_admin_update_order "{\"number\":\"$(jget "$r" order.number)\",\"status\":\"cancelled\"}" >/dev/null
r=$(apost store_admin_save_product "{\"id\":$PP,\"name\":\"Pair Phone\",\"price_cents\":3000000,\"stock\":9,\"sale_price_cents\":null,\"options\":{$PT_OPTS2}}"); check "the price table can be turned off" "$(jget "$r" success)" "true"
r=$(get store_product "id=$PP"); check "...the pairs are gone" "$(jget "$r" product.options.prices)" ""
apost store_admin_save_product "{\"id\":$PP,\"name\":\"Pair Phone\",\"price_cents\":3000000,\"status\":\"hidden\"}" >/dev/null

echo "=== (owner 2026-12-28) a price for each mix of any groups: storage + colour (512GB only in Natural Titanium) ==="
CO_OPTS='"storage":[{"label":"256GB","extra_cents":0},{"label":"512GB","extra_cents":0}],"colour":[{"label":"Black Titanium","extra_cents":0},{"label":"Natural Titanium","extra_cents":0}],"condition":[{"label":"95%","extra_cents":0},{"label":"Good","extra_cents":0}]'
r=$(apost store_admin_save_product "{\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{$CO_OPTS,\"prices\":[{\"storage\":\"256GB\",\"extra_cents\":0}]}}"); check "a table for one group only: refused" "$r" "at least two groups"
r=$(apost store_admin_save_product "{\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{\"storage\":[{\"label\":\"256GB\",\"extra_cents\":0}],\"prices\":[{\"storage\":\"256GB\",\"colour\":\"Blue\",\"extra_cents\":0}]}}"); check "a table for colour without colours: refused" "$r" "has no colour choices"
r=$(apost store_admin_save_product "{\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{$CO_OPTS,\"prices\":[{\"storage\":\"256GB\",\"colour\":\"Black Titanium\",\"extra_cents\":0},{\"storage\":\"512GB\",\"condition\":\"Good\",\"extra_cents\":0}]}}"); check "rows for different groups: refused" "$r" "choice the product does not have"
r=$(apost store_admin_save_product "{\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{$CO_OPTS,\"prices\":[{\"storage\":\"256GB\",\"colour\":\"Black Titanium\",\"extra_cents\":0},{\"storage\":\"512GB\",\"colour\":\"Natural Titanium\",\"condition\":\"Good\",\"extra_cents\":0}]}}"); check "a row with a group more: refused" "$r" "same groups"
r=$(apost store_admin_save_product "{\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{$CO_OPTS,\"prices\":[{\"storage\":\"256GB\",\"colour\":\"Gold\",\"extra_cents\":0}]}}"); check "a colour it does not have: refused" "$r" "choice the product does not have"
r=$(apost store_admin_save_product "{\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{$CO_OPTS,\"prices\":[{\"storage\":\"512GB\",\"colour\":\"Natural Titanium\",\"extra_cents\":0},{\"storage\":\"512GB\",\"colour\":\"Natural Titanium\",\"extra_cents\":1}]}}"); check "a mix priced twice: refused" "$r" "512GB Natural Titanium has two prices"
# 256GB: both colours 90,000 / 92,000; 512GB: Natural Titanium only, 110,000; Good condition is 3,000 less (its own difference: not in the table)
CO_OPTS2='"storage":[{"label":"256GB","extra_cents":0},{"label":"512GB","extra_cents":700000}],"colour":[{"label":"Black Titanium","extra_cents":500000},{"label":"Natural Titanium","extra_cents":0}],"condition":[{"label":"95%","extra_cents":0},{"label":"Good","extra_cents":-300000}]'
CO_PRICES='[{"storage":"256GB","colour":"Black Titanium","extra_cents":0},{"storage":"256GB","colour":"Natural Titanium","extra_cents":200000},{"storage":"512GB","colour":"Natural Titanium","extra_cents":2000000}]'
r=$(apost store_admin_save_product "{\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{$CO_OPTS2,\"prices\":$CO_PRICES}}"); CP=$(jget "$r" id); check "a product with a price for each storage + colour is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$CP")
check "the shop is given the storage + colour prices" "$(jget "$r" product.options.prices.2.colour)" "Natural Titanium"
check "...without a condition in the rows" "$(jget "$r" product.options.prices.2.condition)" ""
check "...the storage choice adds nothing itself" "$(jget "$r" product.options.storage.1.extra_cents)" "0"
check "...nor the colour choice" "$(jget "$r" product.options.colour.0.extra_cents)" "0"
check "...the condition keeps its own difference" "$(jget "$r" product.options.condition.1.extra_cents)" "-300000"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$CP,\"quantity\":1,\"options\":{\"storage\":\"512GB\",\"colour\":\"Black Titanium\",\"condition\":\"95%\"}}],$DEL}"); check "512GB in Black Titanium (not sold): refused" "$r" "is no longer sold in 512GB Black Titanium"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$CP,\"quantity\":1,\"options\":{\"storage\":\"512GB\",\"colour\":\"Natural Titanium\",\"condition\":\"95%\"}},{\"product_id\":$CP,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"colour\":\"Black Titanium\",\"condition\":\"Good\"}},{\"product_id\":$CP,\"quantity\":1,\"options\":{\"storage\":\"256GB\",\"colour\":\"Natural Titanium\",\"condition\":\"95%\"}}],$DEL}")
check "512GB Natural Titanium costs its own price" "$(jget "$r" order.items.0.unit_price_cents)" "11000000"
check "...worded with its choices" "$(jget "$r" order.items.0.name)" "Combo Phone (512GB, Natural Titanium, 95% new)"
check "256GB Black Titanium Good: its price less the condition's 3,000" "$(jget "$r" order.items.1.unit_price_cents)" "8700000"
check "256GB Natural Titanium: its own price" "$(jget "$r" order.items.2.unit_price_cents)" "9200000"
apost store_admin_update_order "{\"number\":\"$(jget "$r" order.number)\",\"status\":\"cancelled\"}" >/dev/null
# three groups: storage + colour + condition
CO_PRICES3='[{"storage":"512GB","colour":"Natural Titanium","condition":"95%","extra_cents":2500000},{"storage":"256GB","colour":"Black Titanium","condition":"Good","extra_cents":0}]'
r=$(apost store_admin_save_product "{\"id\":$CP,\"name\":\"Combo Phone\",\"price_cents\":9000000,\"stock\":5,\"options\":{$CO_OPTS2,\"prices\":$CO_PRICES3}}"); check "a table for storage + colour + condition is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$CP"); check "...the condition no longer adds its own difference" "$(jget "$r" product.options.condition.1.extra_cents)" "0"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$CP,\"quantity\":1,\"options\":{\"storage\":\"512GB\",\"colour\":\"Natural Titanium\",\"condition\":\"Good\"}}],$DEL}"); check "a mix of three not in the table: refused" "$r" "is no longer sold in 512GB Natural Titanium Good condition"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$CP,\"quantity\":1,\"options\":{\"storage\":\"512GB\",\"colour\":\"Natural Titanium\",\"condition\":\"95%\"}}],$DEL}"); check "a mix of three in the table: its price" "$(jget "$r" order.items.0.unit_price_cents)" "11500000"
apost store_admin_update_order "{\"number\":\"$(jget "$r" order.number)\",\"status\":\"cancelled\"}" >/dev/null
apost store_admin_save_product "{\"id\":$CP,\"name\":\"Combo Phone\",\"price_cents\":9000000,\"status\":\"hidden\"}" >/dev/null

echo "=== (owner 2026-12-28) version choices ==="
r=$(apost store_admin_save_product '{"name":"Version Phone","price_cents":3000000,"stock":3,"options":{"colour":[{"label":"Blue","extra_cents":0}],"version":[{"label":"UK version","extra_cents":0},{"label":"Dual SIM","extra_cents":250000}],"storage":[{"label":"128GB","extra_cents":0}]}}'); VP=$(jget "$r" id); check "a product with version choices is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$VP"); check "the shop shows the version choices" "$(jget "$r" product.options.version.1.label)" "Dual SIM"
check "...with their price difference" "$(jget "$r" product.options.version.1.extra_cents)" "250000"
r=$(apost store_admin_save_product '{"name":"Bad Version","price_cents":100,"stock":1,"options":{"version":[{"label":"UK","extra_cents":0},{"label":"uk","extra_cents":0}]}}'); check "...the same version twice: refused" "$r" 'Version: \"uk\" is there twice'
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$VP,\"quantity\":1,\"options\":{\"storage\":\"128GB\",\"colour\":\"Blue\"}}],$DEL}"); check "ordering without the version: refused" "$r" "Choose the version of Version Phone"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$VP,\"quantity\":1,\"options\":{\"storage\":\"128GB\",\"version\":\"Dual SIM\",\"colour\":\"Blue\"}}],$DEL}")
check "the version is named after storage, before the colour, as typed" "$(jget "$r" order.items.0.name)" "Version Phone (128GB, Dual SIM, Blue)"
check "...priced with its difference" "$(jget "$r" order.items.0.unit_price_cents)" "3250000"
apost store_admin_update_order "{\"number\":\"$(jget "$r" order.number)\",\"status\":\"cancelled\"}" >/dev/null

echo "=== (2026-12-20) discounts ==="
TOMORROW_D=$("$PHP" -r 'echo (new DateTime("tomorrow", new DateTimeZone("Africa/Nairobi")))->format("Y-m-d");')
r=$(apost store_admin_save_product '{"name":"Sale Phone","price_cents":2000000,"stock":5,"sale_price_cents":2000000}'); check "a discount not below the usual price: refused" "$r" "below the usual price"
r=$(apost store_admin_save_product '{"name":"Sale Phone","price_cents":2000000,"stock":5,"sale_price_cents":0}'); check "a discount of 0: refused" "$r" "must be above 0"
r=$(apost store_admin_save_product '{"name":"Sale Phone","price_cents":2000000,"stock":5,"sale_price_cents":1500000,"sale_ends":"2020-01-01"}'); check "a last day in the past: refused" "$r" "from today to a year ahead"
r=$(apost store_admin_save_product '{"name":"Sale Phone","price_cents":2000000,"stock":5,"sale_price_cents":1500000,"sale_ends":"2026-02-30"}'); check "a day that does not exist: refused" "$r" "from today to a year ahead"
r=$(apost store_admin_save_product "{\"name\":\"Sale Phone\",\"price_cents\":2000000,\"stock\":5,\"sale_price_cents\":1500000,\"sale_ends\":\"$TOMORROW_D\",\"options\":{\"condition\":[{\"label\":\"Good\",\"extra_cents\":0},{\"label\":\"Excellent\",\"extra_cents\":300000}]}}"); SP_ID=$(jget "$r" id)
check "a product with a discount until tomorrow is saved" "$(jget "$r" success)" "true"
r=$(get store_product "id=$SP_ID"); check "the shop sells it at the discount" "$(jget "$r" product.price_cents)" "1500000"
check "...shows the usual price" "$(jget "$r" product.was_price_cents)" "2000000"; check "...and the last day" "$(jget "$r" product.sale_ends)" "$TOMORROW_D"
r=$(aget store_admin_products); check "the admin page sees it on sale" "$(echo "$r" | "$PHP" -r '$d=json_decode(stream_get_contents(STDIN),true); foreach($d["products"] as $p){ if($p["id"]==$argv[1]) echo json_encode([$p["on_sale"],$p["sale_price_cents"],$p["sale_ends"],$p["price_cents"]]); }' "$SP_ID")" "[true,1500000,\"$TOMORROW_D\",2000000]"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$SP_ID,\"quantity\":2,\"options\":{\"condition\":\"Excellent\"}}],$DEL}"); SNO=$(jget "$r" order.number)
check "an order is charged the discount (+ the choice)" "$(jget "$r" order.items.0.unit_price_cents)" "1800000"; check "...the total too" "$(jget "$r" order.total_cents)" "3600000"
apost store_admin_update_order "{\"number\":\"$SNO\",\"status\":\"cancelled\"}" >/dev/null
apost store_admin_save_product "{\"id\":$SP_ID,\"name\":\"Sale Phone\",\"price_cents\":2000000,\"stock\":5}" >/dev/null
check "saving without the discount fields keeps the discount" "$(jget "$(get store_product "id=$SP_ID")" product.price_cents)" "1500000"
r=$(apost store_admin_save_product "{\"id\":$SP_ID,\"name\":\"Sale Phone\",\"price_cents\":2000000,\"stock\":5,\"sale_price_cents\":1}"); check "a discount of KSh 0.01 is allowed (no choice costs less)" "$(jget "$r" success)" "true"
apost store_admin_save_product "{\"id\":$SP_ID,\"name\":\"Sale Phone\",\"price_cents\":2000000,\"stock\":5,\"options\":{\"condition\":[{\"label\":\"Used\",\"extra_cents\":-500000},{\"label\":\"Good\",\"extra_cents\":0}]},\"sale_price_cents\":1500000}" >/dev/null
r=$(apost store_admin_save_product "{\"id\":$SP_ID,\"name\":\"Sale Phone\",\"price_cents\":2000000,\"stock\":5,\"sale_price_cents\":400000}"); check "a discount that makes a saved choice cost nothing: refused" "$r" "cheapest choice would cost nothing"
r=$(apost store_admin_save_product "{\"id\":$SP_ID,\"name\":\"Sale Phone\",\"price_cents\":2000000,\"stock\":5,\"sale_price_cents\":400000,\"options\":{\"condition\":[{\"label\":\"Used\",\"extra_cents\":-500000}]}}"); check "...also with the choices sent" "$r" "cheapest choice would cost nothing"
check "no discount end: until removed" "$(jget "$(get store_product "id=$SP_ID")" product.sale_ends)" "null"
sql "UPDATE $DB.store_products SET sale_ends_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = $SP_ID"
r=$(get store_product "id=$SP_ID"); check "after the last day the usual price is back" "$(jget "$r" product.price_cents)" "2000000"; check "...nothing crossed out" "$(jget "$r" product.was_price_cents)" "null"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$SP_ID,\"quantity\":1,\"options\":{\"condition\":\"Good\"}}],$DEL}"); check "...and orders pay it" "$(jget "$r" order.items.0.unit_price_cents)" "2000000"
apost store_admin_update_order "{\"number\":\"$(jget "$r" order.number)\",\"status\":\"cancelled\"}" >/dev/null
r=$(apost store_admin_save_product "{\"id\":$SP_ID,\"name\":\"Sale Phone\",\"price_cents\":2000000,\"stock\":5,\"sale_price_cents\":null}"); check "the discount can be removed" "$(jget "$(get store_product "id=$SP_ID")" product.was_price_cents)" "null"
check "...gone from the database" "$(sql "SELECT IFNULL(sale_price_cents,'none') FROM $DB.store_products WHERE id=$SP_ID")" "none"

echo "=== the estimated delivery date ==="
TOMORROW=$("$PHP" -r 'echo gmdate("Y-m-d", time() + 86400);'); TOMORROW_W=$("$PHP" -r 'echo gmdate("D j M Y", time() + 86400);')
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"requested\",\"eta\":\"2020-01-01\"}"); check "a date in the past: refused" "$r" "from today to a year ahead"
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"requested\",\"eta\":\"2026-02-30\"}"); check "a date that does not exist: refused" "$r" "from today to a year ahead"
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"requested\",\"eta\":\"$TOMORROW\"}"); check "the owner sets the delivery date" "$(jget "$r" order.eta_date)" "$TOMORROW"
check "...the update says it" "$r" "Estimated delivery: $TOMORROW_W"
check "...the customer is emailed" "$(jget "$(mail_last second@example.com)" text)" "Estimated delivery: $TOMORROW_W"
r=$(cget store_my_orders); check "the customer sees the date" "$r" "\"eta_date\":\"$TOMORROW\""
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"requested\",\"note\":\"The 512GB is coming from our supplier.\",\"eta\":\"$TOMORROW\"}"); check "an update without a new status or date: kept" "$r" "The 512GB is coming from our supplier."
check "...one date line, not two" "$(echo "$r" | grep -o 'Estimated delivery' | wc -l | tr -d ' ')" "1"
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"requested\",\"eta\":\"\"}"); check "the date can be taken away" "$(jget "$r" order.eta_date)" "null"
check "...and the customer is told" "$r" "estimated delivery date was removed"

echo "=== the owner's own status words ==="
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"requested\",\"status_label\":\"Checking with our supplier\"}"); check "own words for the status" "$(jget "$r" order.status_words)" "Checking with our supplier"
check "...the stage stays" "$(jget "$r" order.status)" "requested"
M=$(mail_last second@example.com); check "...the email says them" "$(jget "$M" subject)" "NexaPOS order $NO: Checking with our supplier"
r=$(cget store_my_orders); check "...the customer sees them" "$r" '"status_words":"Checking with our supplier"'
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"requested\",\"note\":\"Still checking.\"}"); check "a message without new words keeps them" "$(jget "$r" order.status_words)" "Checking with our supplier"
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 555123\"}"); check "a new stage goes back to the standard words" "$(jget "$r" order.status_words)" "Confirmed - pay using the details given"
check "...the history keeps the own words where they were said" "$r" '"status_words":"Checking with our supplier"'
LONG=$(printf 'x%.0s' {1..80})
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"awaiting_payment\",\"status_label\":\"$LONG\"}"); L=$(jget "$r" order.status_label); check "own words are cut at 60 letters" "${#L}" "60"
r=$(apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"awaiting_payment\",\"status_label\":\"\"}"); check "...and can be taken away" "$(jget "$r" order.status_label)" "null"

echo "=== an automatic rating when no review comes within 5 days ==="
apost store_admin_update_order "{\"number\":\"$NO\",\"status\":\"delivered\",\"notify\":false}" >/dev/null
aget store_admin_reviews >/dev/null
check "delivered today: no automatic rating yet" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews WHERE product_id = $PH")" "0"
sql "UPDATE $DB.store_order_events e JOIN $DB.store_orders o ON o.id = e.order_id SET e.created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 6 DAY) WHERE o.number = '$NO' AND e.status = 'delivered'"
r=$(aget store_admin_reviews); check "6 days after delivery: an automatic 5-star rating" "$(sql "SELECT CONCAT(rating, '/', auto) FROM $DB.store_reviews WHERE product_id = $PH")" "5/1"
check "...the owner sees it is automatic" "$r" '"auto":true'
check "...one per product, even with two lines of it" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews WHERE product_id = $PH")" "1"
r=$(get store_product "id=$PH"); check "...the shop marks it automatic" "$(jget "$r" product.review_list.0.auto)" "true"; check "...and counts its stars" "$(jget "$r" product.rating)" "5"
r=$(cget store_my_orders); check "...the customer is told and can change it" "$r" '"auto":true'
r=$(cpost store_save_review "{\"product_id\":$PH,\"rating\":4,\"body\":\"Good phone, a small scratch\"}"); check "the customer's own review replaces it" "$(sql "SELECT CONCAT(rating, '/', auto) FROM $DB.store_reviews WHERE product_id = $PH")" "4/0"
cpost store_delete_review "{\"product_id\":$PH}" >/dev/null; aget store_admin_reviews >/dev/null
check "a deleted rating is not made again" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews WHERE product_id = $PH")" "0"

echo "=== a sale made before the online shop; verified purchase ==="
PAST=$("$PHP" -r 'echo gmdate("Y-m-d", time() - 40 * 86400);'); FUTURE=$("$PHP" -r 'echo gmdate("Y-m-d", time() + 2 * 86400);')
STOCK_BEFORE=$(stock_of $PH)
PITEMS="[{\"product_id\":$PH,\"details\":\"256GB Mint\",\"quantity\":1,\"price_cents\":3900000}]"
r=$(curl -s -X POST "$LI?action=store_admin_record_past_sale" -H "Content-Type: application/json" -d '{}'); check "only the owner records past sales" "$r" "admin secret"
r=$(apost store_admin_record_past_sale "{\"email\":\"not-an-email\",\"delivered_on\":\"$PAST\",\"items\":$PITEMS}"); check "a bad email: refused" "$r" "buyer's email"
r=$(apost store_admin_record_past_sale "{\"email\":\"oldbuyer@example.com\",\"delivered_on\":\"$FUTURE\",\"items\":$PITEMS}"); check "a day still to come: refused" "$r" "today or earlier"
r=$(apost store_admin_record_past_sale "{\"email\":\"oldbuyer@example.com\",\"delivered_on\":\"$PAST\",\"items\":[]}"); check "nothing bought: refused" "$r" "Add what they bought"
r=$(apost store_admin_record_past_sale "{\"email\":\"oldbuyer@example.com\",\"delivered_on\":\"$PAST\",\"items\":[{\"product_id\":99999,\"quantity\":1,\"price_cents\":100}]}"); check "an unknown product: refused" "$r" "was not found"
r=$(apost store_admin_record_past_sale "{\"email\":\"OldBuyer@Example.com\",\"name\":\"Otieno Juma\",\"phone\":\"0722000111\",\"delivered_on\":\"$PAST\",\"note\":\"Paid cash.\",\"items\":$PITEMS}")
NP=$(jget "$r" order.number); check "a past sale is saved as a delivered order" "$(jget "$r" order.status)" "delivered"
check "...with what they paid" "$(jget "$r" order.total_cents)" "3900000"; check "...and the details" "$(jget "$r" order.items.0.name)" "Galaxy Z Flip5 (256GB Mint)"
check "...delivered on that day" "$(jget "$r" order.history.0.at)" "$PAST 12:00:00"
check "...the stock is not touched" "$(stock_of $PH)" "$STOCK_BEFORE"
M=$(mail_last oldbuyer@example.com); check "the buyer is invited to review (2026-12-21: the new-look email)" "$(jget "$M" subject)" "How is your Galaxy Z Flip5? Tell us in a minute"
check "...told how to sign in" "$(jget "$M" text)" "Sign in with this email address"
check "...the link opens their Reviews" "$(jget "$M" text)" "/account/#reviews"
check "...the item with its choices" "$(jget "$M" text)" "- Galaxy Z Flip5 (256GB Mint)"
H=$(jget "$M" html); check "...an HTML email with a button" "$H" "Write your review</a>"
check "...in the shop's indigo" "$H" "#4f46e5"; check "...with the stars" "$H" "&#9733;&#9733;&#9733;&#9733;&#9733;"
check "...greeting them by first name" "$H" "Hello Otieno,"
check "...the order is marked as emailed" "$(sql "SELECT review_mail_at IS NOT NULL FROM $DB.store_orders WHERE number = '$NP'")" "1"
aget store_admin_reviews >/dev/null
check "a past sale delivered 40 days ago: no automatic rating at once (owner 2026-12-28: the buyer gets 5 days)" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews r JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'oldbuyer@example.com'")" "0"
check "...its 5 days start now" "$(sql "SELECT CONCAT(i.auto_review_done, ':', i.review_clock_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)) FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.number = '$NP'")" "0:1"
B3="browser3-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"oldbuyer@example.com\",\"browser_id\":\"$B3\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"oldbuyer@example.com\",\"browser_id\":\"$B3\",\"code\":\"$(ecode oldbuyer@example.com)\"}")" token)
check "the old buyer signs in with that email" "${#TOKEN}" "64"
r=$(cget store_my_orders); check "...sees the order" "$(jget "$r" orders.0.number)" "$NP"; check "...and can review the phone" "$(jget "$r" reviewable.0.product_id)" "$PH"
RP3=$(jget "$(cpost store_upload_review_image "{\"data\":\"$PNG\"}")" id)
r=$(cpost store_save_review "{\"product_id\":$PH,\"rating\":5,\"body\":\"Still working great\",\"images\":[$RP3]}"); check "...reviews it with a photo" "$(jget "$r" success)" "true"
r=$(get store_product "id=$PH"); check "the review is a verified purchase" "$(jget "$r" product.review_list.0.verified)" "true"
check "...with the delivery day" "$(jget "$r" product.review_list.0.delivered_at)" "$PAST 12:00:00"
check "...and the photo" "$(jget "$r" product.review_list.0.images)" "[$RP3]"
check "...the username from the name given" "$(jget "$r" product.review_list.0.name)" "o•••"
# (owner 2026-12-21: "I emailed a client twice the same review request and now store.html records that as 2 orders")
r=$(apost store_admin_record_past_sale "{\"email\":\"oldbuyer@example.com\",\"delivered_on\":\"$PAST\",\"invite\":false,\"items\":$PITEMS}"); check "the same sale recorded again: refused" "$r" "already recorded as order $NP"
check "...names it" "$(jget "$r" duplicate_of)" "$NP"; check "...tells how to email the buyer again" "$r" "Send the review email again"
check "...nothing was saved" "$(sql "SELECT COUNT(*) FROM $DB.store_orders o JOIN $DB.store_customers c ON c.id = o.customer_id WHERE c.email = 'oldbuyer@example.com'")" "1"
r=$(apost store_admin_record_past_sale "{\"email\":\"oldbuyer@example.com\",\"delivered_on\":\"$PAST\",\"invite\":false,\"again\":true,\"items\":$PITEMS}"); NAG=$(jget "$r" order.number)
check "...unless the owner says it is another sale" "$(jget "$r" success)" "true"
check "another past sale for the same buyer: same account" "$(sql "SELECT COUNT(*) FROM $DB.store_customers WHERE email = 'oldbuyer@example.com'")" "1"
r=$(apost store_admin_record_past_sale "{\"email\":\"oldbuyer@example.com\",\"delivered_on\":\"$PAST\",\"invite\":false,\"items\":[{\"product_id\":$PH,\"details\":\"256GB Mint\",\"quantity\":2,\"price_cents\":3900000}]}")
check "...another quantity is another sale" "$(jget "$r" success)" "true"; NQ2=$(jget "$r" order.number)
echo "--- (owner 2026-12-21) the review email again, in the new look, once, for sales recorded before it"
OLDCOUNT=$(mail_count oldbuyer@example.com)
r=$(apost store_admin_record_past_sale "{\"email\":\"resend.buyer@example.com\",\"name\":\"Wanjiru Kamau\",\"delivered_on\":\"$PAST\",\"items\":$PITEMS}"); NRS=$(jget "$r" order.number)
r=$(apost store_admin_record_past_sale "{\"email\":\"resend.onway@example.com\",\"status\":\"shipped\",\"delivered_on\":\"$PAST\",\"items\":$PITEMS}"); NRW=$(jget "$r" order.number)
check "one email for the sale when it was recorded" "$(mail_count resend.buyer@example.com)" "1"
ONWCOUNT=$(mail_count resend.onway@example.com)
# as if it was recorded before the new look came: the plain email, no time kept; the cut-off is the last order then
sql "UPDATE $DB.store_orders SET review_mail_at = NULL WHERE number IN ('$NRS', '$NRW'); DELETE FROM $DB.store_settings WHERE name IN ('review_resend_done', 'review_resend_upto'); INSERT INTO $DB.store_settings (name, value) SELECT 'review_resend_upto', MAX(id) FROM $DB.store_orders"
r=$(apost store_admin_record_past_sale "{\"email\":\"resend.after@example.com\",\"delivered_on\":\"$PAST\",\"invite\":false,\"items\":$PITEMS}")
aget store_admin_orders >/dev/null
check "the owner opens the orders: the buyer gets the new-look email again" "$(mail_count resend.buyer@example.com)" "2"
M=$(mail_last resend.buyer@example.com); check "...the new look" "$(jget "$M" html)" "Write your review</a>"; check "...by first name" "$(jget "$M" text)" "Hello Wanjiru,"
check "...not a buyer who already reviewed it in their own words" "$(mail_count oldbuyer@example.com)" "$OLDCOUNT"
check "...not a sale recorded as on the way" "$(mail_count resend.onway@example.com)" "$ONWCOUNT"
check "...not a sale recorded after the new look came (the owner unticked the email)" "$(mail_count resend.after@example.com)" "0"
aget store_admin_orders >/dev/null; aget store_admin_reviews >/dev/null; get store_products >/dev/null
check "...only once" "$(mail_count resend.buyer@example.com)" "2"
check "...and then it is finished" "$(sql "SELECT value FROM $DB.store_settings WHERE name = 'review_resend_done'")" "1"
echo "--- (owner 2026-12-21) a customer's page: their orders; copies deleted; the review email again; search"
CID=$(sql "SELECT id FROM $DB.store_customers WHERE email = 'oldbuyer@example.com'")
r=$(aget store_admin_customers); check "the customers list gives each one's id" "$r" "\"id\":$CID,"
check "...how many orders were outside the shop" "$r" "\"id\":$CID,\"outside_orders\":3,\"requests\":0"
r=$(aget store_admin_orders "status=&customer=$CID"); check "one customer's orders" "$(echo "$r" | grep -o '"customer":{"email":"[^"]*"' | sort -u)" '"customer":{"email":"oldbuyer@example.com"'
check "...all three" "$(echo "$r" | grep -o '"customer_id":' | wc -l | tr -d ' ')" "3"
check "...each saying when the review email went out" "$(jget "$r" orders.2.review_mail_at)" "20"
check "...and whose it is" "$(jget "$r" orders.0.customer_id)" "$CID"
r=$(aget store_admin_orders "status=&customer=abc"); check "a bad customer id: just ignored" "${r:0:15}" '{"success":true'
r=$(aget store_admin_orders "status=manual"); check "the sales recorded by hand, delivered ones too" "$r" "\"number\":\"$NP\""
check "...only those" "$(echo "$r" | grep -o '"payment":"[a-z]*"' | sort -u)" '"payment":"manual"'
r=$(aget store_admin_orders "status=&q=Flip5%20(256GB"); check "orders found by what was bought" "$r" "\"number\":\"$NP\""
r=$(aget store_admin_orders "status=&q=Otieno"); check "...and by the account's name" "$r" "\"number\":\"$NP\""
r=$(apost store_admin_delete_recorded_sale "{\"number\":\"$N2\"}"); check "an online order cannot be deleted" "$r" "Only sales you recorded by hand"
r=$(curl -s -X POST "$LI?action=store_admin_delete_recorded_sale" -H "Content-Type: application/json" -d "{\"number\":\"$NAG\"}"); check "only the owner deletes a sale" "$r" "admin secret"
r=$(apost store_admin_delete_recorded_sale "{\"number\":\"$NAG\"}"); check "the copy is deleted" "$(jget "$r" deleted)" "$NAG"
check "...gone, with its items and updates" "$(sql "SELECT (SELECT COUNT(*) FROM $DB.store_orders WHERE number = '$NAG') + (SELECT COUNT(*) FROM $DB.store_order_items i LEFT JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.id IS NULL) + (SELECT COUNT(*) FROM $DB.store_order_events e LEFT JOIN $DB.store_orders o ON o.id = e.order_id WHERE o.id IS NULL)")" "0"
check "...the first sale stays" "$(sql "SELECT COUNT(*) FROM $DB.store_orders WHERE number IN ('$NP', '$NQ2')")" "2"
check "...the buyer's review stays" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews r JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'oldbuyer@example.com' AND r.auto = 0")" "1"
r=$(apost store_admin_delete_recorded_sale "{\"number\":\"$NAG\"}"); check "...deleting it again: not found" "$r" "Order not found"
CP1=$(jget "$(apost store_admin_upload_image "{\"data\":\"$PNG\"}")" id)
r=$(apost store_admin_record_past_sale "{\"email\":\"copy.photo@example.com\",\"delivered_on\":\"$PAST\",\"invite\":false,\"items\":[{\"product_id\":$PH,\"quantity\":1,\"price_cents\":100000,\"photos\":[$CP1]}]}"); NCP=$(jget "$r" order.number)
r=$(apost store_admin_delete_recorded_sale "{\"number\":\"$NCP\"}"); check "a deleted sale's photos go with it" "$(jget "$r" success):$(sql "SELECT COUNT(*) FROM $DB.store_images WHERE id = $CP1")" "true:0"
r=$(apost store_admin_resend_review "{\"number\":\"$NRW\"}"); check "the review email again: only for delivered orders" "$r" "for delivered orders"
sql "UPDATE $DB.store_orders SET review_mail_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE number = '$NP'"
r=$(apost store_admin_resend_review "{\"number\":\"$NP\"}"); check "...nothing to ask when the buyer reviewed it all" "$r" "already reviewed everything"
r=$(apost store_admin_resend_review "{\"number\":\"$NRS\"}"); check "...not twice in 10 minutes" "$r" "less than 10 minutes ago"
sql "UPDATE $DB.store_orders SET review_mail_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE number = '$NRS'"
RC=$(mail_count resend.buyer@example.com)
r=$(apost store_admin_resend_review "{\"number\":\"$NRS\"}"); check "...sent again when the owner asks" "$(jget "$r" message)" "sent again to resend.buyer@example.com"
check "...one more email" "$(mail_count resend.buyer@example.com)" "$((RC + 1))"; check "...the new look" "$(jget "$(mail_last resend.buyer@example.com)" html)" "Write your review</a>"
check "...the order says when" "$(jget "$r" order.review_mail_at)" "20"
r=$(curl -s -X POST "$LI?action=store_admin_resend_review" -H "Content-Type: application/json" -d "{\"number\":\"$NRS\"}"); check "...only the owner" "$r" "admin secret"
echo "--- the review emails sent: waiting or reviewed (owner 2026-12-28)"
rr_of() { "$PHP" -r '$d=json_decode($argv[1],true); foreach($d["requests"]??[] as $r){ if($r["number"]===$argv[2]){ echo $r["state"].":".implode(",",array_map(fn($i)=>$i["state"],$r["items"])).":".($r["order"]["number"]??""); exit; } } echo "missing";' "$1" "$2"; }
r=$(curl -s "$LI?action=store_admin_review_requests"); check "the review emails list: only the owner" "$r" "admin secret"
r=$(aget store_admin_review_requests); check "the review emails list loads" "$(jget "$r" success)" "true"
check "...a buyer who has not reviewed yet is waiting" "$(rr_of "$r" "$NRS")" "waiting:waiting:$NRS"
check "...a buyer who reviewed everything is reviewed" "$(rr_of "$r" "$NP")" "reviewed:written:$NP"
check "...waiting + reviewed = every email sent" "$(( $(jget "$r" waiting) + $(jget "$r" reviewed) ))" "$(sql "SELECT COUNT(*) FROM $DB.store_orders WHERE review_mail_at IS NOT NULL AND customer_id IS NOT NULL")"
check_not "...a sale never emailed is not listed" "$r" "\"number\":\"$NRW\""
NPC=$(sql "SELECT customer_id FROM $DB.store_orders WHERE number = '$NP'")
sql "UPDATE $DB.store_reviews SET auto = 1 WHERE customer_id = $NPC"
check "...only the automatic stars: still waiting (they can write one)" "$(rr_of "$(aget store_admin_review_requests)" "$NP")" "waiting:auto:"
sql "UPDATE $DB.store_reviews SET auto = 0 WHERE customer_id = $NPC"
check "...newest email first" "$(jget "$(aget store_admin_review_requests)" requests.0.number)" "$NRS"
echo "--- moving a past sale to the account the buyer made"
r=$(apost store_admin_record_past_sale "{\"email\":\"typo.buyer@example.com\",\"delivered_on\":\"$PAST\",\"invite\":false,\"items\":$PITEMS}"); NL=$(jget "$r" order.number)
B5="browser5-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"real.buyer@example.com\",\"browser_id\":\"$B5\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"real.buyer@example.com\",\"browser_id\":\"$B5\",\"code\":\"$(ecode real.buyer@example.com)\"}")" token)
r=$(aget store_admin_customers); check "the owner's account list shows usernames" "$r" '"username":"'
r=$(curl -s -X POST "$LI?action=store_admin_link_order" -H "Content-Type: application/json" -d "{\"number\":\"$NL\",\"email\":\"real.buyer@example.com\"}"); check "only the owner moves a sale" "$r" "admin secret"
r=$(apost store_admin_link_order "{\"number\":\"$NL\",\"email\":\"nobody@example.com\"}"); check "an email with no account: refused" "$r" "No account has that email"
ONLINE=$(sql "SELECT number FROM $DB.store_orders WHERE payment_method <> 'manual' ORDER BY id LIMIT 1")
r=$(apost store_admin_link_order "{\"number\":\"$ONLINE\",\"email\":\"real.buyer@example.com\"}"); check "an online order never moves" "$r" "Only sales you recorded by hand"
r=$(apost store_admin_link_order "{\"number\":\"$NL\",\"email\":\"REAL.buyer@example.com \"}"); check "the past sale moves to the buyer's account" "$(jget "$r" success)" "true"
check "...the owner sees the new account on it" "$(jget "$r" order.customer.email)" "real.buyer@example.com"
r=$(apost store_admin_link_order "{\"number\":\"$NL\",\"email\":\"real.buyer@example.com\"}"); check "...moving it again to the same account: said so" "$r" "already on that account"
r=$(cget store_my_orders); check "the buyer sees the sale" "$(jget "$r" orders.0.number)" "$NL"; check "...and can review the phone" "$(jget "$r" reviewable.0.product_id)" "$PH"
check "...told why it is there" "$r" "Added to your account"
r=$(cpost store_save_review "{\"product_id\":$PH,\"rating\":4,\"body\":\"Bought it at the shop\"}"); check "...reviews it" "$(jget "$r" success)" "true"
r=$(get store_product "id=$PH"); check "...a verified purchase with the real delivery day (not the day it was moved)" "$r" "\"delivered_at\":\"$PAST 12:00:00\""
check_not "...the old email's account keeps nothing" "$(sql "SELECT COUNT(*) FROM $DB.store_orders o JOIN $DB.store_customers c ON c.id = o.customer_id WHERE c.email = 'typo.buyer@example.com'")" "1"
echo "--- sales recorded outside the shop get the automatic rating too (owner 2026-12-28)"
r=$(apost store_admin_record_past_sale "{\"email\":\"clock.buyer@example.com\",\"delivered_on\":\"$PAST\",\"invite\":false,\"items\":$PITEMS}"); NCK=$(jget "$r" order.number)
aget store_admin_reviews >/dev/null
check "recorded today: no automatic rating yet" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews r JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'clock.buyer@example.com'")" "0"
sql "UPDATE $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id SET i.review_clock_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 4 DAY) WHERE o.number = '$NCK'"
aget store_admin_reviews >/dev/null
check "...4 days after: still none" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews r JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'clock.buyer@example.com'")" "0"
sql "UPDATE $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id SET i.review_clock_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 6 DAY) WHERE o.number = '$NCK'"
r=$(aget store_admin_reviews)
check "...6 days after it was recorded: the automatic 5 stars" "$(sql "SELECT CONCAT(r.rating, '/', r.auto) FROM $DB.store_reviews r JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'clock.buyer@example.com'")" "5/1"
check "...the item is done" "$(sql "SELECT i.auto_review_done FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.number = '$NCK'")" "1"
r=$(apost store_admin_record_past_sale "{\"delivered_on\":\"$PAST\",\"invite\":false,\"items\":$PITEMS}"); NCL=$(jget "$r" order.number)
sql "UPDATE $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id SET i.review_clock_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 9 DAY) WHERE o.number = '$NCL'"
aget store_admin_reviews >/dev/null
check "a sale on no account gets no rating" "$(sql "SELECT i.auto_review_done FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.number = '$NCL'")" "0"
apost store_admin_link_order "{\"number\":\"$NCL\",\"email\":\"clock.buyer@example.com\"}" >/dev/null
aget store_admin_reviews >/dev/null
check "...moved to the buyer's account: their 5 days start again" "$(sql "SELECT CONCAT(i.auto_review_done, ':', i.review_clock_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)) FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.number = '$NCL'")" "0:1"
echo "--- the sales already recorded before this change get it once (the column is added on the live server)"
sql "UPDATE $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id SET i.auto_review_done = 1 WHERE o.number = '$NCL'"
ONLINE_DONE=$(sql "SELECT COUNT(*) FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.payment_method <> 'manual' AND i.auto_review_done = 1")
sql "ALTER TABLE $DB.store_order_items DROP COLUMN review_clock_at"
rm -f "$("$PHP" -r 'echo sys_get_temp_dir();')"/nexapos_license_store_tables_v18_*
aget store_admin_reviews >/dev/null
check "the column comes back" "$(sql "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '$DB' AND table_name = 'store_order_items' AND column_name = 'review_clock_at'")" "1"
check "...a recorded sale counts its 5 days from today" "$(sql "SELECT CONCAT(i.auto_review_done, ':', i.review_clock_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 5 MINUTE)) FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.number = '$NCL'")" "0:1"
check "...shop orders are not touched" "$(sql "SELECT COUNT(*) FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.payment_method <> 'manual' AND i.auto_review_done = 1")" "$ONLINE_DONE"
check "...nor their clock" "$(sql "SELECT COUNT(*) FROM $DB.store_order_items i JOIN $DB.store_orders o ON o.id = i.order_id WHERE o.payment_method <> 'manual' AND i.review_clock_at IS NOT NULL")" "0"
echo "--- a hand-recorded order still on the way, with no account yet (2026-12-20)"
SENT=$("$PHP" -r 'echo gmdate("Y-m-d", time() - 2 * 86400);')
r=$(apost store_admin_record_past_sale "{\"status\":\"lost\",\"delivered_on\":\"$SENT\",\"items\":$PITEMS}"); check "an unknown place for the order: refused" "$r" "on the way or delivered"
r=$(apost store_admin_record_past_sale "{\"status\":\"shipped\",\"delivered_on\":\"$FUTURE\",\"items\":$PITEMS}"); check "a sent day still to come: refused" "$r" "the day it was sent"
r=$(apost store_admin_record_past_sale "{\"email\":\"half@\",\"status\":\"shipped\",\"delivered_on\":\"$SENT\",\"items\":$PITEMS}"); check "a typed but broken email: refused" "$r" "leave it empty"
STOCK_W=$(stock_of $PH)
r=$(apost store_admin_record_past_sale "{\"name\":\"Achieng Odhiambo\",\"phone\":\"0733000222\",\"status\":\"shipped\",\"delivered_on\":\"$SENT\",\"note\":\"Paid cash, sent by bus.\",\"items\":$PITEMS}")
NW=$(jget "$r" order.number); check "no email: saved, on the way" "$(jget "$r" order.status)" "shipped"
check "...on no account" "$(jget "$r" order.has_account)" "false"
check "...in the database too" "$(sql "SELECT IFNULL(customer_id,'none') FROM $DB.store_orders WHERE number='$NW'")" "none"
check "...told it is on the way" "$(jget "$r" order.history.0.note)" "on the way; recorded by NexaPOS. Paid cash, sent by bus."
r=$(aget store_admin_orders "q=$NW"); check "the owner finds it in the orders" "$(jget "$r" orders.0.number)" "$NW"
r=$(aget store_admin_orders "status=shipped"); check "...and under On the way" "$r" "\"number\":\"$NW\""
B7="browser7-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"later.buyer@example.com\",\"browser_id\":\"$B7\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"later.buyer@example.com\",\"browser_id\":\"$B7\",\"code\":\"$(ecode later.buyer@example.com)\"}")" token)
r=$(cget store_my_orders); check "the buyer's new account does not see it yet" "$(jget "$r" orders)" "[]"
r=$(apost store_admin_link_order "{\"number\":\"$NW\",\"email\":\"later.buyer@example.com\"}"); check "the owner attaches it once they signed up" "$(jget "$r" order.has_account)" "true"
check "...the account shows on it" "$(jget "$r" order.customer.email)" "later.buyer@example.com"
r=$(cget store_my_orders); check "the buyer now follows it" "$(jget "$r" orders.0.number)" "$NW"; check "...still on the way" "$(jget "$r" orders.0.status)" "shipped"
check "...told why it is there" "$r" "so you can follow it here"
check "...nothing to review before delivery" "$(jget "$r" reviewable)" "[]"
r=$(apost store_admin_update_order "{\"number\":\"$NW\",\"status\":\"delivered\"}"); check "the owner marks it delivered as usual" "$(jget "$r" order.status)" "delivered"
check "...the buyer is emailed" "$(jget "$(mail_last later.buyer@example.com)" subject)" "$NW"
M=$(mail_last later.buyer@example.com); check "...delivered: the new-look email asks for a review (2026-12-21)" "$(jget "$M" subject)" "Your NexaPOS order $NW was delivered - how is it?"
check "...with the button" "$(jget "$M" html)" "Write your review</a>"
check "...the shop's stock is still not touched" "$(stock_of $PH)" "$STOCK_W"
r=$(cget store_my_orders); check "...now they can review it" "$(jget "$r" reviewable.0.product_id)" "$PH"
RW1=$(jget "$(cpost store_upload_review_image "{\"data\":\"$PNG\"}")" id); RW2=$(jget "$(cpost store_upload_review_image "{\"data\":\"$PNG\"}")" id)
r=$(cpost store_save_review "{\"product_id\":$PH,\"rating\":3,\"body\":\"Came by bus\",\"images\":[$RW1]}"); check "...they review it with their own photo" "$(jget "$r" success)" "true"
r=$(cpost store_save_review "{\"product_id\":$PH,\"rating\":5,\"body\":\"Works very well after a week\",\"images\":[$RW2]}"); check "...and edit the review, changing the photo" "$(jget "$r" success)" "true"
check "...one review, edited" "$(sql "SELECT CONCAT(COUNT(*), ':', MAX(r.rating), ':', MAX(r.body)) FROM $DB.store_reviews r JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'later.buyer@example.com'")" "1:5:Works very well after a week"
check "...the old photo is gone, the new one kept" "$(sql "SELECT GROUP_CONCAT(i.id) FROM $DB.store_images i JOIN $DB.store_reviews r ON r.id = i.review_id JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'later.buyer@example.com'")" "$RW2"
r=$(get store_product "id=$PH"); check "...shown on the product page" "$r" "Works very well after a week"
check "...as a verified purchase" "$("$PHP" -r '$d=json_decode($argv[1],true); foreach($d["product"]["review_list"] as $x){ if($x["body"]==="Works very well after a week"){ echo $x["verified"]?"true":"false"; } }' "$r")" "true"
aget store_admin_reviews >/dev/null
check "...and no automatic rating is added on top" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews r JOIN $DB.store_customers c ON c.id = r.customer_id WHERE c.email = 'later.buyer@example.com' AND r.auto = 1")" "0"
r=$(apost store_admin_record_past_sale "{\"email\":\"onway.buyer@example.com\",\"status\":\"shipped\",\"delivered_on\":\"$SENT\",\"items\":$PITEMS}"); NW2=$(jget "$r" order.number)
check "with an email: the buyer is told it is on the way" "$(jget "$(mail_last onway.buyer@example.com)" subject)" "Your NexaPOS order $NW2 is on the way"
check "...and how to follow it" "$(jget "$(mail_last onway.buyer@example.com)" text)" "/account/"
TOKEN=$TOKEN1

echo "--- the delivery address is kept on the account"
B6="browser6-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"address.keeper@example.com\",\"browser_id\":\"$B6\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"address.keeper@example.com\",\"browser_id\":\"$B6\",\"code\":\"$(ecode address.keeper@example.com)\"}")" token)
cpost store_update_me '{"name":"Old Name","phone":"0722111000","address":"Moi Avenue 12","town":"Kisii"}' >/dev/null
PA=$(jget "$(apost store_admin_save_product '{"name":"Address test item","price_cents":10000}')" id)
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PA,\"quantity\":1}],\"delivery\":{\"name\":\"New Name\",\"phone\":\"0733111222\",\"address\":\"Kenyatta Avenue\",\"town\":\"Nakuru\",\"region\":\"Testville\"},\"save_address\":true}")
check "an order saving the address" "$(jget "$r" success)" "true"
r=$(cget store_me); check "...the account has the new address" "$(jget "$r" customer.address)/$(jget "$r" customer.town)/$(jget "$r" customer.phone)/$(jget "$r" customer.name)" "Kenyatta Avenue/Nakuru/0733111222/New Name"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PA,\"quantity\":1}],\"delivery\":{\"name\":\"Gift For Friend\",\"phone\":\"0744000111\",\"address\":\"Somewhere Else\",\"town\":\"Kisumu\",\"region\":\"Testville\"}}")
r=$(cget store_me); check "an order not saving it leaves the saved address alone" "$(jget "$r" customer.address)/$(jget "$r" customer.town)" "Kenyatta Avenue/Nakuru"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PA,\"quantity\":1}],\"delivery\":{\"name\":\"X\",\"phone\":\"0744000111\",\"address\":\"Y\",\"town\":\"Z\",\"region\":\"Testville\"},\"save_address\":\"yes\"}")
r=$(cget store_me); check "...only a real true saves it" "$(jget "$r" customer.town)" "Nakuru"
apost store_admin_delete_product "{\"id\":$PA}" >/dev/null
TOKEN=$TOKEN1

echo "=== categories ==="
r=$(apost store_admin_save_product "{\"name\":\"Case A\",\"price_cents\":50000,\"category\":\"Accessories\"}"); CA=$(jget "$r" id)
check "a product gets a category" "$(sql "SELECT category FROM $DB.store_products WHERE id = $CA")" "Accessories"
r=$(apost store_admin_save_product "{\"name\":\"Case B\",\"price_cents\":60000,\"category\":\"  accessories \"}"); CB=$(jget "$r" id)
check "the same category typed differently takes the first spelling" "$(sql "SELECT category FROM $DB.store_products WHERE id = $CB")" "Accessories"
r=$(apost store_admin_save_product "{\"id\":$CB,\"name\":\"Case B\",\"price_cents\":60000}"); check "saving without a category keeps it" "$(sql "SELECT category FROM $DB.store_products WHERE id = $CB")" "Accessories"
r=$(apost store_admin_save_product "{\"id\":$CB,\"name\":\"Case B\",\"price_cents\":60000,\"category\":\"\"}"); check "...an empty one takes it away" "$(sql "SELECT category = '' FROM $DB.store_products WHERE id = $CB")" "1"
r=$(get store_products); check "the shop sends each item's category" "$r" '"category":"Accessories"'
check "...and when it was added" "$r" '"added_at":"'
r=$(aget store_admin_products); check "the owner sees it too" "$r" '"category":"Accessories"'
apost store_admin_delete_product "{\"id\":$CA}" >/dev/null; apost store_admin_delete_product "{\"id\":$CB}" >/dev/null

echo "=== the M-Pesa PIN prompt (Daraja) ==="
da_last() { jget "$(curl -s "$DA/_test/last")" "last.$1"; }
da_set() { curl -s "$DA/_test/set?checkout=$1&state=$2" >/dev/null; }
r=$(aget store_admin_mpesa_settings); check "the owner sees the Daraja settings are there" "$(jget "$r" daraja.configured)" "true"; check "...off until switched on" "$(jget "$r" daraja.enabled)" "false"
check "...and the till number" "$(jget "$r" daraja.till)" "5551234"; check_not "...never the keys" "$r" "testsecret"; check_not "...nor the passkey" "$r" "testpasskey"
r=$(curl -s -H "X-Admin-Secret: $SECRET" "$OFF?action=store_admin_mpesa_settings"); check "a server without the settings names what is missing" "$r" '"missing":["consumer_key","consumer_secret","shortcode","till","passkey"]'
r=$(curl -s -X POST -H "Content-Type: application/json" -H "X-Admin-Secret: $SECRET" "$OFF?action=store_admin_save_daraja" -d '{"enabled":true}'); check "...and cannot switch it on" "$r" "daraja.local.php"
r=$(curl -s -X POST -H "Content-Type: application/json" "$LI?action=store_admin_save_daraja" -d '{"enabled":true}'); check "switching it needs the admin secret" "$r" "admin secret"
r=$(get store_products); check "the shop does not offer the prompt while it is off" "$(jget "$r" mpesa_prompt)" "false"
r=$(apost store_admin_save_product '{"name":"Earbuds","price_cents":250050,"stock":5}'); PD=$(jget "$r" id)
r=$(apost store_admin_save_product '{"name":"Laptop to order","price_cents":5000000,"confirm_first":true}'); PC=$(jget "$r" id)
check "an item can wait for the owner's confirmation" "$(sql "SELECT confirm_first FROM $DB.store_products WHERE id = $PC")" "1"
r=$(apost store_admin_save_product "{\"id\":$PC,\"name\":\"Laptop to order\",\"price_cents\":5000000}"); check "...kept when the page does not send it" "$(sql "SELECT confirm_first FROM $DB.store_products WHERE id = $PC")" "1"
OLD_TOKEN=$TOKEN; B4="browser4-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"payer@example.com\",\"browser_id\":\"$B4\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"payer@example.com\",\"browser_id\":\"$B4\",\"code\":\"$(ecode payer@example.com)\"}")" token)
DD='"delivery":{"name":"Payer","phone":"0711222333","address":"Moi Avenue","town":"Nairobi","region":"Testville"}'
r=$(cpost store_place_order "{\"payment\":\"mpesa\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}"); check "paying by prompt while it is off: refused" "$r" "not available right now"
r=$(apost store_admin_save_daraja '{"enabled":"yes"}'); check "the switch takes true or false only" "$r" "on or off"
r=$(apost store_admin_save_daraja '{"enabled":true}'); check "the owner switches it on" "$(jget "$r" daraja.enabled)" "true"
r=$(get store_products); check "the shop offers the prompt" "$(jget "$r" mpesa_prompt)" "true"; check "...and says which items wait for the owner" "$r" '"confirm_first":true'
r=$(cpost store_place_order "{\"payment\":\"mpesa\",\"items\":[{\"product_id\":$PC,\"quantity\":1}],$DD}"); check "an item the owner confirms first cannot be paid at once" "$r" "We confirm Laptop to order with you before you pay"
r=$(cpost store_place_order "{\"payment\":\"mpesa\",\"mpesa_phone\":\"12345\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}"); check "a bad M-Pesa phone: refused" "$r" "M-Pesa phone number"
STOCK0=$(stock_of $PD)
r=$(cpost store_place_order "{\"payment\":\"mpesa\",\"mpesa_phone\":\"+254 722 000 111\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}")
NM=$(jget "$r" order.number); check "the order waits for the payment" "$(jget "$r" order.status)" "pending_payment"
check "...the prompt went to the phone" "$(jget "$r" prompt.ok)" "true"; check "...told where" "$(jget "$r" prompt.message)" "0722•••111"
check "...paid to the till" "$(da_last body.PartyB)" "5551234"; check "...as Buy Goods" "$(da_last body.TransactionType)" "CustomerBuyGoodsOnline"
check "...whole shillings, rounded up (KSh 2,500.50 -> 2,501)" "$(da_last body.Amount)" "2501"; check "...from that phone" "$(da_last body.PhoneNumber)" "254722000111"
check "...with the order number as reference" "$(da_last body.AccountReference)" "${NM/-/}"
CB=$(da_last body.CallBackURL); check "...and our notice address" "$CB" "action=store_pay_notice&k="
check_not "...which has no word Safaricom refuses" "$CB" "mpesa"
CO=$(da_last checkout); NK=${CB##*k=}
check "the stock is not taken before the payment" "$(stock_of $PD)" "$STOCK0"
r=$(cpost store_mpesa_prompt "{\"number\":\"$NM\"}"); check "a second prompt at once: refused" "$r" "just sent"
r=$(cpost store_check_order "{\"number\":\"$NM\"}"); check "while the customer has not paid: still waiting" "$(jget "$r" order.status)" "pending_payment"
check "...the page says so" "$(jget "$r" order.mpesa_prompt.status)" "waiting"; check_not "...the notice key is never shown" "$r" "$NK"
r=$(curl -s -X POST "$LI?action=store_pay_notice&k=wrong" -d '{}'); check "a notice with the wrong key: refused" "$r" "Rejected"
NOTICE="{\"Body\":{\"stkCallback\":{\"MerchantRequestID\":\"m\",\"CheckoutRequestID\":\"$CO\",\"ResultCode\":0,\"ResultDesc\":\"ok\",\"CallbackMetadata\":{\"Item\":[{\"Name\":\"Amount\",\"Value\":2501},{\"Name\":\"MpesaReceiptNumber\",\"Value\":\"TLK1ABC2DE\"},{\"Name\":\"PhoneNumber\",\"Value\":254722000111}]}}}}"
r=$(curl -s -X POST "$LI?action=store_pay_notice&k=$NK" -H "Content-Type: application/json" -d "$NOTICE"); check "a notice is accepted" "$r" '"ResultCode":0'
check "...but its word alone does not pay the order (Safaricom says still waiting)" "$(sql "SELECT status FROM $DB.store_orders WHERE number = '$NM'")" "pending_payment"
da_set "$CO" processing
curl -s -X POST "$LI?action=store_pay_notice&k=$NK" -H "Content-Type: application/json" -d "$NOTICE" >/dev/null
check "Safaricom's live 'still under processing' (4999) leaves the order waiting" "$(sql "SELECT status FROM $DB.store_orders WHERE number = '$NM'")" "pending_payment"
check "...and the prompt is not called failed" "$(sql "SELECT status FROM $DB.store_daraja WHERE checkout_id = '$CO'")" "waiting"
da_set "$CO" paid
r=$(curl -s -X POST "$LI?action=store_pay_notice&k=$NK" -H "Content-Type: application/json" -d "$NOTICE")
check "once Safaricom confirms it, the order is paid" "$(sql "SELECT status FROM $DB.store_orders WHERE number = '$NM'")" "paid"
check "...the stock is taken" "$(stock_of $PD)" "$((STOCK0 - 1))"
check "...the receipt code is kept" "$(sql "SELECT CONCAT(code, '/', how, '/', inbox_claimed) FROM $DB.store_mpesa WHERE code = 'TLK1ABC2DE'")" "TLK1ABC2DE/daraja/0"
M=$(mail_last payer@example.com); check "...the customer gets a receipt" "$(jget "$M" text)" "TLK1ABC2DE"
r=$(cget store_my_orders); check "...My account shows the receipt" "$r" '"method":"M-Pesa","reference":"TLK1ABC2DE"'
curl -s -X POST "$LI?action=store_pay_notice&k=$NK" -H "Content-Type: application/json" -d "$NOTICE" >/dev/null
check "a repeated notice pays nothing twice" "$(sql "SELECT COUNT(*) FROM $DB.store_order_events e JOIN $DB.store_orders o ON o.id = e.order_id WHERE o.number = '$NM' AND e.status = 'paid'")" "1"
r=$(aget store_admin_orders "status=paid"); check "the owner sees the prompt on the order" "$r" '"receipt":"TLK1ABC2DE"'
till_pays TLK1ABC2DE 250100 "PAYER" "254722***111"
apost store_admin_check_mpesa '{}' >/dev/null
check "the till phone's message of that payment is marked used for the order" "$(used_by TLK1ABC2DE)" "Website order $NM"
check "...once" "$(sql "SELECT inbox_claimed FROM $DB.store_mpesa WHERE code = 'TLK1ABC2DE'")" "1"
r=$(cpost store_place_order "{\"payment\":\"mpesa\",\"mpesa_phone\":\"0744555666\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}"); N3=$(jget "$r" order.number); CO3=$(da_last checkout)
da_set "$CO3" paid
r=$(cpost store_check_order "{\"number\":\"$N3\"}"); check "paid without Safaricom's notice (status check only)" "$(jget "$r" order.status)" "paid"
check "...no receipt code yet" "$(sql "SELECT receipt FROM $DB.store_daraja WHERE checkout_id = '$CO3'")" ""
till_pays TLK9NOTICE 250100 "PAYER THREE" "254744***666"
till_pays TLK9OTHERX 250100 "SOMEONE ELSE" "254799***000"
apost store_admin_check_mpesa '{}' >/dev/null
check "...the till phone's message of it is found by amount + phone + time" "$(sql "SELECT receipt FROM $DB.store_daraja WHERE checkout_id = '$CO3'")" "TLK9NOTICE"
check "...and marked used for the order" "$(used_by TLK9NOTICE)" "Website order $N3"
check "...the other payment of the same amount stays free" "$(used_by TLK9OTHERX)" ""
r=$(cget store_my_orders); check "...the customer's receipt shows the code" "$r" '"reference":"TLK9NOTICE"'

r=$(cpost store_place_order "{\"payment\":\"mpesa\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}"); N2=$(jget "$r" order.number); CO2=$(da_last checkout)
check "the prompt goes to the delivery phone when no other is given" "$(da_last body.PhoneNumber)" "254711222333"
da_set "$CO2" failed
r=$(cpost store_check_order "{\"number\":\"$N2\"}"); check "a cancelled prompt: the page says it did not go through" "$(jget "$r" order.mpesa_prompt.message)" "did not go through (Request cancelled by user)"
check "...the order still waits" "$(jget "$r" order.status)" "pending_payment"; check "...and can be prompted again" "$(jget "$r" order.can_prompt_mpesa)" "true"
r=$(cpost store_mpesa_prompt "{\"number\":\"$N2\",\"phone\":\"0733444555\"}"); check "the customer asks again from another phone" "$(jget "$r" success)" "true"; check "...told where" "$(jget "$r" message)" "0733•••555"
r=$(cpost store_mpesa_prompt "{\"number\":\"$N2\",\"phone\":\"0711000000\"}"); check "...not again within a minute" "$r" "just sent"
sql "UPDATE $DB.store_daraja SET created_at = DATE_SUB(created_at, INTERVAL 2 MINUTE) WHERE status = 'waiting'"
r=$(cpost store_mpesa_prompt "{\"number\":\"$N2\",\"phone\":\"0711000000\"}"); check "Safaricom refusing a prompt: told plainly" "$r" "could not be sent just now"
sql "INSERT INTO $DB.store_daraja (order_id, checkout_id, phone, amount_shillings, status, created_at, updated_at) SELECT id, CONCAT('x', UUID()), '254711222333', 1, 'failed', UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM $DB.store_orders WHERE number = '$N2'"
sql "INSERT INTO $DB.store_daraja (order_id, checkout_id, phone, amount_shillings, status, created_at, updated_at) SELECT id, CONCAT('y', UUID()), '254711222333', 1, 'failed', UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM $DB.store_orders WHERE number = '$N2'"
sql "INSERT INTO $DB.store_daraja (order_id, checkout_id, phone, amount_shillings, status, created_at, updated_at) SELECT id, CONCAT('z', UUID()), '254711222333', 1, 'failed', UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM $DB.store_orders WHERE number = '$N2'"
r=$(cpost store_mpesa_prompt "{\"number\":\"$N2\"}"); check "at most 5 prompts an hour for one order" "$r" "Too many prompts"
r=$(cpost store_mpesa_prompt "{\"number\":\"$NM\"}"); check "a paid order cannot be prompted" "$r" "not waiting for a payment"
sql "INSERT INTO $DB.store_daraja (order_id, checkout_id, phone, amount_shillings, status, created_at, updated_at) SELECT o.id, CONCAT('p', n.i, UUID()), '254755666777', 1, 'failed', UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM $DB.store_orders o JOIN (SELECT 1 i UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6) n WHERE o.number = '$NM'"
r=$(TOKEN=$OLD_TOKEN cpost store_place_order "{\"payment\":\"mpesa\",\"mpesa_phone\":\"0755666777\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}"); check "a phone that had 6 prompts this hour gets no more, whoever asks" "$(jget "$r" prompt.message)" "Too many M-Pesa prompts"
check "...the order is still saved, to pay later" "$(jget "$r" order.status)" "pending_payment"
r=$(TOKEN=$OLD_TOKEN cpost store_place_order "{\"payment\":\"mpesa\",\"mpesa_phone\":\"0766777888\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}"); check "...that customer can still prompt another phone" "$(jget "$r" prompt.ok)" "true"
r=$(cpost store_place_order "{\"payment\":\"mpesa\",\"mpesa_phone\":\"0766777999\",\"items\":[{\"product_id\":$PD,\"quantity\":1}],$DD}"); check "a customer with 10 prompts this hour gets no more, on any phone" "$(jget "$r" prompt.message)" "Too many M-Pesa prompts"
sql "UPDATE $DB.store_daraja SET created_at = DATE_SUB(created_at, INTERVAL 2 HOUR) WHERE phone = '254755666777' OR order_id = (SELECT id FROM $DB.store_orders WHERE number = '$NM')"

OTHER=$(TOKEN=""; curl -s -X POST "$LI?action=store_mpesa_prompt" -H "Content-Type: application/json" -d "{\"number\":\"$N2\"}"); check "prompting needs the customer's sign-in" "$OTHER" "Sign in"
apost store_admin_update_order "{\"number\":\"$N2\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 5551234\",\"notify\":false}" >/dev/null
r=$(cpost store_pay_mpesa "{\"number\":\"$N2\",\"message\":\"TLK1ABC2DE Confirmed. Ksh2,501.00 paid to SHOP\"}"); check "the prompt's receipt cannot be pasted for another order" "$r" "already used"
echo "--- the M-Pesa QR code on a confirmed order"
qr_flag() { "$PHP" -r '$d=json_decode($argv[1],true); foreach($d["orders"] as $o){ if($o["number"]===$argv[2]){ echo $o["can_qr_mpesa"]?"true":"false"; } }' "$(cget store_my_orders)" "$1"; }
qr_count() { jget "$(curl -s "$DA/_test/counts")" qr; }
check "QR off: no QR box" "$(qr_flag $N2)" "false"
r=$(cpost store_order_qr "{\"number\":\"$N2\"}"); check "QR off: none is made" "$r" "not available"
r=$(apost store_admin_save_daraja '{"enabled":true,"qr_enabled":"yes"}'); check "the QR switch takes true or false only" "$r" "on or off"
r=$(apost store_admin_save_daraja '{"enabled":true,"qr_enabled":true}'); check "the owner switches the QR code on" "$(jget "$r" daraja.qr_enabled)" "true"; check "...it says it is set up" "$(jget "$r" daraja.qr_configured)" "true"
check "a confirmed order shows the QR box" "$(qr_flag $N2)" "true"
r=$(TOKEN=""; curl -s -X POST "$LI?action=store_order_qr" -H "Content-Type: application/json" -d "{\"number\":\"$N2\"}"); check "the QR code needs the customer's sign-in" "$r" "Sign in"
r=$(cpost store_order_qr '{"number":"NX000000-ZZZZ"}'); check "an unknown order: not found" "$r" "Order not found"
r=$(cpost store_order_qr "{\"number\":\"$N2\"}"); check "the customer gets the QR code" "$(jget "$r" qr | cut -c1-22)" "data:image/png;base64,"; check "...for the till" "$(jget "$r" till)" "5551234"
QR_AMT=$(jget "$r" amount_cents); TOT=$(sql "SELECT total_cents FROM $DB.store_orders WHERE number='$N2'")
check "...for the order total in whole shillings, rounded up" "$QR_AMT" "$(( (TOT + 99) / 100 * 100 ))"
check "...asked of Safaricom as Buy Goods" "$(da_last body.TrxCode)" "BG"; check "...the amount in shillings" "$(da_last body.Amount)" "$(( (TOT + 99) / 100 ))"; check "...the order number (without NX) as reference" "$(da_last body.RefNo)" "${N2#NX}"
N_QR=$(qr_count); cpost store_order_qr "{\"number\":\"$N2\"}" >/dev/null; check "asking again does not ask Safaricom again" "$(qr_count)" "$N_QR"
NQ=$(jget "$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P2,\"quantity\":1}],$DEL}")" order.number)
if [ -n "$NQ" ]; then r=$(cpost store_order_qr "{\"number\":\"$NQ\"}"); check "an order request not yet approved: no QR code" "$r" "not waiting for a payment"; check "...and no QR box" "$(qr_flag $NQ)" "false"; else check "an order request could be placed for the QR test" "no" "yes"; fi
r=$(apost store_admin_daraja_qr_test '{}'); check "the owner's KSh 1 test QR" "$(jget "$r" qr | cut -c1-22)" "data:image/png;base64,"; check "...for KSh 1" "$(da_last body.Amount)" "1"
r=$(apost store_admin_daraja_qr_test '{}'); check "...not again within seconds" "$r" "Wait a few seconds"
# (owner 2026-12-21) any amount, not only KSh 1
sql "UPDATE $DB.store_settings SET value = '0' WHERE name = 'daraja_qr_test_at'"
r=$(apost store_admin_daraja_qr_test '{"amount":"2,500"}'); check "a test QR for an amount the owner types" "$(jget "$r" amount)" "2500"; check "...asked of Safaricom for that amount" "$(da_last body.Amount)" "2500"
r=$(curl -s -X POST "$LI?action=store_admin_daraja_qr_test" -H "Content-Type: application/json" -d '{}'); check "the test QR needs the admin secret" "$r" "admin secret"
apost store_admin_save_daraja '{"enabled":true,"qr_enabled":false}' >/dev/null; check "switched off: the QR box goes" "$(qr_flag $N2)" "false"
echo "--- the owner's KSh 1 test"
r=$(apost store_admin_daraja_test '{"phone":"0700"}'); check "the test needs the owner's phone" "$r" "your M-Pesa phone number"
r=$(apost store_admin_daraja_test '{"phone":"0712345678"}'); TC=$(jget "$r" checkout_id); check "a KSh 1 prompt to the owner" "$(jget "$r" message)" "KSh 1 prompt was sent to 0712•••678"
check "...for KSh 1" "$(da_last body.Amount)" "1"
r=$(apost store_admin_daraja_test '{"phone":"0712345678"}'); check "...not twice in half a minute" "$r" "half a minute"
r=$(apost store_admin_daraja_test_check "{\"checkout_id\":\"$TC\"}"); check "before the PIN: still waiting" "$(jget "$r" status)" "waiting"
da_set "$TC" paid
r=$(apost store_admin_daraja_test_check "{\"checkout_id\":\"$TC\"}"); check "after it: it works" "$(jget "$r" message)" "It works"
r=$(apost store_admin_daraja_test_check '{"checkout_id":"nope"}'); check "an unknown test: not found" "$r" "not found"
# (owner 2026-12-21: "I can prompt any amount apart from KSh 1")
for bad in '"0"' '"abc"' '"250001"' '"1.5"' '-5'; do
  r=$(apost store_admin_daraja_test "{\"phone\":\"0712345678\",\"amount\":$bad}"); check "a prompt for $bad: refused" "$r" "whole amount in shillings, from 1 to 250,000"
done
sql "UPDATE $DB.store_settings SET value = '0' WHERE name = 'daraja_test_at'"
r=$(apost store_admin_daraja_test '{"phone":"0712345678","amount":"1,500"}'); TA=$(jget "$r" checkout_id); check "a prompt for the amount the owner types" "$(jget "$r" message)" "KSh 1,500 prompt was sent to 0712•••678"
check "...asked of Safaricom for KSh 1,500" "$(da_last body.Amount)" "1500"
check "...named NEXAPOS on the phone (it may be a real payment), not a test" "$(da_last body.AccountReference)" "NEXAPOS"
check "...kept with its amount" "$(sql "SELECT amount_shillings FROM $DB.store_daraja WHERE checkout_id = '$TA'")" "1500"
da_set "$TA" paid
r=$(apost store_admin_daraja_test_check "{\"checkout_id\":\"$TA\"}"); check "...and its check names the amount" "$(jget "$r" message)" "confirmed the KSh 1,500 payment"
sql "UPDATE $DB.store_settings SET value = '0' WHERE name = 'daraja_test_at'"
r=$(apost store_admin_daraja_test '{"phone":"0712345678","amount":250000}'); check "KSh 250,000 is allowed" "$(jget "$r" message)" "KSh 250,000 prompt was sent"
apost store_admin_save_daraja '{"enabled":false}' >/dev/null; r=$(get store_products); check "switched off: the shop stops offering it" "$(jget "$r" mpesa_prompt)" "false"
TOKEN=$OLD_TOKEN

echo "=== deleting a product; photos; signing out ==="
r=$(apost store_admin_delete_product "{\"id\":$P1}"); check "deleted" "$(jget "$r" success)" "true"
check_not "gone from the shop" "$(get store_products)" "Receipt printer"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_image&id=$IMG1"); check "its photos are gone" "$code" "404"
r=$(cget store_my_orders); check "old orders keep the item's name" "$r" "Receipt printer 58mm"
r=$(apost store_admin_save_product "{\"id\":$P1,\"name\":\"Back\",\"price_cents\":100}"); check "a deleted product cannot be edited" "$r" "was deleted"
r=$(apost store_admin_save_product "{\"id\":$P2,\"name\":\"Barcode scanner\",\"description\":\"USB\",\"price_cents\":250050,\"images\":[]}"); check "saving with no photos" "$(jget "$r" success)" "true"
r=$(cpost store_sign_out '{}'); check "signed out" "$(jget "$r" success)" "true"
r=$(cget store_me); check "the token no longer works" "$r" '"signed_out":true'

echo "=== customer accounts: password, forgot password, authenticator app ==="
totp_now() { "$PHP" -r 'require $argv[1]; $k=License\Services\Totp::unbase32($argv[2]); echo License\Services\Totp::hotp($k, intdiv(time(), 30) + (int) $argv[3]);' "$LIC/app/Services/Totp.php" "$1" "${2:-0}"; }
# every test runs from 127.0.0.1, which may ask for 10 codes an hour: the earlier sections' codes count as an hour old here
sql "UPDATE $DB.license_email_codes SET created_at = DATE_SUB(created_at, INTERVAL 2 HOUR)"
SB="secure-browser-$TS-abcdef"; SE="secure.person@example.com"
post store_sign_in_code "{\"email\":\"$SE\",\"browser_id\":\"$SB\"}" >/dev/null
r=$(post store_sign_in "{\"email\":\"$SE\",\"browser_id\":\"$SB\",\"code\":\"$(ecode $SE)\"}"); TOKEN=$(jget "$r" token)
check "a new customer has no password yet" "$(jget "$r" customer.has_password)" "false"; check "...and no authenticator" "$(jget "$r" customer.totp_on)" "false"
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"whatever123\"}"); check "no password yet: password sign-in refused, told to use a code" "$r" "No password yet"
r=$(cpost store_change_password '{"password":"short"}'); check "a password needs 8 characters" "$r" "at least 8"
r=$(cpost store_change_password '{"password":"first-pass-123"}'); check "the customer sets a password (none before: no current one asked)" "$(jget "$r" customer.has_password)" "true"
check "...stored hashed" "$(sql "SELECT password_hash LIKE '\$2y\$%' FROM $DB.store_customers WHERE email='$SE'")" "1"
check "...and an email says so" "$(jget "$(mail_last $SE)" subject)" "password was set"
NH=$(jget "$(mail_last $SE)" html); check "...in the glass look" "$NH" ">Your password was set</h1>"; check "...with a button to the account" "$NH" 'href="https://nexapos.cc/account/"'
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"first-pass-123\"}"); check "email + password signs in" "$(jget "$r" success)" "true"; T2=$(jget "$r" token)
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"wrong-pass-123\"}"); check "a wrong password: refused" "$r" "email or password is wrong"
r=$(post store_sign_in_password "{\"email\":\"nobody.here@example.com\",\"password\":\"wrong-pass-123\"}"); check "an unknown email: the same answer" "$r" "email or password is wrong"
r=$(cpost store_change_password '{"current":"nope-nope-1","password":"second-pass-123"}'); check "changing needs the current password" "$r" "current password is not right"
r=$(cpost store_change_password '{"current":"first-pass-123","password":"second-pass-123"}'); check "the password is changed" "$(jget "$r" success)" "true"
r=$(curl -s "$LI?action=store_me" -H "Authorization: Bearer $T2"); check "...other sign-ins end" "$r" '"signed_out":true'
r=$(cget store_me); check "...this one stays" "$(jget "$r" customer.email)" "$SE"
echo "--- authenticator app"
r=$(cpost store_totp_enable '{"code":"123456"}'); check "turning on needs the key first" "$r" "Start again"
r=$(cpost store_totp_begin '{}'); KEY=$(jget "$r" key); check "a key for the app" "$(echo "$KEY" | grep -cE '^[A-Z2-7]{32}$')" "1"; check "...with an otpauth address" "$(jget "$r" uri | cut -c1-15)" "otpauth://totp/"
r=$(cpost store_totp_enable '{"code":"000000"}'); check "a wrong code does not turn it on" "$r" "not right"
r=$(cpost store_totp_enable "{\"code\":\"$(totp_now $KEY)\"}"); check "a right code turns it on" "$(jget "$r" customer.totp_on)" "true"
BACKUP=$(jget "$r" backup_codes | "$PHP" -r '$c=json_decode(stream_get_contents(STDIN),true); echo count($c), " ", $c[0], " ", $c[1];')
check "...with 8 backup codes" "$(echo $BACKUP | cut -d' ' -f1)" "8"; B1=$(echo $BACKUP | cut -d' ' -f2); B2=$(echo $BACKUP | cut -d' ' -f3)
check "...an email says two-step sign-in is on (glass look)" "$(jget "$(mail_last $SE)" html)" ">Two-step sign-in is on</h1>"
check "...kept hashed" "$(sql "SELECT COUNT(*) FROM $DB.store_customer_codes c JOIN $DB.store_customers u ON u.id=c.customer_id WHERE u.email='$SE' AND c.code_hash='$B1'")" "0"
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"second-pass-123\"}"); check "now the password alone is not enough" "$(jget "$r" totp_required)" "true"
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"second-pass-123\",\"totp\":\"000000\"}"); check "...a wrong authenticator code: refused" "$r" "not right"
sql "UPDATE $DB.store_customers SET last_totp_step = 0 WHERE email='$SE'"
TC=$(totp_now $KEY)   # one code for both tries (two separate reads could fall either side of a 30-second step)
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"second-pass-123\",\"totp\":\"$TC\"}"); check "...password + authenticator code signs in" "$(jget "$r" success)" "true"
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"second-pass-123\",\"totp\":\"$TC\"}"); check "...the same code does not work twice" "$r" "not right"
post store_sign_in_code "{\"email\":\"$SE\",\"browser_id\":\"$SB\"}" >/dev/null; EC=$(ecode $SE)
r=$(post store_sign_in "{\"email\":\"$SE\",\"browser_id\":\"$SB\",\"code\":\"$EC\"}"); check "the emailed code alone is not enough either" "$(jget "$r" totp_required)" "true"
r=$(post store_sign_in "{\"email\":\"$SE\",\"browser_id\":\"$SB\",\"code\":\"$EC\",\"totp\":\"$B1\"}"); check "...the emailed code (not spent by the first try) + a backup code signs in" "$(jget "$r" success)" "true"
check "...a backup code use is emailed" "$(jget "$(mail_last $SE)" subject)" "backup code was used"
check "...the glass email says how many are left" "$(jget "$(mail_last $SE)" html)" "7 left."
r=$(cget store_me); check "...7 backup codes left" "$(jget "$r" customer.backup_codes_left)" "7"
post store_sign_in_code "{\"email\":\"$SE\",\"browser_id\":\"$SB\"}" >/dev/null
r=$(post store_sign_in "{\"email\":\"$SE\",\"browser_id\":\"$SB\",\"code\":\"$(ecode $SE)\",\"totp\":\"$B1\"}"); check "a backup code works once" "$r" "not right"
echo "--- authenticator codes cannot be guessed without end (security review 2026-12-25)"
sql "UPDATE $DB.license_email_codes SET created_at = DATE_SUB(created_at, INTERVAL 2 HOUR) WHERE email='$SE'"
GB="guess-browser-$TS-abcdef"
r=$(post store_sign_in "{\"email\":\"$SE\",\"browser_id\":\"$GB\",\"code\":\"1234\",\"totp\":\"000000\"}"); check "no emailed code asked for on this browser: refused before the authenticator code is looked at" "$r" "has expired"
check_not "...it says nothing about the authenticator code" "$r" "authenticator code is not right"
post store_sign_in_code "{\"email\":\"$SE\",\"browser_id\":\"$GB\"}" >/dev/null; GC=$(ecode $SE)
for i in 1 2 3 4 5; do post store_sign_in "{\"email\":\"$SE\",\"browser_id\":\"$GB\",\"code\":\"$GC\",\"totp\":\"00000$i\"}" >/dev/null; done
r=$(post store_sign_in "{\"email\":\"$SE\",\"browser_id\":\"$GB\",\"code\":\"$GC\",\"totp\":\"$B2\"}"); check "5 wrong authenticator guesses use up the emailed code: even the right codes are refused" "$r" "Too many wrong codes"
check "...the backup code was not spent by that refusal" "$(sql "SELECT COUNT(*) FROM $DB.store_customer_codes c JOIN $DB.store_customers u ON u.id=c.customer_id WHERE u.email='$SE' AND c.used_at IS NULL")" "7"
echo "--- forgot password"
post store_sign_in_code "{\"email\":\"$SE\",\"browser_id\":\"$SB\"}" >/dev/null; EC=$(ecode $SE)
r=$(post store_reset_password "{\"email\":\"$SE\",\"browser_id\":\"$SB\",\"code\":\"$EC\",\"password\":\"short\"}"); check "a new password needs 8 characters" "$r" "at least 8"
r=$(post store_reset_password "{\"email\":\"$SE\",\"browser_id\":\"$SB\",\"code\":\"$EC\",\"password\":\"third-pass-123\"}"); check "with the authenticator on, the reset needs its code too" "$(jget "$r" totp_required)" "true"
r=$(post store_reset_password "{\"email\":\"$SE\",\"browser_id\":\"$SB\",\"code\":\"$EC\",\"password\":\"third-pass-123\",\"totp\":\"$B2\"}"); check "emailed code + backup code set a new password" "$(jget "$r" success)" "true"; TOKEN=$(jget "$r" token)
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"second-pass-123\",\"totp\":\"x\"}"); check "the old password stops working" "$r" "email or password is wrong"
echo "--- turning the authenticator off"
r=$(cpost store_totp_disable '{"code":"000000"}'); check "turning off needs a code" "$r" "not right"
check "...a wrong code counts as a wrong try of the account (security review 2026-12-25)" "$(sql "SELECT COUNT(*) FROM $DB.store_signin_tries WHERE email='$SE' AND ip=''")" "1"
sql "UPDATE $DB.store_customers SET last_totp_step = 0 WHERE email='$SE'"
r=$(cpost store_totp_disable "{\"code\":\"$(totp_now $KEY)\"}"); check "a right code turns it off" "$(jget "$r" customer.totp_on)" "false"
check "...an email says it is off (glass look)" "$(jget "$(mail_last $SE)" html)" ">Two-step sign-in is off</h1>"
check "...the backup codes are gone" "$(sql "SELECT COUNT(*) FROM $DB.store_customer_codes c JOIN $DB.store_customers u ON u.id=c.customer_id WHERE u.email='$SE'")" "0"
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"third-pass-123\"}"); check "...the password alone works again" "$(jget "$r" success)" "true"
echo "--- too many wrong tries"
for i in 1 2 3 4 5 6 7 8; do post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"wrong-$i-xxxxx\"}" >/dev/null; done
r=$(post store_sign_in_password "{\"email\":\"$SE\",\"password\":\"third-pass-123\"}"); check "after 8 wrong tries even the right password waits" "$r" "Too many wrong tries"
r=$(TOKEN=""; curl -s -X POST "$LI?action=store_totp_begin" -H "Content-Type: application/json" -d '{}'); check "account security needs a sign-in" "$r" "Sign in"

echo "=== (2026-12-21) coupons for one customer ==="
B9="browser9-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"parts@example.com\",\"browser_id\":\"$B9\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"parts@example.com\",\"browser_id\":\"$B9\",\"code\":\"$(ecode parts@example.com)\"}")" token)
check "a parts customer signs in" "${#TOKEN}" "64"
r=$(apost store_admin_save_product '{"name":"Phone 45k","price_cents":4500000,"stock":9,"category":"Phones"}'); PP=$(jget "$r" id)
PDL='"delivery":{"name":"Parts Buyer","phone":"0733444555","address":"Kenyatta Ave","town":"Nairobi","region":"Testville"}'
r=$(curl -s -X POST "$LI?action=store_admin_send_coupon" -H "Content-Type: application/json" -d '{"email":"parts@example.com","amount_cents":50000}'); check "a coupon needs the admin secret" "$r" "admin secret"
r=$(apost store_admin_send_coupon '{"email":"nobody@example.com","amount_cents":50000}'); check "a coupon for an email with no account: refused" "$r" "no shop account"
r=$(apost store_admin_send_coupon '{"email":"parts@example.com","amount_cents":50050}'); check "a coupon in part shillings: refused" "$r" "whole shillings"
r=$(apost store_admin_send_coupon '{"email":"parts@example.com","amount_cents":"500"}'); check "a coupon amount as text: refused" "$r" "whole shillings"
r=$(apost store_admin_send_coupon '{"email":"parts@example.com","amount_cents":50000,"expires_on":"2001-01-01"}'); check "a last day in the past: refused" "$r" "from today"
r=$(apost store_admin_send_coupon '{"email":"parts@example.com","amount_cents":50000,"code":"ab"}'); check "a code of 2 letters: refused" "$r" "4 to 20"
r=$(apost store_admin_send_coupon '{"email":" Parts@Example.com ","amount_cents":500000,"note":"Thank you for coming back!"}')
CP=$(jget "$r" code); check "the owner sends a coupon" "$(jget "$r" success)" "true"; check "...a code of 8 letters and numbers" "$(echo "$CP" | grep -cE '^[2-9A-Z]{8}$')" "1"
check "...listed for the owner as unused" "$(jget "$r" coupons.0.state)" "unused"; check "...with the customer" "$(jget "$r" coupons.0.email)" "parts@example.com"
M=$(mail_last parts@example.com); check "the customer is emailed the coupon" "$(jget "$M" subject)" "A NexaPOS coupon for you: KSh 5,000 off"
check "...with the code" "$(jget "$M" text)" "Coupon code: $CP"; check "...and the owner's note" "$(jget "$M" text)" "Thank you for coming back!"
r=$(cget store_my_coupons); check "it is on the customer's account" "$(jget "$r" coupons.0.code)" "$CP"; check "...for KSh 5,000" "$(jget "$r" coupons.0.amount_cents)" "500000"
r=$(apost store_admin_send_coupon "{\"email\":\"payer@example.com\",\"amount_cents\":10000,\"code\":\"$CP\"}"); check "a code already given: refused" "$r" "already a coupon"
r=$(apost store_admin_send_coupon '{"email":"payer@example.com","amount_cents":10000,"code":"vip-2026"}'); check "the owner may choose the code" "$(jget "$r" code)" "VIP2026"
r=$(cpost store_check_coupon '{"code":"VIP2026"}'); check "another customer's coupon does not work" "$r" "not on your account"
r=$(cpost store_check_coupon "{\"code\":\"$(echo $CP | tr 'A-Z' 'a-z')\"}"); check "the customer's own code works (any case)" "$(jget "$r" coupon.amount_cents)" "500000"
r=$(cpost store_place_order "{\"payment\":\"request\",\"coupon\":\"VIP2026\",\"items\":[{\"product_id\":$PP,\"quantity\":1}],$PDL}"); check "an order with another customer's coupon: refused" "$r" "not on your account"
r=$(cpost store_place_order "{\"payment\":\"request\",\"coupon\":\"$CP\",\"items\":[{\"product_id\":$PP,\"quantity\":1}],$PDL}")
NC=$(jget "$r" order.number); check "the coupon comes off the order" "$(jget "$r" order.total_cents)" "4000000"
check "...shown on the order" "$(jget "$r" order.discount_cents)" "500000"; check "...with its code" "$(jget "$r" order.coupon_code)" "$CP"
check "...the items are still KSh 45,000" "$(jget "$r" order.items_cents)" "4500000"
check "...the owner's email shows it" "$(jget "$(mail_last owner@nexapos.test)" text)" "Coupon $CP: -KSh 5,000"
check "...the coupon is used" "$(jget "$(aget store_admin_coupons)" coupons.1.state)" "used"
r=$(cpost store_check_coupon "{\"code\":\"$CP\"}"); check "a used coupon: refused" "$r" "already used on order $NC"
r=$(cget store_my_coupons); check_not "...gone from the account" "$r" "$CP"
r=$(apost store_admin_delete_coupon "{\"code\":\"$CP\"}"); check "a used coupon cannot be taken back" "$r" "not used yet"
r=$(cpost store_cancel_order "{\"number\":\"$NC\"}"); check "the customer cancels that order" "$(jget "$r" order.status)" "cancelled"
r=$(cget store_my_coupons); check "...the coupon can be used again" "$(jget "$r" coupons.0.code)" "$CP"
r=$(apost store_admin_send_coupon '{"email":"parts@example.com","amount_cents":5000000}'); CBIG=$(jget "$r" code)
r=$(cpost store_place_order "{\"payment\":\"request\",\"coupon\":\"$CBIG\",\"items\":[{\"product_id\":$PP,\"quantity\":1}],$PDL}"); check "a coupon as big as the order: refused" "$r" "use it on an order of more than that"
r=$(apost store_admin_delete_coupon "{\"code\":\"$CBIG\"}"); check "the owner takes back an unused coupon" "$(jget "$r" success)" "true"
r=$(cpost store_check_coupon "{\"code\":\"$CBIG\"}"); check "...it no longer works" "$r" "not on your account"
r=$(apost store_admin_send_coupon '{"email":"parts@example.com","amount_cents":10000}'); COLD=$(jget "$r" code)
sql "UPDATE $DB.store_coupons SET expires_on = DATE_SUB(CURDATE(), INTERVAL 3 DAY) WHERE code = '$COLD'"
r=$(cpost store_check_coupon "{\"code\":\"$COLD\"}"); check "a coupon past its last day: refused" "$r" "ended on"
check "...shown to the owner as ended" "$(aget store_admin_coupons)" "\"code\":\"$COLD\",\"amount_cents\":10000,\"note\":\"\",\"expires_on\":"

echo "=== (2026-12-21) paying in parts ==="
part_info() { "$PHP" -r '$d=json_decode($argv[1],true); foreach($d["orders"] as $o){ if($o["number"]===$argv[2]){ $v=$o; foreach(explode(".",$argv[3]) as $k){ $v=is_array($v)&&array_key_exists($k,$v)?$v[$k]:""; } echo is_bool($v)?($v?"true":"false"):(is_array($v)?json_encode($v):$v); } }' "$(cget store_my_orders)" "$1" "$2"; }
apost store_admin_save_daraja '{"enabled":true}' >/dev/null
PAID0=$(jget "$(aget store_admin_overview)" paid_total_cents)
r=$(cpost store_place_order "{\"payment\":\"request\",\"coupon\":\"$CP\",\"items\":[{\"product_id\":$PP,\"quantity\":1}],$PDL}"); NP=$(jget "$r" order.number)
check "an order request of KSh 40,000 (after the coupon)" "$(jget "$r" order.total_cents)" "4000000"
r=$(apost store_admin_update_order "{\"number\":\"$NP\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 5551234\",\"parts\":[2000000,1000000]}"); check "parts that do not add up: refused" "$r" "add up to KSh 30,000 but the order is KSh 40,000"
r=$(apost store_admin_update_order "{\"number\":\"$NP\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 5551234\",\"parts\":[4000000]}"); check "one part only: refused" "$r" "2 to 6 parts"
r=$(apost store_admin_update_order "{\"number\":\"$NP\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 5551234\",\"parts\":[2000050,1999950]}"); check "a part in part shillings: refused" "$r" "whole shillings"
r=$(apost store_admin_update_order "{\"number\":\"$NP\",\"status\":\"requested\",\"parts\":[2000000,2000000]}"); check "parts on an unconfirmed request: refused" "$r" "to send the customer the parts"
r=$(apost store_admin_update_order "{\"number\":\"$NP\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 5551234\",\"parts\":[1500000,2500000]}")
check "the owner confirms it in 2 parts" "$(jget "$r" order.status)" "awaiting_payment"; check "...the parts are on the order" "$(jget "$r" order.parts.list)" '[{"amount_cents":1500000,"paid_cents":0},{"amount_cents":2500000,"paid_cents":0}]'
M=$(jget "$(mail_last parts@example.com)" text); check "the customer is told the parts" "$M" "Pay in 2 parts: KSh 15,000 now, then KSh 25,000."
check "...and what to pay now" "$M" "Pay now: KSh 15,000 (part 1 of 2). Left to pay in all: KSh 40,000."
check "the account shows the part due now" "$(part_info $NP due_now_cents)" "1500000"; check "...and the balance" "$(part_info $NP balance_cents)" "4000000"
check "...the M-Pesa prompt is offered" "$(part_info $NP can_prompt_mpesa)" "true"
r=$(cpost store_mpesa_prompt "{\"number\":\"$NP\",\"phone\":\"0733444555\"}"); check "the prompt is sent" "$(jget "$r" success)" "true"
check "...for the part due now (KSh 15,000)" "$(da_last body.Amount)" "15000"
CP1=$(da_last checkout); da_set "$CP1" paid
PN="{\"Body\":{\"stkCallback\":{\"MerchantRequestID\":\"m\",\"CheckoutRequestID\":\"$CP1\",\"ResultCode\":0,\"ResultDesc\":\"ok\",\"CallbackMetadata\":{\"Item\":[{\"Name\":\"Amount\",\"Value\":15000},{\"Name\":\"MpesaReceiptNumber\",\"Value\":\"TPT1PART01\"}]}}}}"
curl -s -X POST "$LI?action=store_pay_notice&k=$NK" -H "Content-Type: application/json" -d "$PN" >/dev/null
check "after part 1 the order still waits for the rest" "$(status_of $NP)" "awaiting_payment"
check "...KSh 15,000 is paid" "$(sql "SELECT paid_cents FROM $DB.store_orders WHERE number='$NP'")" "1500000"
check "...not counted as fully paid" "$(sql "SELECT IFNULL(paid_at,'none') FROM $DB.store_orders WHERE number='$NP'")" "none"
check "...the stock is held" "$(sql "SELECT stock_taken FROM $DB.store_orders WHERE number='$NP'")" "1"
M=$(mail_last parts@example.com); check "the customer gets a receipt for the part" "$(jget "$M" subject)" "Receipt for your NexaPOS order $NP (part payment)"
check "...listing the payment" "$(jget "$M" text)" "Payment 1: KSh 15,000 by M-Pesa (TPT1PART01)"; check "...and what is left" "$(jget "$M" text)" "Left to pay: KSh 25,000"
check "...the HTML receipt says part paid" "$(jget "$M" html)" ">PART PAID</span>"; check "...and what is left" "$(jget "$M" html)" "KSh 25,000"
check "...and the coupon" "$(jget "$M" text)" "Coupon $CP: -KSh 5,000"
check "the account shows part 2 due" "$(part_info $NP due_now_cents)" "2500000"; check "...the receipt so far" "$(part_info $NP receipt.balance_cents)" "2500000"
check "...it can no longer be cancelled" "$(part_info $NP can_cancel)" "false"
r=$(cpost store_cancel_order "{\"number\":\"$NP\"}"); check "...cancelling is refused" "$r" "can no longer be cancelled"
check "the owner's totals count the part paid" "$(jget "$(aget store_admin_overview)" paid_total_cents)" "$((PAID0 + 1500000))"
r=$(apost store_admin_update_order "{\"number\":\"$NP\",\"status\":\"awaiting_payment\",\"parts\":[]}"); check "the parts cannot be taken away once a part is paid" "$r" "Part of this order is paid already"
r=$(apost store_admin_update_order "{\"number\":\"$NP\",\"status\":\"processing\",\"notify\":false}"); check "the owner prepares it before the rest is paid" "$(jget "$r" order.status)" "processing"
check "...and is reminded of the balance" "$r" "KSh 25,000 is still to be paid on this order."
check "...still not fully paid" "$(sql "SELECT IFNULL(paid_at,'none') FROM $DB.store_orders WHERE number='$NP'")" "none"
check "...the customer can still pay the rest" "$(part_info $NP can_pay_mpesa)" "true"
till_pays TPT2PART02 2500000 "PARTS BUYER" "254733***555"
r=$(apost store_admin_check_mpesa '{}'); check "part 2 from the order's phone, the exact amount: matched" "$(jget "$r" matched)" "1"
check "...fully paid" "$(sql "SELECT paid_cents FROM $DB.store_orders WHERE number='$NP'")" "4000000"
check "...the order stays where the owner put it" "$(status_of $NP)" "processing"
check "...now counted as paid" "$(sql "SELECT paid_at IS NOT NULL FROM $DB.store_orders WHERE number='$NP'")" "1"
check "...the code is used on that order" "$(used_by TPT2PART02)" "Website order $NP"
M=$(jget "$(mail_last parts@example.com)" text); check "the receipt lists both payments" "$M" "Payment 2: KSh 25,000 by M-Pesa (TPT2PART02)"; check "...fully paid" "$M" "Fully paid - thank you."
check "the account shows nothing left" "$(part_info $NP balance_cents)" "0"; check "...no M-Pesa box any more" "$(part_info $NP can_pay_mpesa)" "false"
check "the owner's totals count all of it" "$(jget "$(aget store_admin_overview)" paid_total_cents)" "$((PAID0 + 4000000))"
echo "--- a smaller payment, a QR code and Paystack for the part due, then the owner marks the rest paid"
r=$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$PP,\"quantity\":1}],$PDL}"); NQ2=$(jget "$r" order.number)
apost store_admin_update_order "{\"number\":\"$NQ2\",\"status\":\"awaiting_payment\",\"payment_details\":\"Till 5551234\",\"parts\":[1000000,1500000,2000000],\"notify\":false}" >/dev/null
till_pays TPT3PART03 400000 "PARTS BUYER" "254733***555"
r=$(cpost store_pay_mpesa "{\"number\":\"$NQ2\",\"message\":\"TPT3PART03 Confirmed. Ksh4,000.00 sent\"}"); check "a payment smaller than the part is taken towards it" "$(jget "$r" order.paid_cents)" "400000"
check "...KSh 6,000 of part 1 is left" "$(jget "$r" order.due_now_cents)" "600000"; check "...still part 1" "$(jget "$r" order.parts.part_now)" "1"
apost store_admin_save_daraja '{"enabled":true,"qr_enabled":true}' >/dev/null
r=$(cpost store_order_qr "{\"number\":\"$NQ2\"}"); check "the QR code is for the part due now" "$(jget "$r" amount_cents)" "600000"
apost store_admin_save_daraja '{"enabled":true,"qr_enabled":false}' >/dev/null
r=$(cpost store_pay_order "{\"number\":\"$NQ2\"}")
if [ "$(jget "$r" success)" = "true" ]; then check "Paystack asks for the part due now" "$(sql "SELECT amount_minor FROM $DB.store_payments p JOIN $DB.store_orders o ON o.id = p.order_id WHERE o.number='$NQ2' ORDER BY p.id DESC LIMIT 1")" "600000"; else check "Paystack is offered for the part (or says why not)" "$r" "not available"; fi
r=$(apost store_admin_update_order "{\"number\":\"$NQ2\",\"status\":\"awaiting_payment\",\"parts\":[1000000,3500000],\"notify\":false}"); check "the owner changes the parts still to pay" "$(jget "$r" order.parts.list)" '[{"amount_cents":1000000,"paid_cents":400000},{"amount_cents":3500000,"paid_cents":0}]'
r=$(apost store_admin_update_order "{\"number\":\"$NQ2\",\"status\":\"paid\",\"note\":\"Rest paid in cash.\"}"); check "the owner marks the rest paid" "$(jget "$r" order.status)" "paid"
check "...recorded as the rest" "$(sql "SELECT CONCAT(amount_cents, '/', method) FROM $DB.store_order_payments p JOIN $DB.store_orders o ON o.id = p.order_id WHERE o.number='$NQ2' ORDER BY p.id DESC LIMIT 1")" "4100000/Confirmed by NexaPOS"
M=$(jget "$(mail_last parts@example.com)" text); check "...the customer gets the receipt" "$M" "Payment 2: KSh 41,000 by Confirmed by NexaPOS"; check "...fully paid" "$M" "Fully paid"
r=$(cget store_my_orders); check "an order paid in one go still shows as before" "$(jget "$(cpost store_check_order "{\"number\":\"$NC\"}")" order.parts)" "null"
TOKEN=$OLD_TOKEN

echo "=== (2026-12-21) photos on a sale made outside the online shop ==="
sql "UPDATE $DB.store_orders SET created_at = DATE_SUB(created_at, INTERVAL 2 HOUR)"
SAVED_TOKEN=$TOKEN
r=$(apost store_admin_save_product '{"name":"Photo sale phone","price_cents":3000000,"stock":3,"category":"Phones"}'); PSP=$(jget "$r" id)
up() { jget "$(apost store_admin_upload_image "{\"data\":\"$PNG\"}")" id; }
F1=$(up); F2=$(up); F3=$(up); F4=$(up); F5=$(up)
PDAY=$("$PHP" -r 'echo gmdate("Y-m-d", time() - 3 * 86400);')
r=$(apost store_admin_record_past_sale "{\"email\":\"photo.buyer@example.com\",\"delivered_on\":\"$PDAY\",\"invite\":false,\"items\":[{\"product_id\":$PSP,\"quantity\":1,\"price_cents\":3000000,\"photos\":[$F1,$F2,$F3,$F4,$F5]}]}"); check "more than 4 photos for an item: refused" "$r" "At most 4 photos"
r=$(apost store_admin_record_past_sale "{\"email\":\"photo.buyer@example.com\",\"delivered_on\":\"$PDAY\",\"invite\":false,\"items\":[{\"product_id\":$PSP,\"quantity\":1,\"price_cents\":3000000,\"photos\":[\"$F1\"]}]}"); check "a photo id as text: refused" "$r" "could not be found"
r=$(apost store_admin_record_past_sale "{\"email\":\"photo.buyer@example.com\",\"delivered_on\":\"$PDAY\",\"invite\":false,\"items\":[{\"product_id\":$PSP,\"quantity\":1,\"price_cents\":3000000,\"photos\":[$F1]},{\"product_id\":$PSP,\"quantity\":1,\"price_cents\":3000000,\"photos\":[$F1]}]}"); check "the same photo on two items: refused" "$r" "could not be found"
r=$(apost store_admin_record_past_sale "{\"email\":\"photo.buyer@example.com\",\"delivered_on\":\"$PDAY\",\"invite\":false,\"items\":[{\"product_id\":$PSP,\"quantity\":1,\"price_cents\":3000000,\"photos\":[$IMG1]}]}"); check "a product's photo cannot be taken: refused" "$r" "could not be found"
r=$(apost store_admin_record_past_sale "{\"email\":\"photo.buyer@example.com\",\"delivered_on\":\"$PDAY\",\"invite\":false,\"items\":[{\"product_id\":$PSP,\"quantity\":1,\"price_cents\":3000000,\"photos\":[999999]}]}"); check "an unknown photo: refused" "$r" "could not be found"
check "...nothing was saved by the refusals" "$(sql "SELECT COUNT(*) FROM $DB.store_images WHERE order_item_id IS NOT NULL")" "0"
r=$(apost store_admin_record_past_sale "{\"email\":\"photo.buyer@example.com\",\"delivered_on\":\"$PDAY\",\"invite\":false,\"items\":[{\"product_id\":$PSP,\"details\":\"128GB\",\"quantity\":1,\"price_cents\":3000000,\"photos\":[$F2,$F1]},{\"product_id\":$PSP,\"quantity\":1,\"price_cents\":2500000}]}")
NPH=$(jget "$r" order.number); check "a past sale with photos is saved" "$(jget "$r" success)" "true"
check "...the owner sees the item's photos in order" "$(jget "$r" order.items.0.photos)" "[$F2,$F1]"
check "...an item without photos has none" "$(jget "$r" order.items.1.photos)" "[]"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_image&id=$F1"); check "the sale's photo is not public" "$code" "404"
code=$(curl -s -o /dev/null -w "%{http_code} %{content_type}" "$LI?action=store_admin_image&id=$F1" -H "X-Admin-Secret: $SECRET"); check "...the owner sees it" "$code" "200 image/"
r=$(apost store_admin_save_product "{\"id\":$PSP,\"name\":\"Photo sale phone\",\"price_cents\":3000000,\"images\":[$F1]}"); check "...it cannot be moved onto a product" "$r" "could not be found"
sql "UPDATE $DB.store_images SET created_at = DATE_SUB(created_at, INTERVAL 2 DAY) WHERE id IN ($F1,$F2,$F3)"
apost store_admin_upload_image "{\"data\":\"$PNG\"}" >/dev/null
check "...it stays when unsaved photos are cleared" "$(sql "SELECT COUNT(*) FROM $DB.store_images WHERE id IN ($F1,$F2)")" "2"
check "...an unsaved photo is cleared" "$(sql "SELECT COUNT(*) FROM $DB.store_images WHERE id = $F3")" "0"
B6="browser6-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"photo.buyer@example.com\",\"browser_id\":\"$B6\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"photo.buyer@example.com\",\"browser_id\":\"$B6\",\"code\":\"$(ecode photo.buyer@example.com)\"}")" token)
r=$(cget store_my_orders); check "the buyer sees the photos on the order" "$(jget "$r" orders.0.items.0.photos)" "[$F2,$F1]"
code=$(curl -s -o /dev/null -w "%{http_code} %{content_type}" "$LI?action=store_order_image&id=$F2" -H "Authorization: Bearer $TOKEN"); check "...and can open them" "$code" "200 image/"
h=$(curl -s -D - -o /dev/null "$LI?action=store_order_image&id=$F2" -H "Authorization: Bearer $TOKEN"); check "...never kept by anyone in between" "$h" "private, no-store"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_order_image&id=$IMG1" -H "Authorization: Bearer $TOKEN"); check "...a product photo is not an order photo" "$code" "404"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_order_image&id=$F2"); check "signed out: no photo" "$code" "401"
B7="browser7-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"other.photo@example.com\",\"browser_id\":\"$B7\"}" >/dev/null
T7=$(jget "$(post store_sign_in "{\"email\":\"other.photo@example.com\",\"browser_id\":\"$B7\",\"code\":\"$(ecode other.photo@example.com)\"}")" token)
check "another customer signs in" "${#T7}" "64"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_order_image&id=$F2" -H "Authorization: Bearer $T7"); check "another customer: no photo" "$code" "404"
r=$(apost store_admin_link_order "{\"number\":\"$NPH\",\"email\":\"oldbuyer@example.com\"}"); check "moved to another account" "$(jget "$r" success)" "true"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_order_image&id=$F2" -H "Authorization: Bearer $TOKEN"); check "...the first buyer no longer sees the photos" "$code" "404"
TOKEN=$SAVED_TOKEN

echo "=== (2026-12-21) small copies of the shop's photos (s=t) ==="
# the live server draws pictures (GD); a second licence server here does too, like production
GD_PORT=8996; kill_port $GD_PORT
env DB_NAME="$DB" LICENSE_ADMIN_SECRET="$SECRET" PAYSTACK_BASE_URL="$FP" BREVO_API_KEY=fake-brevo-key MAIL_FROM=noreply@nexapos.test BREVO_BASE_URL="$FP" NOTIFY_EMAIL=owner@nexapos.test \
  "$PHP" -d extension=gd -S 127.0.0.1:$GD_PORT -t "$LIC/public" >/tmp/store_li_gd.log 2>&1 &
sleep 2
GD="http://127.0.0.1:$GD_PORT/index.php"
BIG=$("$PHP" -d extension=gd -r '$i=imagecreatetruecolor(1600,1200); for($x=0;$x<1600;$x+=40){ imagefilledrectangle($i,$x,0,$x+39,1199,imagecolorallocate($i,($x*7)%256,($x*3)%256,($x*5)%256)); } ob_start(); imagejpeg($i,null,92); echo base64_encode(ob_get_clean());')
echo "{\"data\":\"$BIG\"}" > /tmp/store_big.json
r=$(curl -s -X POST "$GD?action=store_admin_upload_image" -H "Content-Type: application/json" -H "X-Admin-Secret: $SECRET" --data-binary @/tmp/store_big.json); BIGID=$(jget "$r" id); check "a big photo is taken" "$(jget "$r" width)" "1600"
r=$(apost store_admin_save_product "{\"name\":\"Big photo phone\",\"price_cents\":100000,\"images\":[$BIGID]}"); check "...on a product" "$(jget "$r" success)" "true"
FULL=$(curl -s -o /dev/null -w "%{size_download}" "$GD?action=store_image&id=$BIGID")
r=$(curl -s -o /tmp/store_small.jpg -w "%{http_code} %{content_type} %{size_download}" "$GD?action=store_image&id=$BIGID&s=t"); check "the small copy is served as a JPEG" "$r" "200 image/jpeg"
SMALL=$(echo "$r" | awk '{print $3}'); check "...much smaller than the photo ($SMALL of $FULL bytes)" "$([ "$SMALL" -gt 0 ] && [ $((SMALL * 2)) -lt "$FULL" ] && echo yes)" "yes"
check "...400 px on its short side" "$("$PHP" -r '$i=getimagesize($argv[1]); echo $i[0]."x".$i[1];' /tmp/store_small.jpg)" "533x400"
check "...kept for next time" "$(sql "SELECT thumb IS NOT NULL FROM $DB.store_images WHERE id = $BIGID")" "1"
r=$(curl -s -o /dev/null -w "%{http_code} %{size_download}" "$GD?action=store_image&id=$BIGID&s=t"); check "...served again from what was kept" "$r" "200 $SMALL"
h=$(curl -s -D - -o /dev/null "$GD?action=store_image&id=$BIGID&s=t"); check "...kept by browsers for a year" "$h" "max-age=31536000, immutable"
r=$(curl -s -o /dev/null -w "%{http_code} %{size_download}" "$GD?action=store_image&id=$BIGID"); check "the full photo is unchanged" "$r" "200 $FULL"
SMALLP=$(jget "$(apost store_admin_upload_image "{\"data\":\"$PNG\"}")" id)
r=$(curl -s -o /dev/null -w "%{http_code} %{content_type}" "$GD?action=store_image&id=$SMALLP&s=t"); check "a photo already small: the photo itself" "$r" "200 image/png"
code=$(curl -s -o /dev/null -w "%{http_code}" "$GD?action=store_image&id=$F1&s=t"); check "a sale's private photo: still not public as a small copy" "$code" "404"
code=$(curl -s -o /dev/null -w "%{http_code}" "$GD?action=store_image&id=$RP1&s=t"); check "a hidden review's photo: still not public as a small copy" "$code" "404"
sql "UPDATE $DB.store_images SET thumb = NULL WHERE id = $BIGID"
r=$(curl -s -o /dev/null -w "%{http_code} %{size_download}" "$LI?action=store_image&id=$BIGID&s=t"); check "a server that cannot draw pictures sends the full photo" "$r" "200 $FULL"
echo "=== (owner 2026-12-28) the sale and delivery agreement, signed on the website ==="
sigpng() { "$PHP" -d extension=gd -r '$i=imagecreatetruecolor(400,120); imagefill($i,0,0,imagecolorallocate($i,255,255,255)); if($argv[1]!=="blank"){ imagesetthickness($i,4); $k=imagecolorallocate($i,10,10,40); imageline($i,20,90,120,30,$k); imageline($i,120,30,220,95,$k); imageline($i,220,95,380,$argv[1]==="ink2"?100:40,$k); } ob_start(); imagepng($i); echo "data:image/png;base64,".base64_encode(ob_get_clean());' "$1"; }
INK=$(sigpng ink); BLANK=$(sigpng blank)
gcget() { curl -s "$GD?action=$1${2:+&$2}" -H "Authorization: Bearer $TOKEN"; }
gcpostf() { echo "$2" > /tmp/store_sig.json; curl -s -X POST "$GD?action=$1" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" --data-binary @/tmp/store_sig.json; }
gapostf() { echo "$2" > /tmp/store_sig.json; curl -s -X POST "$GD?action=$1" -H "Content-Type: application/json" -H "X-Admin-Secret: $SECRET" --data-binary @/tmp/store_sig.json; }
B10="browser10-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"agree.buyer@example.com\",\"browser_id\":\"$B10\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"agree.buyer@example.com\",\"browser_id\":\"$B10\",\"code\":\"$(ecode agree.buyer@example.com)\"}")" token)
check "a buyer signs in to sign an agreement" "${#TOKEN}" "64"
AG_TOKEN=$TOKEN
AG1=$(order_confirmed)
AG_REQ=$(jget "$(cpost store_place_order "{\"payment\":\"request\",\"items\":[{\"product_id\":$P2,\"quantity\":1}],$DEL}")" order.number)
r=$(aget store_admin_signature); check "no owner signature at first" "$(jget "$r" signature)" "null"
r=$(gcget store_agreement "number=$AG1"); check "the agreement: not signed, cannot be signed before the owner signs" "$(jget "$r" agreement.signed) $(jget "$r" agreement.can_sign) $(jget "$r" agreement.terms_version)" "false false 2026-12-29"
SIGN_BODY() { echo "{\"number\":\"$1\",\"terms_version\":\"2026-12-29\",\"agree\":true,\"buyer_name\":\"$2\",\"buyer_id_no\":\"12345678\",\"buyer_signature\":\"$3\"${4:+,$4}}"; }
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Wanjiru Kamau' "$INK")"); check "...signing is refused until the owner signs" "$(jget "$r" message)" "seller has not signed yet"
r=$(gapostf store_admin_save_signature "{\"name\":\"Felix Owner\",\"signature\":\"$BLANK\"}"); check "the owner: an empty box is not a signature" "$(jget "$r" success) $(jget "$r" message)" "false Sign in the box"
r=$(gapostf store_admin_save_signature "{\"name\":\"\",\"signature\":\"$INK\"}"); check "...a name is needed" "$(jget "$r" message)" "Write the name"
r=$(gapostf store_admin_save_signature "{\"name\":\"Felix Owner\",\"signature\":\"data:image/jpeg;base64,$PNG\"}"); check "...only a drawn PNG" "$(jget "$r" success)" "false"
r=$(gapostf store_admin_save_signature "{\"name\":\"Felix Owner\",\"signature\":\"$INK\"}"); check "...signs once" "$(jget "$r" success) $(jget "$r" signature.name)" "true Felix Owner"
check "...the signature is kept as a picture" "$(jget "$r" signature.signature | cut -c1-22)" "data:image/png;base64,"
OWNER_SIG1=$(jget "$r" signature.signature)
r=$(curl -s "$GD?action=store_admin_signature"); check "...nobody else can see it" "$(jget "$r" success)" "false"
r=$(gcget store_agreement "number=$AG1"); check "the buyer can now sign; the owner's name and signature are on it" "$(jget "$r" agreement.can_sign) $(jget "$r" agreement.seller.name)" "true Felix Owner"
r=$(gcget store_agreement "number=$AG_REQ"); check "...an order not confirmed yet cannot be signed" "$(jget "$r" agreement.can_sign)" "false"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG_REQ 'Wanjiru Kamau' "$INK")"); check "...and signing it is refused" "$(jget "$r" message)" "cannot be signed now"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Wanjiru Kamau' "$INK" | sed 's/"agree":true/"agree":false/')"); check "the buyer must tick that they agree" "$(jget "$r" message)" "Tick the box"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Wanjiru Kamau' "$INK" | sed 's/"terms_version":"2026-12-29"/"terms_version":"2020-01-01"/')"); check "...old words cannot be signed" "$(jget "$r" message)" "agreement has changed"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Wanjiru Kamau' "$BLANK")"); check "...an empty box is not a signature" "$(jget "$r" message)" "Sign in your box"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'w@example.com' "$INK")"); check "...an email is not a name" "$(jget "$r" message)" "full name"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Wanjiru Kamau' "$INK" "\"witness_name\":\"Otieno Witness\"")"); check "...a witness who gave a name must sign too" "$(jget "$r" message)" "witness signs in their box"
B11="browser11-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"other.signer@example.com\",\"browser_id\":\"$B11\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"other.signer@example.com\",\"browser_id\":\"$B11\",\"code\":\"$(ecode other.signer@example.com)\"}")" token)
check "another customer signs in" "${#TOKEN}" "64"
r=$(gcget store_agreement "number=$AG1"); check "another customer cannot see the agreement" "$(jget "$r" message)" "Order not found"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Wanjiru Kamau' "$INK")"); check "...nor sign it" "$(jget "$r" message)" "Order not found"
TOKEN=$AG_TOKEN
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Wanjiru Kamau 😊' "$INK" "\"witness_name\":\"Otieno Witness\",\"witness_id_no\":\"87654321\",\"witness_phone\":\"0711000111\",\"witness_signature\":\"$INK\"")")
check "the buyer signs, with a witness" "$(jget "$r" success) $(jget "$r" agreement.signed) $(jget "$r" agreement.witness.name)" "true true Otieno Witness"
check "...the buyer's name and ID as written" "$(jget "$r" agreement.buyer.name) / $(jget "$r" agreement.buyer.id_no)" "Wanjiru Kamau 😊 / 12345678"
check "...a 16-character fingerprint" "$(jget "$r" agreement.fingerprint | grep -cE '^[0-9a-f]{16}$')" "1"
check "...the owner's signature is on it" "$(jget "$r" agreement.seller.signature)" "$OWNER_SIG1"
check "...what was agreed is kept (the goods, the total)" "$(jget "$r" agreement.snapshot.number) $(jget "$r" agreement.snapshot.total_cents)" "$AG1 "
check_not "...with no email in it" "$(jget "$r" agreement.snapshot)" "@"
r=$(gcpostf store_sign_agreement "$(SIGN_BODY $AG1 'Someone Else' "$INK")"); check "it cannot be signed twice" "$(jget "$r" message)" "already signed"
check "...kept once, the emoji too" "$(sql "SELECT COUNT(*), MAX(HEX(buyer_name)) FROM $DB.store_agreements WHERE order_id = (SELECT id FROM $DB.store_orders WHERE number = '$AG1')")" "1	$("$PHP" -r 'echo strtoupper(bin2hex("Wanjiru Kamau \u{1F60A}"));')"
r=$(cget store_my_orders); check "the buyer's orders say it is signed" "$("$PHP" -r '$d=json_decode($argv[1],true); foreach($d["orders"] as $o) if($o["number"]===$argv[2]) echo $o["agreement_signed_at"]===null?"no":"signed";' "$r" "$AG1")" "signed"
check "...and the unsigned one is not" "$("$PHP" -r '$d=json_decode($argv[1],true); foreach($d["orders"] as $o) if($o["number"]===$argv[2]) echo $o["agreement_signed_at"]===null?"no":"signed";' "$r" "$AG_REQ")" "no"
r=$(aget store_admin_agreement "number=$AG1"); check "the owner sees the signed agreement, with where it was signed from" "$(jget "$r" agreement.signed) $(jget "$r" agreement.ip)" "true 127.0.0.1"
r=$(gapostf store_admin_save_signature "{\"name\":\"Felix New\",\"signature\":\"$(sigpng ink2)\"}"); check "the owner can sign again" "$(jget "$r" signature.name) $( [ "$(jget "$r" signature.signature)" != "$OWNER_SIG1" ] && echo new)" "Felix New new"
r2=$(gcget store_agreement "number=$AG1"); check "a new owner signature leaves a signed agreement as it was signed" "$(jget "$r2" agreement.seller.name) $( [ "$(jget "$r2" agreement.seller.signature)" = "$OWNER_SIG1" ] && echo same)" "Felix Owner same"
apost store_admin_save_signature "{\"name\":\"Felix Owner\",\"signature\":\"$INK\"}" >/dev/null
AG2=$(order_confirmed)
echo "$(SIGN_BODY $AG2 'Wanjiru Kamau' "$INK")" > /tmp/store_sig.json
r=$(curl -s -X POST "$LI?action=store_sign_agreement" -H "Content-Type: application/json" -H "Authorization: Bearer $TOKEN" --data-binary @/tmp/store_sig.json); check "a server that cannot draw pictures still takes a PNG signature" "$(jget "$r" agreement.signed)" "true"
rm -f /tmp/store_sig.json
kill_port $GD_PORT; rm -f /tmp/store_big.json /tmp/store_small.jpg

echo "=== (owner 2026-12-29) a sale recorded with only part paid: the balance is invoiced by the owner ==="
apost store_admin_save_daraja '{"enabled":true,"qr_enabled":false}' >/dev/null
r=$(apost store_admin_save_product '{"name":"Balance phone","price_cents":3900000,"stock":4,"category":"Phones"}'); PBL=$(jget "$r" id)
BSTOCK=$(stock_of $PBL)
BITEMS="[{\"product_id\":$PBL,\"details\":\"512GB\",\"quantity\":1,\"price_cents\":3900000}]"
BDAY=$("$PHP" -r 'echo gmdate("Y-m-d", time() - 2 * 86400);')
r=$(apost store_admin_record_past_sale "{\"email\":\"balance.buyer@example.com\",\"delivered_on\":\"$BDAY\",\"paid_cents\":3900000,\"paid_method\":\"Cash\",\"items\":$BITEMS}"); check "paid as much as the total: refused (that is paid in full)" "$r" "less than the total (KSh 39,000)"
r=$(apost store_admin_record_past_sale "{\"email\":\"balance.buyer@example.com\",\"delivered_on\":\"$BDAY\",\"paid_cents\":50,\"paid_method\":\"Cash\",\"items\":$BITEMS}"); check "paid less than KSh 1: refused" "$r" "at least KSh 1"
r=$(apost store_admin_record_past_sale "{\"email\":\"balance.buyer@example.com\",\"delivered_on\":\"$BDAY\",\"paid_cents\":\"1500000\",\"paid_method\":\"Cash\",\"items\":$BITEMS}"); check "an amount as text: refused" "$r" "at least KSh 1"
r=$(apost store_admin_record_past_sale "{\"email\":\"balance.buyer@example.com\",\"delivered_on\":\"$BDAY\",\"paid_cents\":1500000,\"paid_method\":\"Gold\",\"items\":$BITEMS}"); check "an unknown way of paying: refused" "$r" "Choose how they paid"
check "...nothing saved by the refusals" "$(sql "SELECT COUNT(*) FROM $DB.store_order_items WHERE product_id = $PBL")" "0"
r=$(apost store_admin_record_past_sale "{\"email\":\"Balance.Buyer@example.com\",\"name\":\"Mary Wambui\",\"phone\":\"0722000999\",\"delivered_on\":\"$BDAY\",\"paid_cents\":1500000,\"paid_method\":\"M-Pesa\",\"paid_reference\":\"TBL1PAID01\",\"items\":$BITEMS}")
NB=$(jget "$r" order.number); check "a sale with only part paid is saved" "$(jget "$r" order.status)" "delivered"
check "...KSh 15,000 paid" "$(jget "$r" order.paid_cents)" "1500000"; check "...KSh 24,000 left" "$(jget "$r" order.balance_cents)" "2400000"
check "...the balance is invoiced by the owner, none sent yet" "$(jget "$r" order.invoice.amount_cents)" "0"
check "...nothing due until then" "$(jget "$r" order.due_now_cents)" "0"
check "...not counted as fully paid" "$(sql "SELECT IFNULL(paid_at,'none') FROM $DB.store_orders WHERE number='$NB'")" "none"
check "...the payment is on the order, recorded by the owner, on the sale's day" "$(sql "SELECT CONCAT(amount_cents, '/', method, '/', reference, '/', p.by_owner, '/', DATE(p.created_at)) FROM $DB.store_order_payments p JOIN $DB.store_orders o ON o.id = p.order_id WHERE o.number='$NB'")" "1500000/M-Pesa/TBL1PAID01/1/$BDAY"
check "...the stock is not touched" "$(stock_of $PBL)" "$BSTOCK"
check "...the update says partial payment, not the balance" "$(jget "$r" order.history.0.note)" "Partial payment: KSh 15,000 (M-Pesa TBL1PAID01). An invoice for the balance will be sent."
check "...the owner's list shows the balance" "$(jget "$(aget store_admin_orders "status=balance")" orders.0.number)" "$NB"
M=$(mail_last balance.buyer@example.com); check "the buyer is emailed (review invitation)" "$(jget "$M" subject)" "How is your Balance phone"
check "...told it is a partial payment" "$(jget "$M" text)" "Partial payment received."; check_not "...never the balance" "$(jget "$M" text)" "24,000"; check_not "...nor left to pay" "$(jget "$M" text)" "Left to pay"
check "...and that the invoice comes" "$(jget "$M" text)" "We will send you an invoice for the balance soon"
BB="browserB-$TS-abcdefgh"
post store_sign_in_code "{\"email\":\"balance.buyer@example.com\",\"browser_id\":\"$BB\"}" >/dev/null
TOKEN=$(jget "$(post store_sign_in "{\"email\":\"balance.buyer@example.com\",\"browser_id\":\"$BB\",\"code\":\"$(ecode balance.buyer@example.com)\"}")" token)
check "the buyer signs in" "${#TOKEN}" "64"
check "...sees the order, delivered" "$(part_info $NB status)" "delivered"
check "...with its updates" "$(part_info $NB history)" "Partial payment: KSh 15,000"
check "...a partial payment, the balance hidden" "$(part_info $NB paid_cents)/$(part_info $NB balance_cents)/$(part_info $NB part_payment)" "1500000/0/true"
check_not "...the balance is nowhere in what the buyer gets" "$(cget store_my_orders)" "2400000"; check_not "...nor in words" "$(cget store_my_orders)" "24,000"
check "...no invoice yet" "$(part_info $NB invoice.amount_cents)" "0"
check "...a receipt for the part paid, no balance on it" "$(part_info $NB receipt.balance_cents)/$(part_info $NB receipt.part_payment)" "0/true"
check "...cannot pay before the invoice (no prompt, no till box, no Paystack)" "$(part_info $NB can_prompt_mpesa)/$(part_info $NB can_pay_mpesa)/$(part_info $NB can_pay_online)" "false/false/false"
r=$(cpost store_mpesa_prompt "{\"number\":\"$NB\",\"phone\":\"0722000999\"}"); check "...a prompt is refused" "$r" "not waiting for a payment"
check "...it is still reviewable (it was delivered)" "$(cget store_my_orders)" "\"product_id\":$PBL"
r=$(apost store_admin_update_order "{\"number\":\"$NB\",\"status\":\"delivered\",\"parts\":[2000000,1900000]}"); check "the owner cannot split its balance into parts" "$r" "paid by invoice"
r=$(apost store_admin_send_invoice "{\"number\":\"$NQ2\",\"amount_cents\":100000}"); check "an invoice for an order paid in parts the usual way: refused" "$r" "recorded with only part paid"
r=$(apost store_admin_send_invoice "{\"number\":\"$NB\",\"amount_cents\":2400100}"); check "an invoice for more than the balance: refused" "$r" "from KSh 1 to the balance (KSh 24,000)"
r=$(apost store_admin_send_invoice "{\"number\":\"$NB\",\"amount_cents\":1000050}"); check "an invoice in part shillings: refused" "$r" "whole shillings"
r=$(curl -s -X POST "$LI?action=store_admin_send_invoice" -H "Content-Type: application/json" -d "{\"number\":\"$NB\",\"amount_cents\":1000000}"); check "sending an invoice needs the admin secret" "$r" "admin secret"
r=$(apost store_admin_send_invoice "{\"number\":\"$NB\",\"amount_cents\":1000000,\"note\":\"Second payment for the phone.\"}")
check "the owner sends an invoice for KSh 10,000" "$(jget "$r" order.invoice.amount_cents)" "1000000"; check "...due now" "$(jget "$r" order.due_now_cents)" "1000000"
check "...the order stays delivered" "$(jget "$r" order.status)" "delivered"
M=$(mail_last balance.buyer@example.com); check "the buyer gets the invoice" "$(jget "$M" subject)" "Invoice: NexaPOS order $NB (KSh 10,000 to pay)"
check "...what to pay now" "$(jget "$M" text)" "To pay now: KSh 10,000"; check_not "...not the balance" "$(jget "$M" text)$(jget "$M" html)" "24,000"; check_not "...nor the rest" "$(jget "$M" text)$(jget "$M" html)" "14,000"
check "...the HTML invoice" "$(jget "$M" html)" ">Pay with M-Pesa</a>"; check "...with the owner's note" "$(jget "$M" html)" "Second payment for the phone."
check "...titled for the balance" "$(jget "$M" html)" "Your invoice"
check "the buyer's order shows the invoice" "$(part_info $NB invoice.amount_cents)" "1000000"
check "...the prompt is offered" "$(part_info $NB can_prompt_mpesa)" "true"
check "...the update says so" "$(part_info $NB history)" "Invoice sent: KSh 10,000 to pay. Second payment for the phone."
check "...the buyer's balance is the invoice only" "$(part_info $NB balance_cents)" "1000000"; check_not "...not the balance" "$(cget store_my_orders)" "24,000"
r=$(cpost store_mpesa_prompt "{\"number\":\"$NB\",\"phone\":\"0722000999\"}"); check "the buyer asks for the M-Pesa prompt" "$(jget "$r" success)" "true"
check "...for the invoice (KSh 10,000)" "$(da_last body.Amount)" "10000"
CB1=$(da_last checkout); da_set "$CB1" paid
PN="{\"Body\":{\"stkCallback\":{\"MerchantRequestID\":\"m\",\"CheckoutRequestID\":\"$CB1\",\"ResultCode\":0,\"ResultDesc\":\"ok\",\"CallbackMetadata\":{\"Item\":[{\"Name\":\"Amount\",\"Value\":10000},{\"Name\":\"MpesaReceiptNumber\",\"Value\":\"TBL2INVO02\"}]}}}}"
curl -s -X POST "$LI?action=store_pay_notice&k=$NK" -H "Content-Type: application/json" -d "$PN" >/dev/null
check "the invoice is paid: KSh 25,000 paid in all" "$(sql "SELECT paid_cents FROM $DB.store_orders WHERE number='$NB'")" "2500000"
check "...the invoice is closed" "$(sql "SELECT IFNULL(invoice_cents,'none') FROM $DB.store_orders WHERE number='$NB'")" "none"
check "...still delivered" "$(status_of $NB)" "delivered"
check "...nothing due until the next invoice" "$(part_info $NB invoice.amount_cents)/$(part_info $NB can_prompt_mpesa)" "0/false"
M=$(jget "$(mail_last balance.buyer@example.com)" text); check "the buyer gets the receipt" "$M" "Payment 2: KSh 10,000 by M-Pesa (TBL2INVO02)"
check "...with the first payment" "$M" "Payment 1: KSh 15,000 by M-Pesa (TBL1PAID01)"; check "...a partial payment, invoice to follow" "$M" "Partial payment - an invoice for the balance will be sent to you."
check_not "...not what is left" "$M" "14,000"; MH=$(jget "$(mail_last balance.buyer@example.com)" html); check "...the HTML receipt says PART PAID" "$MH" "PART PAID"; check_not "...without the balance" "$MH" "Left to pay"
check "the update the buyer sees says what is paid, not what is left" "$(sql "SELECT note FROM $DB.store_order_events e JOIN $DB.store_orders o ON o.id = e.order_id WHERE o.number='$NB' ORDER BY e.id DESC LIMIT 1")" "Paid so far: KSh 25,000."
check_not "...no balance in it" "$(sql "SELECT note FROM $DB.store_order_events e JOIN $DB.store_orders o ON o.id = e.order_id WHERE o.number='$NB' ORDER BY e.id DESC LIMIT 1")" "14,000"
r=$(apost store_admin_send_invoice "{\"number\":\"$NB\",\"amount_cents\":1400000,\"notify\":false}"); check "the owner invoices the rest" "$(jget "$r" order.invoice.amount_cents)" "1400000"
r=$(apost store_admin_record_payment "{\"number\":\"$NB\",\"amount_cents\":1400100,\"method\":\"Cash\"}"); check "a payment of more than the balance: refused" "$r" "up to what is left (KSh 14,000)"
r=$(apost store_admin_record_payment "{\"number\":\"$NB\",\"amount_cents\":400000,\"method\":\"Gold\"}"); check "a payment with an unknown way of paying: refused" "$r" "Choose how they paid"
r=$(curl -s -X POST "$LI?action=store_admin_record_payment" -H "Content-Type: application/json" -d "{\"number\":\"$NB\",\"amount_cents\":400000,\"method\":\"Cash\"}"); check "recording a payment needs the admin secret" "$r" "admin secret"
r=$(apost store_admin_record_payment "{\"number\":\"$NB\",\"amount_cents\":400000,\"method\":\"Cash\",\"reference\":\"RCPT-7\"}")
check "the owner records KSh 4,000 cash" "$(jget "$r" order.paid_cents)" "2900000"; check "...taken off the open invoice" "$(jget "$r" order.invoice.amount_cents)" "1000000"
check "...recorded by the owner" "$(sql "SELECT CONCAT(method, '/', by_owner) FROM $DB.store_order_payments p JOIN $DB.store_orders o ON o.id = p.order_id WHERE o.number='$NB' ORDER BY p.id DESC LIMIT 1")" "Cash/1"
M=$(jget "$(mail_last balance.buyer@example.com)" text); check "...the buyer gets the receipt" "$M" "Payment 3: KSh 4,000 by Cash (RCPT-7)"; check "...pointing at the open invoice" "$M" "your invoice of KSh 10,000 is on your order"
r=$(apost store_admin_record_payment "{\"number\":\"$NB\",\"amount_cents\":400000,\"method\":\"Cash\",\"reference\":\"RCPT-7\"}"); check "the same reference twice: refused" "$r" "already recorded on this order"
r=$(apost store_admin_record_payment "{\"number\":\"$NB\",\"amount_cents\":1000000,\"method\":\"Bank transfer\",\"reference\":\"FT2612\"}")
check "the rest is recorded: fully paid" "$(jget "$r" order.balance_cents)" "0"; check "...no invoice left" "$(jget "$r" order.invoice.amount_cents)" "0"
check "...counted as fully paid now" "$(sql "SELECT paid_at IS NOT NULL FROM $DB.store_orders WHERE number='$NB'")" "1"
check "...still delivered" "$(status_of $NB)" "delivered"
M=$(jget "$(mail_last balance.buyer@example.com)" text); check "...the receipt says fully paid" "$M" "Fully paid - thank you."
check_not "...gone from the owner's balances" "$(aget store_admin_orders "status=balance")" "\"number\":\"$NB\""
r=$(apost store_admin_send_invoice "{\"number\":\"$NB\",\"amount_cents\":100000}"); check "no invoice once nothing is left" "$r" "Nothing is left to pay"
r=$(apost store_admin_record_payment "{\"number\":\"$NB\",\"amount_cents\":100000,\"method\":\"Cash\"}"); check "...nor a payment" "$r" "Nothing is left to pay"
r=$(apost store_admin_delete_recorded_sale "{\"number\":\"$NB\"}"); check "a sale paid through the shop (the prompt) cannot be deleted" "$r" "has a payment"
echo "--- on the way, and with no account yet"
r=$(apost store_admin_record_past_sale "{\"email\":\"balance.onway@example.com\",\"status\":\"shipped\",\"delivered_on\":\"$BDAY\",\"paid_cents\":900000,\"paid_method\":\"Cash\",\"items\":$BITEMS}"); NBW=$(jget "$r" order.number)
check "a sale on the way with a balance" "$(jget "$r" order.status)/$(jget "$r" order.balance_cents)" "shipped/3000000"
M=$(jget "$(mail_last balance.onway@example.com)" text); check "...the on-the-way email says partial payment, invoice soon" "$M" "Partial payment received. We will send you an invoice for the balance soon"; check_not "...not the balance" "$M" "30,000"
r=$(apost store_admin_update_order "{\"number\":\"$NBW\",\"status\":\"delivered\",\"note\":\"Delivered by rider.\"}"); check "marked delivered with the balance open" "$(jget "$r" order.status)" "delivered"
M=$(mail_last balance.onway@example.com); check "...the buyer gets the delivered (review) email" "$(jget "$M" subject)" "Your NexaPOS order $NBW was delivered"
check "...which says an invoice comes" "$(jget "$M" text)" "We will send you an invoice for the balance soon"; check_not "...not the balance" "$(jget "$M" text)" "30,000"
r=$(apost store_admin_record_past_sale "{\"delivered_on\":\"$BDAY\",\"invite\":false,\"paid_cents\":500000,\"paid_method\":\"Cash\",\"items\":$BITEMS}"); NBN=$(jget "$r" order.number)
r=$(apost store_admin_send_invoice "{\"number\":\"$NBN\",\"amount_cents\":100000}"); check "no invoice for a sale on no account" "$r" "on no account yet"
r=$(apost store_admin_delete_recorded_sale "{\"number\":\"$NBN\"}"); check "a sale recorded by mistake with only the owner's payment can be deleted" "$(jget "$r" success)" "true"
check "...its payment goes with it" "$(sql "SELECT COUNT(*) FROM $DB.store_order_payments p LEFT JOIN $DB.store_orders o ON o.id = p.order_id WHERE o.id IS NULL")" "0"
echo "--- (owner 2026-12-29) any stage when recording, with the owner's own words"
r=$(apost store_admin_record_past_sale "{\"status\":\"paid\",\"delivered_on\":\"$FUTURE\",\"items\":$BITEMS}"); check "a sale day still to come: refused" "$r" "the day it was sold"
r=$(apost store_admin_record_past_sale "{\"email\":\"stage.buyer@example.com\",\"status\":\"processing\",\"status_label\":\"Waiting for stock from Dubai\",\"delivered_on\":\"$BDAY\",\"paid_cents\":1000000,\"paid_method\":\"Cash\",\"items\":$BITEMS}"); NST=$(jget "$r" order.number)
check "a sale recorded in preparation" "$(jget "$r" order.status)" "processing"
check "...with the owner's own words" "$(jget "$r" order.status_words)" "Waiting for stock from Dubai"; check "...on its first update too" "$(jget "$r" order.history.0.status_words)" "Waiting for stock from Dubai"
check "...not called on the way" "$(jget "$r" order.history.0.note)" "Ordered outside the online shop; recorded by NexaPOS."
M=$(mail_last stage.buyer@example.com); check "...the buyer is emailed with those words" "$(jget "$M" subject)" "Your NexaPOS order $NST: Waiting for stock from Dubai"
check "...the status and day in the email" "$(jget "$M" text)" "Status: Waiting for stock from Dubai"; check "...and partial payment" "$(jget "$M" text)" "Partial payment received."; check_not "...not the balance" "$(jget "$M" text)" "29,000"
r=$(apost store_admin_update_order "{\"number\":\"$NST\",\"status\":\"shipped\",\"notify\":false}"); check "moved on later like any order (the own words go)" "$(jget "$r" order.status)/$(jget "$r" order.status_words)" "shipped/On the way"
r=$(apost store_admin_record_past_sale "{\"status\":\"paid\",\"delivered_on\":\"$BDAY\",\"invite\":false,\"items\":$BITEMS}"); check "a sale recorded as paid (not prepared yet)" "$(jget "$r" order.status)/$(jget "$r" order.status_words)" "paid/Paid"
r=$(apost store_admin_record_past_sale "{\"status\":\"cancelled\",\"delivered_on\":\"$BDAY\",\"items\":$BITEMS}"); check "a cancelled sale cannot be recorded" "$r" "Choose where the order is now"
echo "--- the columns are added on the live server"
sql "ALTER TABLE $DB.store_orders DROP COLUMN by_invoice, DROP COLUMN invoice_cents; ALTER TABLE $DB.store_order_payments DROP COLUMN by_owner"
rm -f "$("$PHP" -r 'echo sys_get_temp_dir();')"/nexapos_license_store_tables_v18_*
aget store_admin_overview >/dev/null
check "the columns come back" "$(sql "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '$DB' AND ((table_name = 'store_orders' AND column_name IN ('by_invoice', 'invoice_cents')) OR (table_name = 'store_order_payments' AND column_name = 'by_owner'))")" "3"
check "...orders from before are not invoiced ones" "$(sql "SELECT COUNT(*) FROM $DB.store_orders WHERE by_invoice <> 0 OR invoice_cents IS NOT NULL")" "0"
TOKEN=$OLD_TOKEN

echo
echo "Shop tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
