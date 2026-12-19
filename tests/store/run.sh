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
FP_PORT=8991; LI_PORT=8992; OFF_PORT=8993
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
  kill_port $FP_PORT; kill_port $LI_PORT; kill_port $OFF_PORT
  sql "DROP DATABASE IF EXISTS $DB;"
  rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_paystack_state_$FP_PORT.json 2>/dev/null
}
trap cleanup EXIT
for p in $FP_PORT $LI_PORT $OFF_PORT; do kill_port $p; done
rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_paystack_state_$FP_PORT.json 2>/dev/null
sleep 1
FAKE_PAYSTACK_HTTPS=1 "$PHP" -S 127.0.0.1:$FP_PORT "$FAKE" >/tmp/store_fp.log 2>&1 &
start_license() { local port=$1; shift
  env DB_NAME="$DB" LICENSE_ADMIN_SECRET="$SECRET" PAYSTACK_BASE_URL="$FP" BREVO_API_KEY=fake-brevo-key MAIL_FROM=noreply@nexapos.test BREVO_BASE_URL="$FP" NOTIFY_EMAIL=owner@nexapos.test "$@" \
    "$PHP" -S 127.0.0.1:$port -t "$LIC/public" >/tmp/store_li_$port.log 2>&1 &
}
start_license $LI_PORT PAYSTACK_SECRET_KEY=$KEY PURCHASE_VERIFY_EVERY_SECONDS=0
start_license $OFF_PORT
sleep 3
get health >/dev/null; sleep 1

PNG=$("$PHP" -r 'echo base64_encode(base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAFklEQVR4nGP8z8DAwMDAxMDAwMAAAA0IAQH3pXFYAAAAAElFTkSuQmCC"));')

echo "=== the shop is empty, the owner's actions need the secret ==="
r=$(get store_products); check "an empty shop" "$r" '"products":[]'
check "paystack on" "$(jget "$r" paystack)" "true"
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
r=$(apost store_admin_save_product '{"name":"A","price_cents":100,"images":[1,2,3,4,5,6,7,8,9]}'); check "9 photos: refused" "$r" "At most 8"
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
WRONG=$(printf "%04d" $(( (10#$C + 1) % 10000 )))
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\",\"code\":\"$WRONG\"}"); check "a wrong code: refused" "$r" "not right"
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"other-browser-$TS-xyz\"}"); check "another browser without a code: code needed" "$r" "email_code_required"
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\",\"code\":\"$C\"}"); check "the right code signs in" "$(jget "$r" success)" "true"
TOKEN=$(jget "$r" token); check "a 64-character token" "${#TOKEN}" "64"
check "no token stored in plain text" "$(sql "SELECT COUNT(*) FROM $DB.store_sessions WHERE token_hash='$TOKEN'")" "0"
r=$(post store_sign_in "{\"email\":\"buyer@example.com\",\"browser_id\":\"$BROWSER\"}"); check "the same browser the same day: no new code needed" "$(jget "$r" success)" "true"
r=$(curl -s "$LI?action=store_me"); check "no token: sign in again" "$r" '"signed_out":true'
r=$(curl -s "$LI?action=store_me" -H "Authorization: Bearer $(printf 'a%.0s' {1..64})"); check "a made-up token: sign in again" "$r" '"signed_out":true'
r=$(cget store_me); check "me" "$(jget "$r" customer.email)" "buyer@example.com"
r=$(cpost store_update_me '{"name":"Wanjiru Kamau","phone":"0712 345 678","address":"Moi Avenue 12","town":"Kisii"}'); check "details saved, phone tidied" "$(jget "$r" customer.phone)" "0712345678"
r=$(cpost store_update_me '{"phone":"12345"}'); check "a bad phone: refused" "$r" "valid phone"

echo "=== an order request ==="
DEL='"delivery":{"name":"Wanjiru Kamau","phone":"+254712345678","address":"Moi Avenue 12","town":"Kisii","notes":"Call first"}'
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
check "the customer gets a receipt" "$(jget "$(mail_last buyer@example.com)" subject)" "Payment received"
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
r=$(cpost store_save_review "{\"product_id\":$P1,\"rating\":5,\"body\":\"Prints well, fast\"}"); check "changing it keeps one review" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews")" "1"
r=$(get store_product "id=$P1"); check "the product shows the rating" "$(jget "$r" product.rating)" "5"
check "...the review, with the first name only" "$(jget "$r" product.review_list.0.name)" "Wanjiru"
check_not "...never the email" "$r" "buyer@example.com"
r=$(cpost store_save_review "{\"product_id\":$P2,\"rating\":5}"); check "the scanner was not delivered: no review" "$r" "once it has been delivered"
RID=$(sql "SELECT id FROM $DB.store_reviews LIMIT 1")
r=$(apost store_admin_review "{\"id\":$RID,\"do\":\"hide\"}"); r=$(get store_product "id=$P1"); check "a hidden review is not shown" "$(jget "$r" product.reviews)" "0"
r=$(aget store_admin_reviews); check "the owner still sees it" "$r" '"status":"hidden"'
r=$(apost store_admin_review "{\"id\":$RID,\"do\":\"delete\"}"); check "deleted" "$(sql "SELECT COUNT(*) FROM $DB.store_reviews")" "0"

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

echo "=== deleting a product; photos; signing out ==="
r=$(apost store_admin_delete_product "{\"id\":$P1}"); check "deleted" "$(jget "$r" success)" "true"
check_not "gone from the shop" "$(get store_products)" "Receipt printer"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=store_image&id=$IMG1"); check "its photos are gone" "$code" "404"
r=$(cget store_my_orders); check "old orders keep the item's name" "$r" "Receipt printer 58mm"
r=$(apost store_admin_save_product "{\"id\":$P1,\"name\":\"Back\",\"price_cents\":100}"); check "a deleted product cannot be edited" "$r" "was deleted"
r=$(apost store_admin_save_product "{\"id\":$P2,\"name\":\"Barcode scanner\",\"description\":\"USB\",\"price_cents\":250050,\"images\":[]}"); check "saving with no photos" "$(jget "$r" success)" "true"
r=$(cpost store_sign_out '{}'); check "signed out" "$(jget "$r" success)" "true"
r=$(cget store_me); check "the token no longer works" "$r" '"signed_out":true'

echo
echo "Shop tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
