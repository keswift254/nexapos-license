#!/bin/bash
# Run:  bash tests/purchases/run.sh      (needs the local XAMPP MySQL + PHP, see MYSQL/PHP below)
# End-to-end test of the license server's "buy a license" flow (Purchases.php) and of
# moving a license to a new device (Recovery.php) against:
#   * a THROWAWAY local MySQL database (never production),
#   * a FAKE Paystack + FAKE email service (fake_paystack.php - nothing here contacts the real ones),
#   * local PHP servers on spare ports.
MYSQL=/c/xampp/mysql/bin/mysql.exe
PHP=/c/xampp/php/php.exe
HERE="$(cd "$(dirname "$0")" && pwd)"
LIC="$(cd "$HERE/../.." && (pwd -W 2>/dev/null || pwd))"   # the repo root, as a path PHP understands
SCR="$(cd "$HERE" && (pwd -W 2>/dev/null || pwd))"
SECRET=scratch-admin-secret-not-real
KEY=sk_test_fake_key
TS=$(date +%s)
DB="nexapos_purch_$TS"
FP_PORT=8981; LI_PORT=8982; OFF_PORT=8983; SLOW_PORT=8984; NOTEST_PORT=8985; OLD_PORT=8986
FP="http://127.0.0.1:$FP_PORT"
LI="http://127.0.0.1:$LI_PORT/index.php"
OFF="http://127.0.0.1:$OFF_PORT/index.php"
SLOW="http://127.0.0.1:$SLOW_PORT/index.php"
PASS=0; FAIL=0
curl() { command curl -m 60 "$@"; }   # nothing in this script may hang forever

check() { # desc got expected-substring
  if [[ "$2" == *"$3"* ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   want: $3"; echo "   got:  $2"; fi
}
check_not() { # desc got forbidden-substring
  if [[ "$2" != *"$3"* ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   must NOT contain: $3"; echo "   got:  $2"; fi
}
kill_port() { local pid; pid=$(netstat -ano | grep ":$1 " | grep LISTENING | awk '{print $5}' | head -1); [ -n "$pid" ] && taskkill //F //PID "$pid" >/dev/null 2>&1; }
jget() { "$PHP" -r '$v=json_decode($argv[1],true); foreach(explode(".",$argv[2]) as $k){ if(!is_array($v)||!array_key_exists($k,$v)){echo ""; exit;} $v=$v[$k]; } echo is_bool($v)?($v?"true":"false"):(is_array($v)?json_encode($v):$v);' "$1" "$2"; }
sql() { "$MYSQL" -u root -N -e "$1" 2>/dev/null; }
# Every request here comes from 127.0.0.1, and the server counts the connection's own address (never a header the caller
# writes - see callerIp). So each section starts its address counters fresh: the attempts earlier sections made are moved
# to another address, as if somebody else had made them.
retire_attempts() { for db in "$DB" "${DB}_old"; do sql "UPDATE $db.license_purchases SET ip_address='10.9.9.9' WHERE ip_address='127.0.0.1'; UPDATE $db.license_restore_codes SET ip_address='10.9.9.9' WHERE ip_address='127.0.0.1';" 2>/dev/null; sql "UPDATE $db.license_trials SET ip_address='10.9.9.9' WHERE ip_address='127.0.0.1';" 2>/dev/null; done; }
section() { retire_attempts; echo "=== $1 ==="; }
post() { curl -s -X POST "$LI?action=$1" -H "Content-Type: application/json" -d "$2"; }
fake() { curl -s -X POST "$FP/_test/$1" -H "Content-Type: application/json" -d "$2" >/dev/null; }
hmac() { "$PHP" -r 'echo hash_hmac("sha512", $argv[1], $argv[2]);' "$1" "$2"; }
mail_last() { curl -s -G "$FP/_test/mail" --data-urlencode "to=$1"; }
mail_count() { jget "$(curl -s -G "$FP/_test/mail_count" --data-urlencode "to=$1")" count; }

cleanup() {
  rm -f "$LIC/config/require_email_code.flag"
  kill_port $FP_PORT; kill_port $LI_PORT; kill_port $OFF_PORT; kill_port $SLOW_PORT; kill_port $NOTEST_PORT; kill_port $OLD_PORT
  sql "DROP DATABASE IF EXISTS $DB;"
  sql "DROP DATABASE IF EXISTS ${DB}_old;"
  rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_paystack_state_*.json 2>/dev/null
}
trap cleanup EXIT
for p in $FP_PORT $LI_PORT $OFF_PORT $SLOW_PORT $NOTEST_PORT $OLD_PORT; do kill_port $p; done
sleep 1

# The fake Paystack
"$PHP" -S 127.0.0.1:$FP_PORT "$SCR/fake_paystack.php" >/tmp/fp.log 2>&1 &
# The license server WITH payments enabled (verify throttle off so tests need not wait)
# The plans live in the database and start from this set (config/license.php normally supplies the
# real shipped one - "the shipped starting plans" below checks that on a database of its own).
SEED='[{"id":"m3","label":"3 months","months":3,"amount_kes":1500},{"id":"m6","label":"6 months","months":6,"amount_kes":3000},{"id":"m12","label":"1 year","months":12,"amount_kes":4800},{"id":"life","label":"Lifetime","lifetime":true,"amount_kes":7000},{"id":"test","label":"Test plan","days":1,"amount_kes":5,"test":true}]'
start_license() { # port extra-env...
  local port=$1; shift
  env DB_NAME="$DB" LICENSE_PLANS_SEED="$SEED" LICENSE_ADMIN_SECRET="$SECRET" PAYSTACK_BASE_URL="$FP" LICENSE_PUBLIC_BASE_URL="http://127.0.0.1:$LI_PORT/index.php" "$@" \
    "$PHP" -S 127.0.0.1:$port -t "$LIC/public" >/tmp/li_$port.log 2>&1 &
}
start_license $LI_PORT PAYSTACK_SECRET_KEY=$KEY PAYSTACK_SUBACCOUNT=ACCT_fake123 PURCHASE_VERIFY_EVERY_SECONDS=0 BREVO_API_KEY=fake-brevo-key MAIL_FROM=noreply@nexapos.test BREVO_BASE_URL="$FP"
# ... one WITHOUT a Paystack key (payments not configured yet)
start_license $OFF_PORT
# ... and one with a long verify throttle
start_license $SLOW_PORT PAYSTACK_SECRET_KEY=$KEY PURCHASE_VERIFY_EVERY_SECONDS=30
sleep 3

section "plans"
r=$(curl -s "$LI?action=plans")
check "plans: succeeds" "$r" '"success":true'
check "plans: payments enabled" "$(jget "$r" purchasing_enabled)" "true"
check "plans: KES" "$(jget "$r" currency)" "KES"
check "plans: 3 months 1500" "$r" '{"id":"m3","label":"3 months","months":3,"amount_kes":1500}'
check "plans: 6 months 3000" "$r" '{"id":"m6","label":"6 months","months":6,"amount_kes":3000}'
check "plans: 1 year 4800" "$r" '{"id":"m12","label":"1 year","months":12,"amount_kes":4800}'
check_not "plans: never mentions a trial" "$r" "trial"
r=$(curl -s "$OFF?action=plans")
check "plans: with no Paystack key, payments are reported as not available" "$(jget "$r" purchasing_enabled)" "false"
check "plans: ... but the plans are still listed" "$r" '"amount_kes":3000'
r=$(curl -s -X POST "$OFF?action=checkout_start" -H "Content-Type: application/json" -d '{"device_id":"dev-off","plan_id":"m3","email":"a@b.co"}')
check "start with no Paystack key -> 503 with a clear message" "$r" "not available yet"

section "maintenance switch (moving the database)"
FLAG="$LIC/config/maintenance.flag"
echo test > "$FLAG"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=plans")
check "while config/maintenance.flag exists every request answers 503" "$code" "503"
r=$(curl -s -X POST "$LI?action=checkout_start" -H "Content-Type: application/json" -d '{"device_id":"dev-maint","plan_id":"m3","email":"m@m.co"}')
check "a write during maintenance is refused with a clear message" "$r" "being upgraded"
n=$("$MYSQL" -uroot -N -e "SELECT COUNT(*) FROM $DB.license_purchases WHERE device_id='dev-maint'")
check "nothing was recorded during maintenance" "$n" "0"
rm -f "$FLAG"
code=$(curl -s -o /dev/null -w "%{http_code}" "$LI?action=plans")
check "removing the file restores service at once" "$code" "200"

section "start: validation"
r=$(post checkout_start '{"plan_id":"m3","email":"a@b.co"}');                          check "no device -> rejected" "$r" "device_id is required"
r=$(post checkout_start '{"device_id":"d1","plan_id":"nope","email":"a@b.co"}');       check "unknown plan -> rejected" "$r" "Choose one of the listed plans"
r=$(post checkout_start '{"device_id":"d1","plan_id":"m3","email":"not-an-email"}');   check "bad email -> rejected" "$r" "valid email"
r=$(post checkout_start '{"device_id":"d1","plan_id":"m3"}');                          check "no email -> rejected" "$r" "valid email"
r=$(post checkout_start '{"device_id":"bad id with spaces","plan_id":"m3","email":"a@b.co"}'); check "device id with spaces -> rejected" "$r" "device_id is required"

section "start: the real thing (6 months, KSh 3,000)"
DEV="dev-buyer-$TS"
# the app tries to sneak in its own price - it must be ignored
r=$(post checkout_start "{\"device_id\":\"$DEV\",\"plan_id\":\"m6\",\"email\":\"Buyer@Example.com\",\"amount_kes\":1,\"months\":99,\"amount\":100}")
check "start: success" "$r" '"success":true'
REF=$(jget "$r" reference); URL=$(jget "$r" authorization_url)
check "start: a reference is returned" "$REF" "nxl-"
check "start: the checkout URL is returned" "$URL" "http://127.0.0.1:$FP_PORT/pay/$REF"
check "start: plan echoed back with the SERVER's price" "$(jget "$r" plan.amount_kes)" "3000"
check_not "start: the response never carries a secret key" "$r" "$KEY"
p=$(curl -s "$FP/_test/payload?reference=$REF")
check "Paystack was asked for 3000 KSh = 300000 cents (not the app's 1)" "$(jget "$p" amount)" "300000"
check "Paystack was asked in KES" "$(jget "$p" currency)" "KES"
check "Paystack was told the buyer's email (lower-cased)" "$(jget "$p" email)" "buyer@example.com"
check "Paystack was given the settlement subaccount" "$(jget "$p" subaccount)" "ACCT_fake123"
check "Paystack was told where to send the browser afterwards" "$(jget "$p" callback_url)" "?action=payment_done"
check "Paystack metadata names the device" "$(jget "$p" metadata.device_id)" "$DEV"
check "DB row: pending, 300000 cents, 6 months" "$(sql "SELECT CONCAT(status,'|',amount_minor,'|',months,'|',currency) FROM $DB.license_purchases WHERE reference='$REF';")" "pending|300000|6|KES"
r2=$(post checkout_start "{\"device_id\":\"$DEV\",\"plan_id\":\"m6\",\"email\":\"buyer@example.com\"}")
check "a second tap on the same plan reuses the open checkout (no second charge attempt)" "$(jget "$r2" reference)" "$REF"
check "... and stored just one row" "$(sql "SELECT COUNT(*) FROM $DB.license_purchases WHERE device_id='$DEV';")" "1"

section "status before paying / wrong owner"
r=$(post checkout_status "{\"reference\":\"$REF\",\"device_id\":\"$DEV\"}")
check "status: pending while unpaid (Paystack says abandoned)" "$(jget "$r" status)" "pending"
check_not "status: no license code while unpaid" "$r" '"code"'
r=$(post checkout_status "{\"reference\":\"$REF\",\"device_id\":\"someone-else\"}")
check "status: another device cannot see this payment" "$r" "Unknown payment"
r=$(post checkout_status '{"reference":"nxl-doesnotexist","device_id":"x"}')
check "status: unknown reference -> the same answer" "$r" "Unknown payment"
r=$(post checkout_status '{"device_id":"x"}');  check "status: reference required" "$r" "required"

section "paying: license issued, bound, timed"
fake set "{\"reference\":\"$REF\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REF\",\"device_id\":\"$DEV\"}")
check "status: issued after Paystack confirms" "$(jget "$r" status)" "issued"
CODE=$(jget "$r" code)
check "status: a 10-character license code" "${#CODE}" "10"
check "DB: purchase is issued with that code" "$(sql "SELECT CONCAT(status,'|',license_code) FROM $DB.license_purchases WHERE reference='$REF';")" "issued|$CODE"
check "DB: license bound to the paying device, not revoked" "$(sql "SELECT CONCAT(device_id,'|',revoked) FROM $DB.license_keys WHERE code='$CODE';")" "$DEV|0"
days=$(sql "SELECT TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), valid_until) FROM $DB.license_keys WHERE code='$CODE';")
if [ "$days" -ge 180 ] && [ "$days" -le 184 ]; then check "DB: valid for ~6 months ($days days)" ok ok; else check "DB: valid for ~6 months" "$days days" "180-184 days"; fi
check "DB: valid_until is a real calendar 6 months" "$(sql "SELECT valid_until = DATE_ADD(activated_at, INTERVAL 6 MONTH) FROM $DB.license_keys WHERE code='$CODE';")" "1"
r=$(post checkout_status "{\"reference\":\"$REF\",\"device_id\":\"$DEV\"}")
check "status again: the SAME code (idempotent)" "$(jget "$r" code)" "$CODE"
check "DB: still exactly one license for the device" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$DEV';")" "1"

section "the paying device activates with it (existing activate path)"
act=$(post activate "{\"code\":\"$CODE\",\"device_id\":\"$DEV\"}")
check "activate: success" "$act" '"success":true'
TOKEN=$(jget "$act" activation_token)
check "activate: a token is issued" "${#TOKEN}" "64"
check "activate: valid_until matches the license" "$(jget "$act" valid_until)" "$(sql "SELECT valid_until FROM $DB.license_keys WHERE code='$CODE';")"
v=$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TOKEN")
check "verify: the token is valid" "$(jget "$v" valid)" "true"
act2=$(post activate "{\"code\":\"$CODE\",\"device_id\":\"another-device\"}")
check "activate: the code does not work on another device" "$act2" "belongs to another device"

section "the customer's receipt (ours, nicer than Paystack's, with no address of ours in it)"
M=$(mail_last buyer@example.com); H=$(jget "$M" html); T=$(jget "$M" text)
check "receipt: sent to the customer when the payment is confirmed" "$(jget "$M" subject)" "Payment received"
check "receipt: the subject has the amount" "$(jget "$M" subject)" "KSh 3,000"
check "receipt: shows the amount" "$H" "KSh 3,000"
check "receipt: names the plan" "$H" "6 months"
check "receipt: shows the reference" "$H" "$REF"
check "receipt: shows the time in Nairobi" "$H" "EAT"
check "receipt: says what happens next" "$H" "nothing to type"
check "receipt: the wording asked for, in the HTML" "$H" "Reply directly to this email, or tap the WhatsApp button below to start a chat with us."
check "receipt: a WhatsApp button" "$H" 'href="https://wa.me/message/M5SGWZ664XJ4C1"'
check "receipt: ...labelled" "$H" "Chat on WhatsApp"
check "receipt: the plain-text version says the same" "$T" "If you have any issue with your payment, reply directly to this email or message us on WhatsApp"
check_not "receipt: none of the vendor's email addresses appear (HTML)" "$H" "condojuniur"
check_not "receipt: no gmail address (HTML)" "$H" "gmail"
check_not "receipt: no email address at all (HTML)" "$H" "@"
check_not "receipt: no email address at all (text)" "$T" "@"
check "receipt: replies go to the support inbox, though it is not printed" "$(jget "$M" replyTo)" "condojuniur@outlook.com"
check "receipt: exactly one was sent" "$(mail_count buyer@example.com)" "1"
post checkout_status "{\"reference\":\"$REF\",\"device_id\":\"$DEV\"}" >/dev/null
post checkout_status "{\"reference\":\"$REF\",\"device_id\":\"$DEV\"}" >/dev/null
check "receipt: asking again after it is paid does not send another" "$(mail_count buyer@example.com)" "1"

section "wrong amount / wrong currency / failed"
r=$(post checkout_start "{\"device_id\":\"dev-mm-$TS\",\"plan_id\":\"m3\",\"email\":\"m@m.co\"}"); REF2=$(jget "$r" reference)
fake set "{\"reference\":\"$REF2\",\"status\":\"success\",\"amount\":100}"
r=$(post checkout_status "{\"reference\":\"$REF2\",\"device_id\":\"dev-mm-$TS\"}")
check "amount mismatch: refused" "$(jget "$r" status)" "failed"
check "amount mismatch: tells the customer to contact us with the reference" "$r" "$REF2"
check "amount mismatch: nothing issued" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='dev-mm-$TS';")" "0"
check "amount mismatch: recorded" "$(sql "SELECT CONCAT(status,'|',paystack_status) FROM $DB.license_purchases WHERE reference='$REF2';")" "failed|amount_mismatch"
r=$(post checkout_start "{\"device_id\":\"dev-cur-$TS\",\"plan_id\":\"m3\",\"email\":\"c@c.co\"}"); REF3=$(jget "$r" reference)
fake set "{\"reference\":\"$REF3\",\"status\":\"success\",\"currency\":\"USD\"}"
r=$(post checkout_status "{\"reference\":\"$REF3\",\"device_id\":\"dev-cur-$TS\"}")
check "currency mismatch: refused" "$(jget "$r" status)" "failed"
check "currency mismatch: nothing issued" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='dev-cur-$TS';")" "0"
r=$(post checkout_start "{\"device_id\":\"dev-fail-$TS\",\"plan_id\":\"m12\",\"email\":\"f@f.co\"}"); REF4=$(jget "$r" reference)
fake set "{\"reference\":\"$REF4\",\"status\":\"failed\"}"
r=$(post checkout_status "{\"reference\":\"$REF4\",\"device_id\":\"dev-fail-$TS\"}")
check "failed payment: reported as failed" "$(jget "$r" status)" "failed"
check "failed payment: the customer is told they were not charged for a license" "$r" "did not go through"
check "failed payment: nothing issued" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='dev-fail-$TS';")" "0"
fake set "{\"reference\":\"$REF4\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REF4\",\"device_id\":\"dev-fail-$TS\"}")
check "a failed purchase stays failed even if Paystack later says success (start a new one)" "$(jget "$r" status)" "failed"

section "Paystack having a bad moment is not a failed payment"
r=$(post checkout_start "{\"device_id\":\"dev-glitch-$TS\",\"plan_id\":\"m3\",\"email\":\"g@g.co\"}"); REF5=$(jget "$r" reference)
fake set "{\"reference\":\"$REF5\",\"status\":\"success\"}"
fake mode '{"verify_500":true}'
r=$(post checkout_status "{\"reference\":\"$REF5\",\"device_id\":\"dev-glitch-$TS\"}")
check "verify outage -> still pending, not failed" "$(jget "$r" status)" "pending"
check "verify outage -> row untouched" "$(sql "SELECT status FROM $DB.license_purchases WHERE reference='$REF5';")" "pending"
fake mode '{"verify_500":false}'
r=$(post checkout_status "{\"reference\":\"$REF5\",\"device_id\":\"dev-glitch-$TS\"}")
check "after the outage the payment is honoured" "$(jget "$r" status)" "issued"

section "Paystack refusing to start a payment"
fake mode '{"fail_initialize":true}'
r=$(post checkout_start "{\"device_id\":\"dev-init-$TS\",\"plan_id\":\"m3\",\"email\":\"i@i.co\"}")
check "initialize refused -> a clear 502-style message" "$r" "could not be started"
check_not "initialize refused -> Paystack's internal message is not leaked" "$r" "Currency not supported"
check "initialize refused -> the row is failed, not left pending" "$(sql "SELECT status FROM $DB.license_purchases WHERE device_id='dev-init-$TS';")" "failed"
r=$(post checkout_start "{\"device_id\":\"dev-init-$TS\",\"plan_id\":\"m3\",\"email\":\"i@i.co\"}")
check "...and the next try works" "$(jget "$r" success)" "true"

section "webhook"
r=$(post checkout_start "{\"device_id\":\"dev-hook-$TS\",\"plan_id\":\"m3\",\"email\":\"h@h.co\"}"); REF6=$(jget "$r" reference)
BODY="{\"event\":\"charge.success\",\"data\":{\"reference\":\"$REF6\",\"status\":\"success\",\"amount\":150000,\"currency\":\"KES\"}}"
code=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=paystack_webhook" -H "Content-Type: application/json" -H "x-paystack-signature: deadbeef" --data-binary "$BODY")
check "webhook: a bad signature is refused (401)" "$code" "401"
code=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=paystack_webhook" -H "Content-Type: application/json" --data-binary "$BODY")
check "webhook: no signature is refused (401)" "$code" "401"
check "webhook: an unsigned call changed nothing" "$(sql "SELECT status FROM $DB.license_purchases WHERE reference='$REF6';")" "pending"
SIG=$(hmac "$BODY" "$KEY")
code=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=paystack_webhook" -H "Content-Type: application/json" -H "x-paystack-signature: $SIG" --data-binary "$BODY")
check "webhook: a genuinely signed charge.success is accepted (200)" "$code" "200"
check "webhook: marks the purchase paid" "$(sql "SELECT status FROM $DB.license_purchases WHERE reference='$REF6';")" "paid"
check "webhook: does NOT issue a license (the period starts when the customer gets it)" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='dev-hook-$TS';")" "0"
r=$(post checkout_status "{\"reference\":\"$REF6\",\"device_id\":\"dev-hook-$TS\"}")
check "webhook: the device then collects its license" "$(jget "$r" status)" "issued"
BODY2="{\"event\":\"charge.success\",\"data\":{\"reference\":\"nxl-unknown\",\"status\":\"success\",\"amount\":1,\"currency\":\"KES\"}}"
code=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=paystack_webhook" -H "x-paystack-signature: $(hmac "$BODY2" "$KEY")" --data-binary "$BODY2")
check "webhook: an unknown reference is acknowledged (200) and ignored" "$code" "200"
BODY3="{\"event\":\"transfer.success\",\"data\":{}}"
code=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=paystack_webhook" -H "x-paystack-signature: $(hmac "$BODY3" "$KEY")" --data-binary "$BODY3")
check "webhook: other event types are acknowledged (200)" "$code" "200"
r=$(post checkout_start "{\"device_id\":\"dev-hook2-$TS\",\"plan_id\":\"m3\",\"email\":\"h2@h.co\"}"); REF7=$(jget "$r" reference)
BODY4="{\"event\":\"charge.success\",\"data\":{\"reference\":\"$REF7\",\"status\":\"success\",\"amount\":100,\"currency\":\"KES\"}}"
curl -s -o /dev/null -X POST "$LI?action=paystack_webhook" -H "x-paystack-signature: $(hmac "$BODY4" "$KEY")" --data-binary "$BODY4"
check "webhook: a signed call with the wrong amount does not mark it paid" "$(sql "SELECT status FROM $DB.license_purchases WHERE reference='$REF7';")" "failed"

section "renewing early loses nothing (stacks on the running license)"
r=$(post checkout_start "{\"device_id\":\"$DEV\",\"plan_id\":\"m3\",\"email\":\"buyer@example.com\"}"); REF8=$(jget "$r" reference)
fake set "{\"reference\":\"$REF8\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REF8\",\"device_id\":\"$DEV\"}")
CODE2=$(jget "$r" code)
check "renewal: a second license is issued" "${#CODE2}" "10"
check "renewal: it starts when the first one ends (first valid_until + 3 months)" "$(sql "SELECT b.valid_until = DATE_ADD(a.valid_until, INTERVAL 3 MONTH) FROM $DB.license_keys a, $DB.license_keys b WHERE a.code='$CODE' AND b.code='$CODE2';")" "1"
act=$(post activate "{\"code\":\"$CODE2\",\"device_id\":\"$DEV\"}")
check "renewal: activates on the same device" "$act" '"success":true'

section "two polls racing after a payment create ONE license"
DEVR="dev-race-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVR\",\"plan_id\":\"m3\",\"email\":\"r@r.co\"}"); REFR=$(jget "$r" reference)
fake set "{\"reference\":\"$REFR\",\"status\":\"success\"}"
pids=()
for i in 1 2 3 4 5 6; do post checkout_status "{\"reference\":\"$REFR\",\"device_id\":\"$DEVR\"}" > "/tmp/race_$i.json" & pids+=($!); done
for pid in "${pids[@]}"; do wait "$pid"; done   # NOT a bare wait: that would also wait for the servers
check "race: exactly one license row for the device" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$DEVR';")" "1"
codes=$(for i in 1 2 3 4 5 6; do jget "$(cat /tmp/race_$i.json)" code; done | sort -u | wc -l | tr -d ' ')
check "race: every poll got the same code" "$codes" "1"
rm -f /tmp/race_*.json

section "rate limits"
DEVL="dev-limit-$TS"
for i in 1 2 3 4 5 6; do post checkout_start "{\"device_id\":\"$DEVL\",\"plan_id\":\"m3\",\"email\":\"limit$i@l.co\"}" >/dev/null; done
r=$(post checkout_start "{\"device_id\":\"$DEVL\",\"plan_id\":\"m3\",\"email\":\"limit7@l.co\"}")
check "the 7th checkout in an hour from one device is refused" "$r" "Too many payment attempts"

section "the per-address limit"
for i in $(seq 1 12); do post checkout_start "{\"device_id\":\"dev-ip-$i-$TS\",\"plan_id\":\"m3\",\"email\":\"ip$i@i.co\"}" >/dev/null; done
r=$(post checkout_start "{\"device_id\":\"dev-ip-13-$TS\",\"plan_id\":\"m3\",\"email\":\"ip13@i.co\"}")
check "the 13th checkout in an hour from one address (different devices) is refused" "$r" "from this connection"
r=$(curl -s -X POST "$LI?action=checkout_start" -H "Content-Type: application/json" -H "CF-Connecting-IP: 203.0.113.77" -H "X-Forwarded-For: 203.0.113.78" -d "{\"device_id\":\"dev-ip-forged-$TS\",\"plan_id\":\"m3\",\"email\":\"ipf@i.co\"}")
check "...and a made-up CF-Connecting-IP / X-Forwarded-For header does not get round it" "$r" "from this connection"
retire_attempts
r=$(post checkout_start "{\"device_id\":\"dev-ip-14-$TS\",\"plan_id\":\"m3\",\"email\":\"ip14@i.co\"}")
check "...while attempts from another address do not count against this one" "$(jget "$r" success)" "true"

section "Paystack is not hammered by polling"
r=$(curl -s -X POST "$SLOW?action=checkout_start" -H "Content-Type: application/json" -d '{"device_id":"dev-slow","plan_id":"m3","email":"s@s.co"}'); REFS=$(jget "$r" reference)
before=$(curl -s "$FP/_test/verify_calls" | "$PHP" -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["verify_calls"];')
for i in 1 2 3 4 5; do curl -s -X POST "$SLOW?action=checkout_status" -H "Content-Type: application/json" -d "{\"reference\":\"$REFS\",\"device_id\":\"dev-slow\"}" >/dev/null; done
after=$(curl -s "$FP/_test/verify_calls" | "$PHP" -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["verify_calls"];')
check "five quick polls asked Paystack once" "$((after-before))" "1"

section "vendor view + the page Paystack sends the browser to"
r=$(curl -s "$LI?action=list_purchases")
check "list_purchases: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(curl -s "$LI?action=list_purchases" -H "X-Admin-Secret: $SECRET")
check "list_purchases: shows purchases with amounts in shillings" "$r" '"amount_kes":3000'
check_not "list_purchases: no raw cents field" "$r" "amount_minor"
page=$(curl -s "$LI?action=payment_done&reference=x")
check "payment_done: a human page" "$page" "Returning to NexaPOS"
check_not "payment_done: does not claim the payment succeeded" "$page" "Payment successful"

# ======================================================================================
# The temporary KSh 5 test plan: a one-day plan (`days`, not `months`) marked `test`,
# for trying the whole payment flow with real money. Hidden by TEST_PLAN_ENABLED=0.
# ======================================================================================
section "the KSh 5 test plan"
r=$(curl -s "$LI?action=plans&v=2")
check "test plan (v=2, an app that understands it): listed, marked as a test, one day, KSh 5" "$r" '{"id":"test","label":"Test plan","months":0,"days":1,"lifetime":false,"amount_kes":5,"test":true}'
check "test plan (v=2): the real plans are not marked as tests" "$r" '"amount_kes":1500,"test":false}'
check "test plan (v=2): a real plan carries days 0" "$r" '{"id":"m3","label":"3 months","months":3,"days":0,"lifetime":false,"amount_kes":1500,"test":false}'
r=$(curl -s "$LI?action=plans")
check "test plan (an app that predates it): shown, so it is visible on the screen it has today" "$r" '{"id":"test","label":"Test plan (1 day only)","months":1,"amount_kes":5}'
check "test plan (old app): the label says what it really is" "$r" "1 day only"
check_not "test plan (old app): none of the newer fields are sent to it" "$r" '"days"'
check_not "test plan (old app): ...nor the test flag" "$r" '"test":'
r=$(curl -s "$LI?action=plans&v=1")
check "test plan: an unknown format number gets the old shape" "$r" '{"id":"test","label":"Test plan (1 day only)","months":1,"amount_kes":5}'
DEVT="dev-testplan-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVT\",\"plan_id\":\"test\",\"email\":\"tester@example.com\",\"amount_kes\":500,\"days\":400}")
check "test plan: start succeeds (an app-sent amount/days is ignored, as for every plan)" "$r" '"success":true'
REFT=$(jget "$r" reference)
check "test plan: the plan echoed back is the test plan, one day" "$(jget "$r" plan.days)" "1"
check "test plan: ...and marked as a test" "$(jget "$r" plan.test)" "true"
p=$(curl -s "$FP/_test/payload?reference=$REFT")
check "test plan: Paystack was asked for KSh 5 = 500 cents" "$(jget "$p" amount)" "500"
check "test plan: ...in KES" "$(jget "$p" currency)" "KES"
check "DB row: test, 0 months, 1 day, 500 cents" "$(sql "SELECT CONCAT(plan_id,'|',months,'|',days,'|',amount_minor) FROM $DB.license_purchases WHERE reference='$REFT';")" "test|0|1|500"
fake set "{\"reference\":\"$REFT\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REFT\",\"device_id\":\"$DEVT\"}")
check "test plan: issued once Paystack confirms" "$(jget "$r" status)" "issued"
CODET=$(jget "$r" code)
hours=$(sql "SELECT TIMESTAMPDIFF(HOUR, UTC_TIMESTAMP(), valid_until) FROM $DB.license_keys WHERE code='$CODET';")
if [ "$hours" -ge 22 ] && [ "$hours" -le 24 ]; then check "test plan: the license lasts about one day ($hours h)" ok ok; else check "test plan: about one day" "$hours h" "22-24 h"; fi
check "test plan: valid_days is 1" "$(sql "SELECT valid_days FROM $DB.license_keys WHERE code='$CODET';")" "1"
check "test plan: bound to the paying device" "$(sql "SELECT device_id FROM $DB.license_keys WHERE code='$CODET';")" "$DEVT"
check "test plan: it activates like any license" "$(post activate "{\"code\":\"$CODET\",\"device_id\":\"$DEVT\"}")" '"success":true'
r=$(curl -s "$LI?action=list_purchases" -H "X-Admin-Secret: $SECRET")
check "test plan: the vendor's purchases list shows the days" "$r" '"plan_id":"test","months":0,"days":1'

section "the test plan stacks one day on a running license (and not more than that)"
DEVK="dev-stack-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVK\",\"plan_id\":\"m3\",\"email\":\"stack@example.com\"}"); REFK1=$(jget "$r" reference)
fake set "{\"reference\":\"$REFK1\",\"status\":\"success\"}"
CODEK1=$(jget "$(post checkout_status "{\"reference\":\"$REFK1\",\"device_id\":\"$DEVK\"}")" code)
r=$(post checkout_start "{\"device_id\":\"$DEVK\",\"plan_id\":\"test\",\"email\":\"stack@example.com\"}"); REFK2=$(jget "$r" reference)
fake set "{\"reference\":\"$REFK2\",\"status\":\"success\"}"
CODEK2=$(jget "$(post checkout_status "{\"reference\":\"$REFK2\",\"device_id\":\"$DEVK\"}")" code)
check "stacking: the test day starts when the paid 3 months end" "$(sql "SELECT b.valid_until = DATE_ADD(a.valid_until, INTERVAL 1 DAY) FROM $DB.license_keys a, $DB.license_keys b WHERE a.code='$CODEK1' AND b.code='$CODEK2';")" "1"

section "the test plan can be paid for only a few times per device"
DEVC="dev-testcap-$TS"
for i in 1 2 3; do
  r=$(post checkout_start "{\"device_id\":\"$DEVC\",\"plan_id\":\"test\",\"email\":\"cap$i@example.com\"}"); R=$(jget "$r" reference)
  fake set "{\"reference\":\"$R\",\"status\":\"success\"}"
  post checkout_status "{\"reference\":\"$R\",\"device_id\":\"$DEVC\"}" >/dev/null
done
check "cap: three paid test purchases are in" "$(sql "SELECT COUNT(*) FROM $DB.license_purchases WHERE device_id='$DEVC' AND plan_id='test' AND status='issued';")" "3"
r=$(post checkout_start "{\"device_id\":\"$DEVC\",\"plan_id\":\"test\",\"email\":\"cap4@example.com\"}")
check "cap: a 4th test purchase on the same device is refused, in words" "$r" "already been used on this device"
check "cap: ...and nothing was created" "$(sql "SELECT COUNT(*) FROM $DB.license_purchases WHERE device_id='$DEVC' AND plan_id='test';")" "3"
r=$(post checkout_start "{\"device_id\":\"$DEVC\",\"plan_id\":\"m3\",\"email\":\"cap4@example.com\"}")
check "cap: the real plans are not affected by it" "$(jget "$r" success)" "true"
DEVU="dev-testcap-unpaid-$TS"
for i in 1 2 3 4; do
  post checkout_start "{\"device_id\":\"$DEVU\",\"plan_id\":\"test\",\"email\":\"unpaid$i@example.com\"}" >/dev/null
done
check "cap: unpaid/abandoned attempts do not count against it" "$(sql "SELECT COUNT(*) FROM $DB.license_purchases WHERE device_id='$DEVU' AND plan_id='test';")" "4"

section "switching the test plan off (TEST_PLAN_ENABLED=0)"
start_license $NOTEST_PORT PAYSTACK_SECRET_KEY=$KEY PURCHASE_VERIFY_EVERY_SECONDS=0 TEST_PLAN_ENABLED=0
sleep 2
NOTEST="http://127.0.0.1:$NOTEST_PORT/index.php"
r=$(curl -s "$NOTEST?action=plans")
check_not "off: the test plan is no longer listed" "$r" '"id":"test"'
check "off: the real plans still are" "$r" '"amount_kes":3000'
r=$(curl -s -X POST "$NOTEST?action=checkout_start" -H "Content-Type: application/json" -d "{\"device_id\":\"dev-off-$TS\",\"plan_id\":\"test\",\"email\":\"o@o.co\"}")
check "off: it cannot be started any more" "$r" "Choose one of the listed plans"
# someone who paid for it just before it was switched off still gets their day
DEVP="dev-paid-before-off-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVP\",\"plan_id\":\"test\",\"email\":\"before@example.com\"}"); REFP=$(jget "$r" reference)
fake set "{\"reference\":\"$REFP\",\"status\":\"success\"}"
r=$(curl -s -X POST "$NOTEST?action=checkout_status" -H "Content-Type: application/json" -d "{\"reference\":\"$REFP\",\"device_id\":\"$DEVP\"}")
check "off: a test payment made earlier is still honoured" "$(jget "$r" status)" "issued"

section "an already-deployed purchases table (no days column) is upgraded, and its old rows still work"
OLDDB="${DB}_old"
env DB_NAME="$OLDDB" LICENSE_ADMIN_SECRET="$SECRET" PAYSTACK_BASE_URL="$FP" PAYSTACK_SECRET_KEY=$KEY PURCHASE_VERIFY_EVERY_SECONDS=0 \
  "$PHP" -S 127.0.0.1:$OLD_PORT -t "$LIC/public" >/tmp/li_$OLD_PORT.log 2>&1 &
sleep 2
OLD="http://127.0.0.1:$OLD_PORT/index.php"
curl -s "$OLD?action=health" >/dev/null   # bootstraps the database and its tables
sql "DROP TABLE $OLDDB.license_purchases;
CREATE TABLE $OLDDB.license_purchases (
    id INT AUTO_INCREMENT PRIMARY KEY, reference VARCHAR(64) NOT NULL UNIQUE, device_id VARCHAR(64) NOT NULL,
    plan_id VARCHAR(20) NOT NULL, months INT NOT NULL, amount_minor INT NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'KES',
    email VARCHAR(190) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', paystack_status VARCHAR(40) NULL,
    authorization_url VARCHAR(500) NULL, license_code VARCHAR(20) NULL, ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, last_checked_at TIMESTAMP NULL, paid_at TIMESTAMP NULL, issued_at TIMESTAMP NULL);
INSERT INTO $OLDDB.license_purchases (reference, device_id, plan_id, months, amount_minor, email, status, paid_at)
VALUES ('nxl-old-row', 'dev-old-$TS', 'm3', 3, 150000, 'old@example.com', 'paid', UTC_TIMESTAMP());"
check "migration: before, the table has no days column" "$(sql "SHOW COLUMNS FROM $OLDDB.license_purchases LIKE 'days';" | wc -l | tr -d ' ')" "0"
r=$(curl -s -X POST "$OLD?action=checkout_status" -H "Content-Type: application/json" -d "{\"reference\":\"nxl-old-row\",\"device_id\":\"dev-old-$TS\"}")
check "migration: a purchase made before the column existed is still issued" "$(jget "$r" status)" "issued"
check "migration: the table now has the days column" "$(sql "SHOW COLUMNS FROM $OLDDB.license_purchases LIKE 'days';" | wc -l | tr -d ' ')" "1"
d=$(sql "SELECT TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), valid_until) FROM $OLDDB.license_keys WHERE device_id='dev-old-$TS';")
if [ "$d" -ge 89 ] && [ "$d" -le 92 ]; then check "migration: ...for its 3 months ($d days), the extra days defaulting to 0" ok ok; else check "migration: 3 months" "$d days" "89-92"; fi
r=$(curl -s -X POST "$OLD?action=checkout_start" -H "Content-Type: application/json" -d "{\"device_id\":\"dev-old-2-$TS\",\"plan_id\":\"test\",\"email\":\"n@n.co\"}")
check "migration: and the upgraded table can start a test purchase" "$(jget "$r" success)" "true"

# ======================================================================================
# Plans are the vendor's to change (Services/Plans.php): price, length, add, hide, remove,
# and lifetime plans. Everything a purchase needs is stored WITH the purchase, so changing a
# plan can never change what somebody who is already paying gets.
# ======================================================================================
adm() { curl -s -X POST "$LI?action=$1" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "$2"; }

section "the shipped starting plans (a fresh database, nothing configured)"
r=$(curl -s "$OLD?action=plans&v=2")
check "defaults: 6 months at KSh 1,500" "$r" '{"id":"m6","label":"6 months","months":6,"days":0,"lifetime":false,"amount_kes":1500,"test":false}'
check "defaults: Lifetime at KSh 4,800" "$r" '{"id":"lifetime","label":"Lifetime","months":0,"days":0,"lifetime":true,"amount_kes":4800,"test":false}'
check "defaults: the temporary KSh 5 test plan" "$r" '"id":"test"'
check_not "defaults: no 3-month plan" "$r" '"id":"m3"'
check_not "defaults: no 1-year plan" "$r" '"id":"m12"'
r=$(curl -s "$OLD?action=plans")
check_not "defaults: an app that cannot draw a lifetime plan is not offered it" "$r" 'ifetime'
check "defaults: ...but is offered the 6 months" "$r" '{"id":"m6","label":"6 months","months":6,"amount_kes":1500}'

section "managing plans: the admin secret guards everything"
r=$(curl -s "$LI?action=list_plans");                                       check "list_plans: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(curl -s -X POST "$LI?action=save_plan" -d '{"id":"x"}');                 check "save_plan: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(curl -s -X POST "$LI?action=delete_plan" -d '{"id":"m3"}');              check "delete_plan: needs the admin secret" "$r" "Invalid or missing admin secret"
check "nothing was changed by those" "$(sql "SELECT COUNT(*) FROM $DB.license_plans WHERE id='m3';")" "1"
r=$(curl -s "$LI?action=list_plans" -H "X-Admin-Secret: $SECRET")
check "list_plans: every plan, with whether it is on sale" "$r" '"id":"m3"'
check "list_plans: says how many plans there is room for" "$r" '"max_plans":12'

section "managing plans: a new plan, a new price, hiding, removing"
r=$(adm save_plan '{"id":"quarter","label":"Quarter","months":3,"amount_kes":1200,"sort_order":15}')
check "a new plan is saved" "$r" '"success":true'
r=$(curl -s "$LI?action=plans")
check "...and is on sale at once" "$r" '{"id":"quarter","label":"Quarter","months":3,"amount_kes":1200}'
# a customer is mid-payment on the 6-month plan at the OLD price...
DEVP1="dev-price-old-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVP1\",\"plan_id\":\"m6\",\"email\":\"old-price@example.com\"}"); REFP1=$(jget "$r" reference)
p=$(curl -s "$FP/_test/payload?reference=$REFP1")
check "Paystack was asked for the current price: KSh 3,000" "$(jget "$p" amount)" "300000"
r=$(adm save_plan '{"id":"m6","label":"6 months","months":6,"amount_kes":2500,"sort_order":20}')
check "the price is changed" "$r" '"success":true'
check "the public list shows the new price" "$(curl -s "$LI?action=plans")" '{"id":"m6","label":"6 months","months":6,"amount_kes":2500}'
fake set "{\"reference\":\"$REFP1\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REFP1\",\"device_id\":\"$DEVP1\"}")
check "...and the customer who started at the old price is still served at it (the stored amount is what counts)" "$(jget "$r" status)" "issued"
days=$(sql "SELECT TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), valid_until) FROM $DB.license_keys WHERE device_id='$DEVP1';")
if [ "$days" -ge 179 ] && [ "$days" -le 182 ]; then check "...for the length they chose (6 months, $days days)" ok ok; else check "...for the length they chose" "$days days" "179-182 days"; fi
DEVP2="dev-price-new-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVP2\",\"plan_id\":\"m6\",\"email\":\"new-price@example.com\"}"); REFP2=$(jget "$r" reference)
p=$(curl -s "$FP/_test/payload?reference=$REFP2")
check "a NEW checkout asks Paystack for the new price: KSh 2,500" "$(jget "$p" amount)" "250000"
adm save_plan '{"id":"m6","label":"6 months","months":6,"amount_kes":3000,"sort_order":20}' >/dev/null   # back, so the rest of the tests see what they always did

r=$(adm save_plan '{"id":"quarter","label":"Quarter","months":3,"amount_kes":1200,"sort_order":15,"active":false}')
check "a plan can be hidden without deleting it" "$r" '"success":true'
check_not "hidden: not on sale" "$(curl -s "$LI?action=plans")" '"id":"quarter"'
check "hidden: still in the vendor's list, marked off" "$(curl -s "$LI?action=list_plans" -H "X-Admin-Secret: $SECRET")" '"id":"quarter","label":"Quarter","months":3,"days":0,"lifetime":false,"amount_kes":1200,"test":false,"active":false'
r=$(post checkout_start "{\"device_id\":\"dev-hidden-$TS\",\"plan_id\":\"quarter\",\"email\":\"h@h.co\"}")
check "hidden: cannot be started" "$r" "Choose one of the listed plans"

adm save_plan '{"id":"quarter","label":"Quarter","months":3,"amount_kes":1200,"sort_order":15,"active":true}' >/dev/null
DEVQ="dev-quarter-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVQ\",\"plan_id\":\"quarter\",\"email\":\"q@q.co\"}"); REFQ=$(jget "$r" reference)
r=$(adm delete_plan '{"id":"quarter"}')
check "a plan can be removed" "$r" '"success":true'
check_not "removed: not on sale" "$(curl -s "$LI?action=plans")" '"id":"quarter"'
check_not "removed: gone from the vendor's list" "$(curl -s "$LI?action=list_plans" -H "X-Admin-Secret: $SECRET")" '"id":"quarter"'
fake set "{\"reference\":\"$REFQ\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REFQ\",\"device_id\":\"$DEVQ\"}")
check "removed: somebody who was already paying for it still gets it (3 months)" "$(jget "$r" status)" "issued"
r=$(adm delete_plan '{"id":"quarter"}');                                     check "removing what is not there says so" "$r" "No such plan"

section "managing plans: bad input is refused, in words"
r=$(adm save_plan '{"id":"Bad Id!","label":"x","months":1,"amount_kes":100}');  check "a bad plan code" "$r" "plan code must be"
r=$(adm save_plan '{"id":"ok","label":"","months":1,"amount_kes":100}');       check "no name" "$r" "Give the plan a name"
LONG=$(printf 'x%.0s' $(seq 1 41))
r=$(adm save_plan "{\"id\":\"ok\",\"label\":\"$LONG\",\"months\":1,\"amount_kes\":100}"); check "a name that is too long" "$r" "Give the plan a name"
r=$(adm save_plan '{"id":"ok","label":"Nothing","months":0,"days":0,"amount_kes":100}'); check "no length at all" "$r" "Say how long"
r=$(adm save_plan '{"id":"ok","label":"X","months":-1,"amount_kes":100}');     check "a negative length" "$r" "Months must be"
r=$(adm save_plan '{"id":"ok","label":"X","months":999,"amount_kes":100}');    check "an absurd length" "$r" "Months must be"
r=$(adm save_plan '{"id":"ok","label":"X","months":1,"amount_kes":0}');        check "a price of nothing" "$r" "price must be"
r=$(adm save_plan '{"id":"ok","label":"X","months":1,"amount_kes":"abc"}');    check "a price that is not a number" "$r" "price must be"
r=$(adm save_plan '{"id":"ok","label":"X","months":1,"amount_kes":99999999}'); check "a price beyond reason" "$r" "price must be"
check "none of those created anything" "$(sql "SELECT COUNT(*) FROM $DB.license_plans WHERE id IN ('ok','bad id!','Bad Id!');")" "0"
for i in 1 2 3 4 5 6 7 8; do adm save_plan "{\"id\":\"fill$i\",\"label\":\"Fill $i\",\"months\":1,\"amount_kes\":100}" >/dev/null; done
check "there is a limit on how many plans exist" "$(sql "SELECT COUNT(*) FROM $DB.license_plans;")" "12"
r=$(adm save_plan '{"id":"onetoomany","label":"Too many","months":1,"amount_kes":100}'); check "the plan over the limit is refused" "$r" "room for 12 plans"
r=$(adm save_plan '{"id":"fill1","label":"Fill 1 renamed","months":1,"amount_kes":150}'); check "but changing an existing plan at the limit is fine" "$r" '"success":true'
for i in 1 2 3 4 5 6 7 8; do adm delete_plan "{\"id\":\"fill$i\"}" >/dev/null; done
check "cleaned up" "$(sql "SELECT COUNT(*) FROM $DB.license_plans WHERE id LIKE 'fill%';")" "0"
r=$(adm save_plan '{"id":"  UPPER  ","label":"Case","months":1,"amount_kes":100}'); check "a plan code is tidied (trimmed, lower-case)" "$(sql "SELECT COUNT(*) FROM $DB.license_plans WHERE id='upper';")" "1"
adm delete_plan '{"id":"upper"}' >/dev/null

section "lifetime plans"
r=$(curl -s "$LI?action=plans&v=2")
check "an app that understands it is offered the lifetime plan" "$r" '{"id":"life","label":"Lifetime","months":0,"days":0,"lifetime":true,"amount_kes":7000,"test":false}'
check_not "an app that predates it is not (it would call it KSh 40 a month)" "$(curl -s "$LI?action=plans")" '"id":"life"'
DEVL="dev-lifetime-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVL\",\"plan_id\":\"life\",\"email\":\"forever@example.com\",\"months\":1,\"days\":1}"); REFL=$(jget "$r" reference)
check "lifetime: the plan echoed back is lifetime" "$(jget "$r" plan.lifetime)" "true"
p=$(curl -s "$FP/_test/payload?reference=$REFL")
check "lifetime: Paystack asked for KSh 7,000 (the app's own months/days ignored)" "$(jget "$p" amount)" "700000"
check "DB row: lifetime" "$(sql "SELECT CONCAT(plan_id,'|',months,'|',days,'|',lifetime) FROM $DB.license_purchases WHERE reference='$REFL';")" "life|0|0|1"
fake set "{\"reference\":\"$REFL\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REFL\",\"device_id\":\"$DEVL\"}")
check "lifetime: issued once Paystack confirms" "$(jget "$r" status)" "issued"
CODEL=$(jget "$r" code)
check "lifetime: the license has no end date" "$(sql "SELECT CONCAT(IFNULL(valid_until,'none'),'|',IFNULL(valid_days,'none')) FROM $DB.license_keys WHERE code='$CODEL';")" "none|none"
act=$(post activate "{\"code\":\"$CODEL\",\"device_id\":\"$DEVL\"}")
check "lifetime: it activates" "$act" '"success":true'
check "lifetime: activation says it has no end date" "$(jget "$act" valid_until)" ""
v=$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $(jget "$act" activation_token)")
check "lifetime: verify says valid" "$(jget "$v" valid)" "true"
r=$(post checkout_start "{\"device_id\":\"$DEVL\",\"plan_id\":\"m6\",\"email\":\"forever@example.com\"}")
check "lifetime: a device that has one has nothing more to buy" "$r" "never expires"
check "lifetime: ...and no checkout was created" "$(sql "SELECT COUNT(*) FROM $DB.license_purchases WHERE device_id='$DEVL' AND plan_id='m6';")" "0"
# somebody with a running 3-month license buys the lifetime plan
DEVU="dev-upgrade-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVU\",\"plan_id\":\"m3\",\"email\":\"up@example.com\"}"); REFU1=$(jget "$r" reference)
fake set "{\"reference\":\"$REFU1\",\"status\":\"success\"}"; post checkout_status "{\"reference\":\"$REFU1\",\"device_id\":\"$DEVU\"}" >/dev/null
r=$(post checkout_start "{\"device_id\":\"$DEVU\",\"plan_id\":\"life\",\"email\":\"up@example.com\"}"); REFU2=$(jget "$r" reference)
fake set "{\"reference\":\"$REFU2\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REFU2\",\"device_id\":\"$DEVU\"}")
check "upgrading from a 3-month license to lifetime works" "$(jget "$r" status)" "issued"
check "...and the new license has no end date" "$(sql "SELECT valid_until IS NULL FROM $DB.license_keys WHERE code='$(jget "$r" code)';")" "1"
check "the vendor's purchases list shows the lifetime flag" "$(curl -s "$LI?action=list_purchases" -H "X-Admin-Secret: $SECRET")" '"plan_id":"life","months":0,"days":0,"lifetime":1'

section "receipts: every way a payment is confirmed, and the ways it must not"
check "a payment confirmed by Paystack's webhook gets a receipt too" "$(mail_count h@h.co)" "1"
check "a failed payment (wrong amount) gets none" "$(mail_count m@m.co)" "0"
check "a payment that was only started gets none" "$(mail_count new-price@example.com)" "0"
check "the lifetime receipt says it never expires" "$(jget "$(mail_last forever@example.com)" html)" "never expires"
check "the lifetime receipt names the plan" "$(jget "$(mail_last forever@example.com)" html)" "Lifetime"
XSSNAME='A<b>&"x'
adm save_plan '{"id":"xss","label":"A<b>&\"x","months":1,"amount_kes":100}' >/dev/null
DEVX="dev-xss-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVX\",\"plan_id\":\"xss\",\"email\":\"xss@example.com\"}"); REFX=$(jget "$r" reference)
fake set "{\"reference\":\"$REFX\",\"status\":\"success\"}"
post checkout_status "{\"reference\":\"$REFX\",\"device_id\":\"$DEVX\"}" >/dev/null
HX=$(jget "$(mail_last xss@example.com)" html)
check "a plan name with markup in it is escaped in the HTML" "$HX" 'A&lt;b&gt;&amp;&quot;x'
check_not "...and never appears as live markup" "$HX" 'A<b>'
adm delete_plan '{"id":"xss"}' >/dev/null
# a mail outage must not touch the payment
fake mode '{"mail_500":true}'
DEVM="dev-mailout-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVM\",\"plan_id\":\"m3\",\"email\":\"mailout@example.com\"}"); REFM=$(jget "$r" reference)
fake set "{\"reference\":\"$REFM\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$REFM\",\"device_id\":\"$DEVM\"}")
fake mode '{"mail_500":false}'
check "a mail outage does not stop the license being issued" "$(jget "$r" status)" "issued"
check "...and it is a real license" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$DEVM';")" "1"
check "...though no receipt could be sent" "$(mail_count mailout@example.com)" "0"

# ======================================================================================
# Getting a license onto a new device (Recovery.php): the customer's emailed-code route
# and the vendor's find/transfer tools. The fake Brevo in fake_paystack.php catches mail.
# ======================================================================================
adm() { curl -s -X POST "$LI?action=$1" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "$2"; }
mail_last() { curl -s -G "$FP/_test/mail" --data-urlencode "to=$1"; }
mail_count() { jget "$(curl -s -G "$FP/_test/mail_count" --data-urlencode "to=$1")" count; }
mail_code() { jget "$(mail_last "$1")" text | grep -o 'code is: [0-9]*' | grep -o '[0-9]*'; }   # the 6 digits in the last mail to $1
not_this() { if [ "$1" = "111111" ]; then echo 222222; else echo 111111; fi; }              # a code that is certainly wrong
restore() { # device email  -> asks for a code, returns the 6 digits from the mail
  post restore_start "{\"device_id\":\"$1\",\"email\":\"$2\"}" >/dev/null; mail_code "$2"
}

section "restore: a customer who reinstalled gets the license back (email code)"
TOKEN1=$(jget "$(post activate "{\"code\":\"$CODE\",\"device_id\":\"$DEV\"}")" activation_token)
TOKEN2=$(jget "$(post activate "{\"code\":\"$CODE2\",\"device_id\":\"$DEV\"}")" activation_token)
UNTIL2=$(sql "SELECT valid_until FROM $DB.license_keys WHERE code='$CODE2';")
check "before: both licenses are valid on the old device" "$(jget "$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TOKEN2")" valid)" "true"
NEW1="dev-reinstalled-$TS"
r=$(post restore_start "{\"device_id\":\"$NEW1\",\"email\":\"nobody@nowhere.example\"}")
check "restore_start: an email that never bought gets the same answer as one that did" "$r" '"success":true'
check "restore_start: ...saying only that a code is sent IF there was a purchase" "$r" "If a NexaPOS purchase was made with this email"
check "restore_start: ...but no email goes to someone who never bought" "$(mail_count nobody@nowhere.example)" "0"
r=$(post restore_start "{\"device_id\":\"$NEW1\",\"email\":\"Buyer@Example.com\"}")
check "restore_start: the real customer gets the same answer" "$r" "If a NexaPOS purchase was made with this email"
RC=$(mail_code buyer@example.com)
check "restore_start: a 6-digit code is emailed to the purchase address" "${#RC}" "6"
check "restore_start: the email's subject carries the code too" "$(jget "$(mail_last buyer@example.com)" subject)" "$RC"
check "restore_start: an HTML version of the email is sent" "$(jget "$(mail_last buyer@example.com)" html)" "Your restore code"
check "restore_start: the database holds a hash, not the code" "$(sql "SELECT COUNT(*) FROM $DB.license_restore_codes WHERE code_hash='$RC';")" "0"
check "restore_start: ...a 64-character hash" "$(sql "SELECT LENGTH(code_hash) FROM $DB.license_restore_codes WHERE email='buyer@example.com' ORDER BY id DESC LIMIT 1;")" "64"
r=$(post restore_confirm "{\"device_id\":\"$NEW1\",\"email\":\"buyer@example.com\",\"code\":\"$(not_this "$RC")\"}")
check "restore_confirm: a wrong code is refused" "$r" "not right"
check_not "restore_confirm: ...and nothing is handed out" "$r" '"code"'
check "restore_confirm: ...and nothing moved" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$NEW1';")" "0"
r=$(post restore_confirm "{\"device_id\":\"$NEW1\",\"email\":\"buyer@example.com\",\"code\":\"12\"}")
check "restore_confirm: a code that is not 6 digits is refused" "$r" "6-digit code"
r=$(post restore_confirm "{\"device_id\":\"$NEW1\",\"email\":\"buyer@example.com\",\"code\":\"$RC\"}")
check "restore_confirm: the right code succeeds" "$r" '"success":true'
check "restore_confirm: the answer is the license that runs longest" "$(jget "$r" code)" "$CODE2"
check "restore_confirm: both licenses of the stack moved" "$(jget "$r" moved)" "2"
check "DB: both licenses are now on the new device" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$NEW1' AND code IN ('$CODE','$CODE2');")" "2"
check "DB: nothing is left on the old device" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$DEV';")" "0"
check "DB: the end date did not change" "$(sql "SELECT valid_until FROM $DB.license_keys WHERE code='$CODE2';")" "$UNTIL2"
check "DB: the old tokens were dropped" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE code IN ('$CODE','$CODE2') AND activation_token_hash IS NOT NULL;")" "0"
check "the old device's tokens no longer verify (license 1)" "$(jget "$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TOKEN1")" valid)" "false"
check "the old device's tokens no longer verify (license 2)" "$(jget "$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TOKEN2")" valid)" "false"
check "the move is logged as the customer's own" "$(sql "SELECT COUNT(*) FROM $DB.license_transfers WHERE code IN ('$CODE','$CODE2') AND moved_by='self' AND to_device_id='$NEW1' AND from_device_id='$DEV';")" "2"
act=$(post activate "{\"code\":\"$CODE2\",\"device_id\":\"$NEW1\"}")
check "the new device activates the restored license the ordinary way" "$act" '"success":true'
check "...with the same end date as before" "$(jget "$act" valid_until)" "$UNTIL2"
check "...and its new token verifies" "$(jget "$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $(jget "$act" activation_token)")" valid)" "true"
check "the old device can no longer activate it" "$(post activate "{\"code\":\"$CODE2\",\"device_id\":\"$DEV\"}")" "belongs to another device"
r=$(post restore_confirm "{\"device_id\":\"$NEW1\",\"email\":\"buyer@example.com\",\"code\":\"$RC\"}")
check "a code works once only" "$r" "not right"

section "restore: a code that is guessed at is burned after 5 tries"
LOCK="dev-lock-$TS"
RC=$(restore "$LOCK" g@g.co)
for i in 1 2 3 4 5; do r=$(post restore_confirm "{\"device_id\":\"$LOCK\",\"email\":\"g@g.co\",\"code\":\"$(not_this "$RC")\"}"); done
check "5 wrong codes: each just 'not right'" "$r" "not right"
r=$(post restore_confirm "{\"device_id\":\"$LOCK\",\"email\":\"g@g.co\",\"code\":\"$RC\"}")
check "the 6th try is refused even with the right code" "$r" "Too many wrong codes"
check "...and the license stayed where it was" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$LOCK';")" "0"
RC=$(restore "$LOCK" g@g.co)
check "...asking again gives a fresh code" "$(jget "$(post restore_confirm "{\"device_id\":\"$LOCK\",\"email\":\"g@g.co\",\"code\":\"$RC\"}")" success)" "true"
check "...which works, and takes the license" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$LOCK';")" "1"

section "restore: the code belongs to the device that asked, and to the email it was sent to"
RC=$(restore "dev-asker-$TS" h@h.co)
r=$(post restore_confirm "{\"device_id\":\"dev-thief-$TS\",\"email\":\"h@h.co\",\"code\":\"$RC\"}")
check "another device cannot use the code" "$r" "not right"
r=$(post restore_confirm "{\"device_id\":\"dev-asker-$TS\",\"email\":\"buyer@example.com\",\"code\":\"$RC\"}")
check "the code does not unlock a different email's license" "$r" "not right"
check "the license is still on its device" "$(sql "SELECT device_id FROM $DB.license_keys WHERE code=(SELECT license_code FROM $DB.license_purchases WHERE email='h@h.co' AND status='issued' LIMIT 1);")" "dev-hook-$TS"
check "...and no code was spent by those attempts on the real device" "$(jget "$(post restore_confirm "{\"device_id\":\"dev-asker-$TS\",\"email\":\"h@h.co\",\"code\":\"$RC\"}")" success)" "true"

section "restore: paid for but never collected"
DEVC="dev-claim-old-$TS"; NEWC="dev-claim-new-$TS"
r=$(post checkout_start "{\"device_id\":\"$DEVC\",\"plan_id\":\"m3\",\"email\":\"claim@c.co\"}"); REFC=$(jget "$r" reference)
BODYC="{\"event\":\"charge.success\",\"data\":{\"reference\":\"$REFC\",\"status\":\"success\",\"amount\":150000,\"currency\":\"KES\"}}"
curl -s -o /dev/null -X POST "$LI?action=paystack_webhook" -H "x-paystack-signature: $(hmac "$BODYC" "$KEY")" --data-binary "$BODYC"
check "setup: the payment is 'paid' (webhook) but the app never collected the license" "$(sql "SELECT status FROM $DB.license_purchases WHERE reference='$REFC';")" "paid"
RC=$(restore "$NEWC" claim@c.co)
check "a code is emailed to someone whose payment is still waiting" "${#RC}" "6"
r=$(post restore_confirm "{\"device_id\":\"$NEWC\",\"email\":\"claim@c.co\",\"code\":\"$RC\"}")
check "the waiting payment is issued to the new device" "$r" '"success":true'
check "...one payment claimed" "$(jget "$r" claimed)" "1"
check "DB: a license exists on the new device" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$NEWC';")" "1"
check "DB: the purchase is issued, and now belongs to the new device" "$(sql "SELECT CONCAT(status,'|',device_id) FROM $DB.license_purchases WHERE reference='$REFC';")" "issued|$NEWC"
check "...and it activates" "$(jget "$(post activate "{\"code\":\"$(jget "$r" code)\",\"device_id\":\"$NEWC\"}")" success)" "true"

section "restore: nothing to restore / expired"
DEVX="dev-race-$TS"
sql "UPDATE $DB.license_keys SET valid_until = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE device_id='$DEVX';"
NEWX="dev-expired-new-$TS"
RC=$(restore "$NEWX" r@r.co)
r=$(post restore_confirm "{\"device_id\":\"$NEWX\",\"email\":\"r@r.co\",\"code\":\"$RC\"}")
check "an expired license is not restored - the customer is pointed at renewing" "$r" "No active license"
check "...and it stayed put" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$DEVX';")" "1"

section "restore: a license cannot be passed around without limit"
LOCKED=$(sql "SELECT code FROM $DB.license_keys WHERE device_id='$LOCK' LIMIT 1;")
for i in 1 2; do sql "INSERT INTO $DB.license_transfers (code, from_device_id, to_device_id, moved_by) VALUES ('$LOCKED', 'a$i', 'b$i', 'self');"; done
RC=$(restore "dev-limit-new-$TS" g@g.co)
r=$(post restore_confirm "{\"device_id\":\"dev-limit-new-$TS\",\"email\":\"g@g.co\",\"code\":\"$RC\"}")
check "after 3 self-service moves in 90 days a 4th is refused, and support is named" "$r" "Contact NexaPOS"
check "...the license did not move" "$(sql "SELECT device_id FROM $DB.license_keys WHERE code='$LOCKED';")" "$LOCK"

section "restore: the email could not be sent"
fake mode '{"mail_500":true}'
r=$(post restore_start "{\"device_id\":\"dev-mailfail-$TS\",\"email\":\"h@h.co\"}")
check "a mail outage is reported honestly (not 'a code is on its way')" "$r" "could not be emailed"
fake mode '{"mail_500":false}'

section "restore: validation and rate limits"
r=$(post restore_start '{"email":"a@b.co"}');                                   check "no device -> rejected" "$r" "device_id is required"
r=$(post restore_start "{\"device_id\":\"d-v-$TS\",\"email\":\"not-an-email\"}"); check "bad email -> rejected" "$r" "email address you paid with"
for i in 1 2 3; do post restore_start "{\"device_id\":\"dev-rl-$i-$TS\",\"email\":\"rate@r.co\"}" >/dev/null; done
r=$(post restore_start "{\"device_id\":\"dev-rl-4-$TS\",\"email\":\"rate@r.co\"}")
check "the 4th code request in an hour for one email is refused" "$r" "Too many attempts"
section "restore: rate limit per device"
for i in 1 2 3 4 5; do post restore_start "{\"device_id\":\"dev-rld-$TS\",\"email\":\"rld$i@r.co\"}" >/dev/null; done
r=$(post restore_start "{\"device_id\":\"dev-rld-$TS\",\"email\":\"rld6@r.co\"}")
check "the 6th code request in an hour from one device is refused" "$r" "Too many attempts"
section "restore: rate limit per address"
for i in $(seq 1 10); do post restore_start "{\"device_id\":\"dev-rli-$i-$TS\",\"email\":\"rli$i@r.co\"}" >/dev/null; done
r=$(post restore_start "{\"device_id\":\"dev-rli-11-$TS\",\"email\":\"rli11@r.co\"}")
check "the 11th code request in an hour from one address is refused" "$r" "Too many attempts"
r=$(curl -s -X POST "$LI?action=restore_start" -H "Content-Type: application/json" -H "CF-Connecting-IP: 203.0.113.79" -d "{\"device_id\":\"dev-rli-forged-$TS\",\"email\":\"rlif@r.co\"}")
check "...and a made-up CF-Connecting-IP header does not get round it" "$r" "Too many attempts"

section "vendor: find a customer"
r=$(curl -s -X POST "$LI?action=find_license" -H "Content-Type: application/json" -d '{"query":"buyer@example.com"}')
check "find_license: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(adm find_license '{"query":"Buyer@Example.com"}')
check "find by email: finds the licenses bought with it" "$r" "$CODE2"
check "find by email: ...and the purchases" "$r" "$REF8"
check "find by email: ...and where they are now (the new device)" "$r" "$NEW1"
check "find by email: ...and the history of moves" "$r" "\"moved_by\":\"self\""
check_not "find by email: no internal payment URLs leak into the vendor view" "$r" "authorization_url"
r=$(adm find_license "{\"query\":\"$NEW1\"}")
check "find by device ID: finds its licenses" "$r" "$CODE2"
r=$(adm find_license "{\"query\":\"$(echo "$CODE2" | tr 'A-Z' 'a-z')\"}")
check "find by license code (any case): finds it" "$r" "\"code\":\"$CODE2\""
check "find by code: says whether a token is held" "$r" '"has_token":true'
r=$(adm find_license '{"query":"nothing-matches-this"}')
check "find: an unknown query is a clean empty answer" "$r" '"licenses":[]'
r=$(adm find_license '{"query":""}');  check "find: an empty query is refused" "$r" "Enter an email"

section "vendor: move a license to a new device"
r=$(curl -s -X POST "$LI?action=transfer_license" -H "Content-Type: application/json" -d "{\"code\":\"$CODE2\",\"new_device_id\":\"x\"}")
check "transfer_license: needs the admin secret" "$r" "Invalid or missing admin secret"
ADM1="dev-vendor-moved-$TS"
r=$(adm transfer_license "{\"code\":\"$CODE2\"}");                         check "no new device ID -> refused" "$r" "new device ID"
r=$(adm transfer_license "{\"new_device_id\":\"$ADM1\"}");                 check "no license named -> refused" "$r" "either the license code"
r=$(adm transfer_license "{\"code\":\"NOSUCHCODE\",\"new_device_id\":\"$ADM1\"}"); check "unknown license -> refused" "$r" "No such license"
r=$(adm transfer_license "{\"code\":\"$CODE2\",\"new_device_id\":\"$NEW1\"}"); check "moving to the device it is already on -> refused" "$r" "already on this device"
r=$(adm transfer_license "{\"from_device_id\":\"$NEW1\",\"new_device_id\":\"$ADM1\"}")
check "moving by the OLD device ID works" "$r" '"success":true'
check "...and reports which licenses moved" "$r" "$CODE2"
check "...and that the end date was kept" "$(jget "$r" valid_until)" "$UNTIL2"
check "DB: the whole stack is now on the new device" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$ADM1' AND code IN ('$CODE','$CODE2');")" "2"
check "DB: logged as the vendor's move" "$(sql "SELECT COUNT(*) FROM $DB.license_transfers WHERE moved_by='admin' AND to_device_id='$ADM1';")" "2"
act=$(post activate "{\"code\":\"$CODE2\",\"device_id\":\"$ADM1\"}")
check "the customer then enters the key on the new device and it activates" "$act" '"success":true'
sql "UPDATE $DB.license_keys SET valid_until = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE code='$CODE';"
ADM2="dev-vendor-moved-2-$TS"
r=$(adm transfer_license "{\"code\":\"$CODE\",\"new_device_id\":\"$ADM2\"}")
check "moving an expired license works but says to extend it first" "$(jget "$r" expired)" "true"
check "...with a message to that effect" "$r" "extend it"

section "admin changes an exact license expiry"
editable=$(adm issue '{"license_duration_days":30}'); EDITABLE=$(jget "$editable" code)
post activate "{\"code\":\"$EDITABLE\",\"device_id\":\"dev-expiry-$TS\"}" >/dev/null
r=$(curl -s -X POST "$LI?action=set_expiry" -H "Content-Type: application/json" -d "{\"code\":\"$EDITABLE\",\"valid_until\":\"2031-04-05T06:07:08Z\"}")
check "set_expiry: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(adm set_expiry "{\"code\":\"$EDITABLE\"}"); check "set_expiry: needs a date" "$r" "code and valid_until are required"
r=$(adm set_expiry "{\"code\":\"$EDITABLE\",\"valid_until\":\"2031-04-05 06:07:08\"}"); check "set_expiry: refuses a timezone-less date" "$r" "with a timezone"
r=$(adm set_expiry "{\"code\":\"NO-SUCH-KEY\",\"valid_until\":\"2031-04-05T06:07:08Z\"}"); check "set_expiry: unknown key is clear" "$r" "No license key"
unused=$(adm issue '{"license_duration_days":30}'); UNUSED=$(jget "$unused" code)
r=$(adm set_expiry "{\"code\":\"$UNUSED\",\"valid_until\":\"2031-04-05T06:07:08Z\"}"); check "set_expiry: unused key is refused" "$r" "not been activated"
r=$(adm set_expiry "{\"code\":\"$EDITABLE\",\"valid_until\":\"2031-04-05T06:07:08+03:00\"}")
check "set_expiry: succeeds" "$(jget "$r" success)" "true"
check "set_expiry: normalizes the instant to UTC" "$(jget "$r" valid_until)" "2031-04-05 03:07:08"
check "set_expiry: database holds the exact corrected instant" "$(sql "SELECT valid_until FROM $DB.license_keys WHERE code='$EDITABLE';")" "2031-04-05 03:07:08"
# owner, 2026-12-19: an expiring license made never-expiring, then given an end date again
r=$(curl -s -X POST "$LI?action=set_never_expires" -H "Content-Type: application/json" -d "{\"code\":\"$EDITABLE\"}")
check "set_never_expires: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(adm set_never_expires '{}'); check "set_never_expires: needs a code" "$r" "code is required"
r=$(adm set_never_expires '{"code":"NO-SUCH-KEY"}'); check "set_never_expires: unknown key is clear" "$r" "No license key"
r=$(adm set_never_expires "{\"code\":\"$UNUSED\"}"); check "set_never_expires: unused key is refused" "$r" "not been activated"
r=$(adm set_never_expires "{\"code\":\"$EDITABLE\"}")
check "set_never_expires: succeeds" "$(jget "$r" success)/$(jget "$r" never_expires)/$(jget "$r" unchanged)" "true/true/"
check "DB: no end date and no duration any more" "$(sql "SELECT CONCAT(IFNULL(valid_until,'NULL'),'|',IFNULL(valid_days,'NULL')) FROM $DB.license_keys WHERE code='$EDITABLE';")" "NULL|NULL"
TOK_EDIT=$(sql "SELECT device_id FROM $DB.license_keys WHERE code='$EDITABLE';")
st=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "{\"device_ids\":[\"$TOK_EDIT\"]}")
check "license_status: the device now has a never-expiring license" "$st" '"never_expires":true'
r=$(adm set_never_expires "{\"code\":\"$EDITABLE\"}"); check "set_never_expires: twice is harmless" "$(jget "$r" success)/$(jget "$r" unchanged)" "true/true"
r=$(adm set_expiry "{\"code\":\"$EDITABLE\",\"valid_until\":\"2032-01-02T03:04:05Z\"}")
check "set_expiry: a never-expiring license gets an end date again" "$(sql "SELECT valid_until FROM $DB.license_keys WHERE code='$EDITABLE';")" "2032-01-02 03:04:05"
# a revoked license, and one nobody has used yet
sql "UPDATE $DB.license_keys SET revoked = 1 WHERE code='$CODE2';"
r=$(adm transfer_license "{\"code\":\"$CODE2\",\"new_device_id\":\"dev-x-$TS\"}")
check "a revoked license is not moved" "$r" "revoked"
issued=$(adm issue '{"license_duration_days":30}'); FRESH=$(jget "$issued" code)
r=$(adm transfer_license "{\"code\":\"$FRESH\",\"new_device_id\":\"dev-y-$TS\"}")
check "a key nobody has used yet is not 'moved' - the customer just enters it" "$r" "has not been used on any device yet"

section "license_status: what the sync server is told about its shops' devices"
ls_ins() { sql "INSERT INTO $DB.license_keys (code, expires_at, activated_at, device_id, valid_until, revoked) VALUES ('$1', UTC_TIMESTAMP(), UTC_TIMESTAMP(), '$2', $3, $4);"; }
ls_ins "LS-NEVER-$TS"   "ls-never-$TS"   "NULL" 0
ls_ins "LS-FUT-$TS"     "ls-future-$TS"  "'2037-01-02 03:04:05'" 0
ls_ins "LS-PAST-$TS"    "ls-past-$TS"    "'2020-05-06 07:08:09'" 0
ls_ins "LS-REV-$TS"     "ls-revoked-$TS" "NULL" 1
ls_ins "LS-MIX1-$TS"    "ls-mixed-$TS"   "'2020-01-01 00:00:00'" 0
ls_ins "LS-MIX2-$TS"    "ls-mixed-$TS"   "'2036-01-01 00:00:00'" 0
ls_ins "LS-MIX3-$TS"    "ls-mixed-$TS"   "'2037-06-01 00:00:00'" 0
ls_ins "LS-MIX4-$TS"    "ls-mixed-$TS"   "NULL" 1
ls_ins "LS-EXP1-$TS"    "ls-expired2-$TS" "'2020-01-01 00:00:00'" 0
ls_ins "LS-EXP2-$TS"    "ls-expired2-$TS" "'2021-03-03 00:00:00'" 0
sql "INSERT INTO $DB.license_keys (code, expires_at, device_id) VALUES ('LS-UNACT-$TS', UTC_TIMESTAMP(), 'ls-unactivated-$TS');"
ASK="{\"device_ids\":[\"ls-never-$TS\",\"ls-future-$TS\",\"ls-past-$TS\",\"ls-revoked-$TS\",\"ls-mixed-$TS\",\"ls-expired2-$TS\",\"ls-unactivated-$TS\",\"ls-unknown-$TS\",\"ls-never-$TS\",\"\",42]}"
r=$(curl -s -X POST "$LI?action=license_status" -H "Content-Type: application/json" -d "$ASK")
check "license_status: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "$ASK")
check "license_status: answers" "$(jget "$r" success)" "true"
check "a license with no end date: active, never expires" "$(jget "$r" devices.ls-never-$TS.state)/$(jget "$r" devices.ls-never-$TS.never_expires)" "active/true"
check "a license ending in the future: active until then" "$(jget "$r" devices.ls-future-$TS.state) $(jget "$r" devices.ls-future-$TS.valid_until)" "active 2037-01-02 03:04:05"
check "a license that ended: expired, with its end date" "$(jget "$r" devices.ls-past-$TS.state) $(jget "$r" devices.ls-past-$TS.valid_until)" "expired 2020-05-06 07:08:09"
check "a revoked license: revoked, no date" "$(jget "$r" devices.ls-revoked-$TS.state)/$(jget "$r" devices.ls-revoked-$TS.valid_until)/" "revoked//"
check "several licenses on one device: the best one counts, with its LATEST end (a revoked lifetime does not)" "$(jget "$r" devices.ls-mixed-$TS.state) $(jget "$r" devices.ls-mixed-$TS.valid_until) $(jget "$r" devices.ls-mixed-$TS.never_expires) $(jget "$r" devices.ls-mixed-$TS.licenses)" "active 2037-06-01 00:00:00 false 4"
check "two ended licenses: expired at the later end" "$(jget "$r" devices.ls-expired2-$TS.valid_until)" "2021-03-03 00:00:00"
check "a code never activated does not count" "$(jget "$r" devices.ls-unactivated-$TS.state)" "none"
check "a device the license server has never seen: none" "$(jget "$r" devices.ls-unknown-$TS.state)/$(jget "$r" devices.ls-unknown-$TS.licenses)" "none/0"
check "each device once; blanks and non-text ignored" "$("$PHP" -r '$d=json_decode($argv[1],true)["devices"]; echo count($d);' "$r")" "8"
r=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "{\"device_ids\":$("$PHP" -r 'echo json_encode(array_map(fn($i)=>"d$i", range(1,501)));')}")
check "more than 500 at once is refused" "$r" "at most 500"
r=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d '{"device_ids":"nope"}')
check "a non-list is refused" "$r" "must be a list"

section "license_paid_email: the email a device's paid license was bought with (Sign in on new devices, 2027-01-02)"
pe_key() { sql "INSERT INTO $DB.license_keys (code, expires_at, activated_at, device_id, valid_until, revoked) VALUES ('$1', UTC_TIMESTAMP(), UTC_TIMESTAMP(), '$2', $3, $4);"; }
pe_buy() { sql "INSERT INTO $DB.license_purchases (reference, device_id, plan_id, months, amount_minor, email, status, license_code) VALUES ('ref-$1', '$2', 'm6', 6, 300000, '$3', '$4', '$1');"; }
pe_key "PE-OK-$TS" "pe-ok-$TS" "NULL" 0;           pe_buy "PE-OK-$TS" "pe-ok-$TS" " Paid.Owner@Example.com " issued
pe_key "PE-OLD-$TS" "pe-two-$TS" "NULL" 0;         pe_buy "PE-OLD-$TS" "pe-two-$TS" "old.email-$TS@example.com" issued
pe_key "PE-NEW-$TS" "pe-two-$TS" "NULL" 0;         pe_buy "PE-NEW-$TS" "pe-two-$TS" "new.email-$TS@example.com" issued
pe_key "PE-UNPROVEN-$TS" "pe-unproven-$TS" "NULL" 0; pe_buy "PE-UNPROVEN-$TS" "pe-unproven-$TS" "never.checked-$TS@example.com" issued
pe_key "PE-RESTORED-$TS" "pe-restored-$TS" "'2037-01-01 00:00:00'" 0; pe_buy "PE-RESTORED-$TS" "pe-restored-$TS" "restored-$TS@example.com" issued
pe_key "PE-ENDED-$TS" "pe-ended-$TS" "'2020-01-01 00:00:00'" 0; pe_buy "PE-ENDED-$TS" "pe-ended-$TS" "ended-$TS@example.com" issued
pe_key "PE-REV-$TS" "pe-revoked-$TS" "NULL" 1;     pe_buy "PE-REV-$TS" "pe-revoked-$TS" "revoked-$TS@example.com" issued
pe_key "PE-PEND-$TS" "pe-pending-$TS" "NULL" 0;    pe_buy "PE-PEND-$TS" "pe-pending-$TS" "pending-$TS@example.com" pending
pe_key "PE-HAND-$TS" "pe-byhand-$TS" "NULL" 0
sql "INSERT INTO $DB.license_keys (code, expires_at, device_id) VALUES ('PE-UNACT-$TS', UTC_TIMESTAMP(), 'pe-unact-$TS');"; pe_buy "PE-UNACT-$TS" "pe-unact-$TS" "unact-$TS@example.com" issued
sql "INSERT INTO $DB.license_email_codes (email, device_id, code_hash, verified_at, expires_at) VALUES ('paid.owner@example.com', 'any-device', REPEAT('a',64), UTC_TIMESTAMP(), UTC_TIMESTAMP());"
sql "INSERT INTO $DB.license_email_codes (email, device_id, code_hash, expires_at) VALUES ('never.checked-$TS@example.com', 'x', REPEAT('b',64), UTC_TIMESTAMP());"
sql "INSERT INTO $DB.license_email_codes (email, device_id, code_hash, verified_at, expires_at) VALUES ('new.email-$TS@example.com', 'x', REPEAT('c',64), UTC_TIMESTAMP(), UTC_TIMESTAMP());"
sql "INSERT INTO $DB.license_restore_codes (email, device_id, code_hash, used) VALUES ('Restored-$TS@Example.com', 'x', REPEAT('d',64), 1);"
PASK="{\"device_ids\":[\"pe-ok-$TS\",\"pe-two-$TS\",\"pe-unproven-$TS\",\"pe-restored-$TS\",\"pe-ended-$TS\",\"pe-revoked-$TS\",\"pe-pending-$TS\",\"pe-byhand-$TS\",\"pe-unact-$TS\",\"pe-unknown-$TS\",\"\",7]}"
r=$(curl -s -X POST "$LI?action=license_paid_email" -H "Content-Type: application/json" -d "$PASK")
check "license_paid_email: needs the admin secret" "$r" "Invalid or missing admin secret"
r=$(curl -s -X POST "$LI?action=license_paid_email" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "$PASK")
check "license_paid_email: answers" "$(jget "$r" success)" "true"
check "a paid license: its email, lower-cased and trimmed, proven by a code typed when paying" "$(jget "$r" devices.pe-ok-$TS.email)/$(jget "$r" devices.pe-ok-$TS.proven)" "paid.owner@example.com/true"
check "two purchases: the newest one's email" "$(jget "$r" devices.pe-two-$TS.email)/$(jget "$r" devices.pe-two-$TS.proven)" "new.email-$TS@example.com/true"
check "a code sent but never typed in: not proven" "$(jget "$r" devices.pe-unproven-$TS.email)/$(jget "$r" devices.pe-unproven-$TS.proven)" "never.checked-$TS@example.com/false"
check "proven by a restore code that was used" "$(jget "$r" devices.pe-restored-$TS.proven)" "true"
check "only devices with a current bought license are in the answer" "$("$PHP" -r '$d=json_decode($argv[1],true)["devices"]; ksort($d); echo implode(",", array_map(fn($k)=>preg_replace("/-[0-9]+$/","",$k), array_keys($d)));' "$r")" "pe-ok,pe-restored,pe-two,pe-unproven"
r=$(curl -s -X POST "$LI?action=license_paid_email" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "{\"device_ids\":[\"pe-unknown-$TS\"]}")
check "no such device: an empty answer (an object, not a list)" "$r" '"devices":{}'
r=$(curl -s -X POST "$LI?action=license_paid_email" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "{\"device_ids\":$("$PHP" -r 'echo json_encode(array_map(fn($i)=>"d$i", range(1,51)));')}")
check "more than 50 at once is refused" "$r" "at most 50"

section "free trial: a new device gets 3 hours, once"
MKA=$("$PHP" -r 'echo hash("sha256", "machine-a-'$TS'");')
MKB=$("$PHP" -r 'echo hash("sha256", "machine-b-'$TS'");')
T1="trial-dev-1-$TS"
r=$(post start_trial "{\"device_id\":\"$T1\",\"machine_key\":\"$MKA\",\"platform\":\"android\"}")
check "trial: starts" "$(jget "$r" success)/$(jget "$r" trial)/$(jget "$r" trial_hours)/$(jget "$r" resumed)" "true/true/3/false"
TT1=$(jget "$r" activation_token)
check "trial: an activation token, like activate" "${#TT1}" "64"
check "trial: ends 3 hours from now (server clock)" "$(sql "SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), valid_until) BETWEEN 178 AND 180 FROM $DB.license_keys WHERE device_id='$T1';")" "1"
check "trial: valid_until is what the key says" "$(jget "$r" valid_until)" "$(sql "SELECT valid_until FROM $DB.license_keys WHERE device_id='$T1';")"
check "DB: one TRIAL- key, bound, activated, not 'never expires'" "$(sql "SELECT CONCAT(COUNT(*),'|',MIN(code LIKE 'TRIAL-%'),'|',MIN(activated_at IS NOT NULL),'|',MIN(valid_days),'|',MIN(valid_until IS NOT NULL)) FROM $DB.license_keys WHERE device_id='$T1';")" "1|1|1|0|1"
check "DB: the trial is recorded with the machine key, platform and address" "$(sql "SELECT CONCAT(machine_hash,'|',platform,'|',ip_address) FROM $DB.license_trials WHERE device_id='$T1';")" "$MKA|android|127.0.0.1"
TCODE=$(sql "SELECT code FROM $DB.license_keys WHERE device_id='$T1';")
r=$(adm set_never_expires "{\"code\":\"$TCODE\"}"); check "set_never_expires: a free trial is refused" "$r" "free trial"
check "DB: the trial still ends" "$(sql "SELECT valid_until IS NOT NULL FROM $DB.license_keys WHERE device_id='$T1';")" "1"
v=$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TT1")
check "verify: the trial token is valid and says trial" "$(jget "$v" valid)/$(jget "$v" trial)" "true/true"
r=$(post start_trial "{\"device_id\":\"$T1\",\"machine_key\":\"$MKA\",\"platform\":\"android\"}")
check "asking again while it runs: the SAME trial (a lost answer does not lock the till out)" "$(jget "$r" success)/$(jget "$r" resumed)/$(jget "$r" valid_until)" "true/true/$(sql "SELECT valid_until FROM $DB.license_keys WHERE device_id='$T1';")"
TT1B=$(jget "$r" activation_token)
check "...with a fresh token" "$( [ "$TT1B" != "$TT1" ] && [ ${#TT1B} -eq 64 ] && echo fresh)" "fresh"
check "...the old token no longer works" "$(jget "$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TT1")" valid)" "false"
check "...the new one does" "$(jget "$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TT1B")" valid)" "true"
check "DB: still one trial key and one trial row for the device" "$(sql "SELECT (SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$T1'),(SELECT COUNT(*) FROM $DB.license_trials WHERE device_id='$T1');" | tr '\t' '|')" "1|1"
sql "UPDATE $DB.license_keys SET valid_until = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE device_id='$T1'; UPDATE $DB.license_trials SET ends_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE device_id='$T1';"
v=$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TT1B")
check "after 3 hours: verify says it is over (the app locks, as for any license)" "$(jget "$v" valid)/$(jget "$v" trial)" "false/true"
r=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=start_trial" -H "Content-Type: application/json" -d "{\"device_id\":\"$T1\",\"machine_key\":\"$MKA\",\"platform\":\"android\"}")
check "after it ended: a second trial on the device is refused (409)" "$r" "409"
r=$(post start_trial "{\"device_id\":\"$T1\",\"machine_key\":\"$MKA\",\"platform\":\"android\"}")
check "...in words, with the reason" "$(jget "$r" reason)|$(jget "$r" message)" "trial_used|This device has already used its free trial"
check "DB: nothing new was made" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$T1';")" "1"

section "free trial: refused where it must be"
LICD="trial-licensed-dev-$TS"
sql "INSERT INTO $DB.license_keys (code, expires_at, activated_at, device_id, valid_until) VALUES ('TRLIC-$TS', UTC_TIMESTAMP(), UTC_TIMESTAMP(), '$LICD', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY));"
r=$(post start_trial "{\"device_id\":\"trial-dev-reinstalled-$TS\",\"machine_key\":\"$MKA\",\"platform\":\"android\"}")
check "the same phone under a new device ID (reinstalled) is refused" "$(jget "$r" reason)|$(jget "$r" message)" "trial_used|This phone or computer has already used its free trial"
check "...and nothing was made for it" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='trial-dev-reinstalled-$TS';")" "0"
r=$(post start_trial "{\"device_id\":\"$LICD\",\"machine_key\":\"$MKB\",\"platform\":\"windows\"}")
check "a device that has held a license is refused (a trial must never replace one)" "$(jget "$r" reason)|$(jget "$r" message)" "licensed|This device has had a NexaPOS license before"
check "...and its licenses are untouched" "$(sql "SELECT COUNT(*) FROM $DB.license_keys WHERE device_id='$LICD' AND code LIKE 'TRIAL-%';")" "0"
r=$(curl -s -w " %{http_code}" -X POST "$LI?action=start_trial" -H "Content-Type: application/json" -d '{"device_id":"../etc","platform":"web"}')
check "a device ID that is not one is refused (422)" "$r" '"reason":"invalid"'
check "...422" "${r##* }" "422"
r=$(post start_trial "{\"device_id\":\"trial-dev-badkey-$TS\",\"machine_key\":\"not-a-hash\",\"platform\":\"android\"}")
check "a machine key that is not a hash is refused" "$(jget "$r" reason)" "invalid"
r=$(post start_trial '{"platform":"web"}')
check "no device ID is refused" "$(jget "$r" reason)" "invalid"
check "DB: no trial rows for the refused ones" "$(sql "SELECT COUNT(*) FROM $DB.license_trials WHERE device_id IN ('trial-dev-reinstalled-$TS','$LICD','trial-dev-badkey-$TS','../etc');")" "0"
check "an unknown platform is stored as blank, not as given" "$(jget "$(post start_trial "{\"device_id\":\"trial-dev-odd-$TS\",\"platform\":\"<b>x</b>\"}")" success)|$(sql "SELECT platform FROM $DB.license_trials WHERE device_id='trial-dev-odd-$TS';")" "true|"

section "free trial: a few per internet address per day (the web has no machine key)"
for i in 1 2 3; do
  r=$(post start_trial "{\"device_id\":\"trial-web-$i-$TS\",\"platform\":\"web\"}")
  check "web trial $i of 3 from one address: starts" "$(jget "$r" success)" "true"
done
r=$(curl -s -w " %{http_code}" -X POST "$LI?action=start_trial" -H "Content-Type: application/json" -d "{\"device_id\":\"trial-web-4-$TS\",\"platform\":\"web\"}")
check "the 4th from the same address in a day is refused (429)" "$r" '"reason":"too_many"'
check "...429" "${r##* }" "429"
check "...in words" "$r" "Too many free trials"
r=$(post start_trial "{\"device_id\":\"trial-web-1-$TS\",\"platform\":\"web\"}")
check "a device whose trial is running still gets it back over the limit (it is not a new trial)" "$(jget "$r" success)/$(jget "$r" resumed)" "true/true"
# Many shops share one mobile-network address: a phone or PC (which has a hardware ID) is not held back by the web's limit.
for i in $(seq 1 20); do
  r=$(post start_trial "{\"device_id\":\"trial-keyed-$i-$TS\",\"machine_key\":\"$(printf '%016x%048x' "$TS" "$i")\",\"platform\":\"android\"}")
  if [ "$i" = 1 ]; then check "a phone from the same address still starts its trial after the web's 3" "$(jget "$r" success)" "true"; fi
done
check "...and so do 19 more phones or PCs that day (shared mobile addresses)" "$(sql "SELECT COUNT(*) FROM $DB.license_trials WHERE ip_address='127.0.0.1' AND machine_hash IS NOT NULL;")" "20"
r=$(curl -s -w " %{http_code}" -X POST "$LI?action=start_trial" -H "Content-Type: application/json" -d "{\"device_id\":\"trial-keyed-21-$TS\",\"machine_key\":\"$(printf '%016x%048x' "$TS" 21)\",\"platform\":\"android\"}")
check "the 21st phone or PC from one address in a day is refused (only a script gets there)" "$r" '"reason":"too_many"'
check "...429" "${r##* }" "429"
r=$(curl -s -w " %{http_code}" -X POST "$LI?action=start_trial" -H "Content-Type: application/json" -d "{\"device_id\":\"trial-web-6-$TS\",\"platform\":\"web\"}")
check "the web's limit is still its own (4th web trial still refused)" "${r##* }" "429"
sql "UPDATE $DB.license_trials SET started_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE ip_address='127.0.0.1';"
r=$(post start_trial "{\"device_id\":\"trial-web-5-$TS\",\"platform\":\"web\"}")
check "a day later the address may start trials again" "$(jget "$r" success)" "true"

section "free trial: what the sync server and the vendor see"
T2="trial-dev-2-$TS"
r=$(post start_trial "{\"device_id\":\"$T2\",\"machine_key\":\"$MKB\",\"platform\":\"windows\"}")
check "another device, another machine: its own trial" "$(jget "$r" success)" "true"
T2UNTIL=$(jget "$r" valid_until)
ASK="{\"device_ids\":[\"$T1\",\"$T2\",\"$LICD\"]}"
r=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "$ASK")
check "license_status: a running trial is 'trial', until its end" "$(jget "$r" devices.$T2.state) $(jget "$r" devices.$T2.valid_until) $(jget "$r" devices.$T2.never_expires) $(jget "$r" devices.$T2.licenses)" "trial $T2UNTIL false 1"
check "license_status: an ended trial is no license at all (not 'expired')" "$(jget "$r" devices.$T1.state)/$(jget "$r" devices.$T1.licenses)" "none/0"
check "license_status: a paying device is unchanged" "$(jget "$r" devices.$LICD.state)" "active"
sql "INSERT INTO $DB.license_keys (code, expires_at, activated_at, device_id, valid_until) VALUES ('TRPAID-$TS', UTC_TIMESTAMP(), UTC_TIMESTAMP(), '$T2', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 DAY));"
r=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "$ASK")
check "license_status: a real license beside a running trial counts (active, its own end)" "$(jget "$r" devices.$T2.state) $(jget "$r" devices.$T2.licenses)" "active 2"
sql "DELETE FROM $DB.license_keys WHERE code='TRPAID-$TS';"
sql "UPDATE $DB.license_keys SET revoked = 1 WHERE device_id='trial-web-2-$TS';"
r=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "{\"device_ids\":[\"trial-web-2-$TS\"]}")
check "license_status: a revoked trial is no license at all" "$(jget "$r" devices.trial-web-2-$TS.state)" "none"
l=$(curl -s "$LI?action=list_licenses" -H "X-Admin-Secret: $SECRET")
T2CODE=$(sql "SELECT code FROM $DB.license_keys WHERE device_id='$T2';")
check "list_licenses: a trial key says so" "$("$PHP" -r '$l=json_decode($argv[1],true)["licenses"]; foreach($l as $k){ if($k["code"]===$argv[2]){ echo $k["status"],"|",json_encode($k["trial"]),"|",array_key_exists("id",$k)?"id":"noid"; } }' "$l" "$T2CODE")" "trial|true|noid"
check "list_licenses: a bought key does not" "$("$PHP" -r '$l=json_decode($argv[1],true)["licenses"]; foreach($l as $k){ if($k["code"]===$argv[2]){ echo $k["status"],"|",json_encode($k["trial"]); } }' "$l" "$CODE2")" "|false"

section "free trial: buying during the trial"
r=$(post checkout_start "{\"device_id\":\"$T2\",\"plan_id\":\"m3\",\"email\":\"trial-buyer@example.com\"}"); TREF=$(jget "$r" reference)
check "a trial device can start a purchase" "$(jget "$r" success)" "true"
fake set "{\"reference\":\"$TREF\",\"status\":\"success\"}"
r=$(post checkout_status "{\"reference\":\"$TREF\",\"device_id\":\"$T2\"}")
TCODE=$(jget "$r" code)
check "paid: a real license is issued" "$(jget "$r" status)/${#TCODE}" "issued/10"
check "paid: it starts when the trial ends (the trial hours are not lost)" "$(sql "SELECT valid_until = DATE_ADD('$T2UNTIL', INTERVAL 3 MONTH) FROM $DB.license_keys WHERE code='$TCODE';")" "1"
act=$(post activate "{\"code\":\"$TCODE\",\"device_id\":\"$T2\"}")
TT2=$(jget "$act" activation_token)
check "the app activates it as usual" "$(jget "$act" success)" "true"
v=$(curl -s -X POST "$LI?action=verify" -H "Authorization: Bearer $TT2")
check "verify: the bought license is not a trial" "$(jget "$v" valid)/$(jget "$v" trial)" "true/false"
r=$(curl -s -X POST "$LI?action=license_status" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "{\"device_ids\":[\"$T2\"]}")
check "license_status: now active" "$(jget "$r" devices.$T2.state)" "active"
T2NEW="trial-dev-2-moved-$TS"
r=$(adm transfer_license "{\"from_device_id\":\"$T2\",\"new_device_id\":\"$T2NEW\"}")
check "moving the device's licenses moves the bought one" "$r" "$TCODE"
check_not "...but never the free trial" "$r" "TRIAL-"
check "DB: the trial key stayed on the device that had it" "$(sql "SELECT device_id FROM $DB.license_keys WHERE code='$T2CODE';")" "$T2"
r=$(post start_trial "{\"device_id\":\"$T2NEW\",\"platform\":\"windows\"}")
check "the device the license moved to cannot start a trial (it holds a license)" "$(jget "$r" reason)" "licensed"

section "confirm your email: a 4-digit code before paying (app 2.1.8)"
REQFLAG="$LIC/config/require_email_code.flag"
rm -f "$REQFLAG"
ecode() { jget "$(mail_last "$1")" text | grep -o 'code is: [0-9]*' | grep -o '[0-9]*'; }   # the digits in the last mail to $1
EDEV="dev-emailcheck-$TS"
r=$(post checkout_email_code '{"device_id":"bad id","email":"a@b.co"}');           check "send: a bad device id is refused" "$r" "device_id is required"
r=$(post checkout_email_code "{\"device_id\":\"$EDEV\",\"email\":\"not-an-email\"}"); check "send: a bad email is refused" "$r" "valid email"
check "send: nothing is mailed for a refused request" "$(mail_count not-an-email)" "0"
r=$(post checkout_email_code "{\"device_id\":\"$EDEV\",\"email\":\" Check@Example.com \"}")
check "send: succeeds" "$(jget "$r" success)/$(jget "$r" confirmed)" "true/false"
check "send: names the (lower-cased) address it mailed" "$(jget "$r" message)" "check@example.com"
EC1=$(ecode check@example.com)
check "send: a 4-digit code is emailed" "${#EC1}" "4"
check "send: the subject carries the code" "$(jget "$(mail_last check@example.com)" subject)" "$EC1"
check "send: an HTML version is sent" "$(jget "$(mail_last check@example.com)" html)" "Confirm your email"
EH=$(jget "$(mail_last check@example.com)" html)
check "send: ...the glass look: a whole page with the code in its own tile" "$EH" ">$EC1</td>"
check "send: ...a solid colour under the see-through card (Outlook)" "$EH" 'bgcolor="#181b38"'
check "send: ...the blur only where the app can do it" "$EH" "@supports ((-webkit-backdrop-filter"
check "send: ...the preview line carries the code" "$EH" "Your code is $EC1."
check "send: ...the text version is unchanged" "$(jget "$(mail_last check@example.com)" text)" "Type it into NexaPOS to confirm this is your email, then you can pay."
check_not "send: the response never carries the code" "$r" "\"$EC1\""
check "DB: only a 64-character hash of the code is stored" "$(sql "SELECT LENGTH(code_hash), code_hash = '$EC1' FROM $DB.license_email_codes WHERE device_id='$EDEV';" | tr '\t' ' ')" "64 0"
WRONG=$([ "$EC1" = "1111" ] && echo 2222 || echo 1111)
r=$(post checkout_email_verify "{\"device_id\":\"$EDEV\",\"email\":\"check@example.com\",\"code\":\"$WRONG\"}")
check "verify: a wrong code is refused" "$r" "not right"
r=$(post checkout_email_verify "{\"device_id\":\"$EDEV\",\"email\":\"check@example.com\",\"code\":\"12\"}")
check "verify: too few digits is refused" "$r" "4-digit code"
r=$(post checkout_email_verify "{\"device_id\":\"other-$EDEV\",\"email\":\"check@example.com\",\"code\":\"$EC1\"}")
check "verify: the right code from ANOTHER device is refused" "$r" "not right"
r=$(post checkout_email_verify "{\"device_id\":\"$EDEV\",\"email\":\"CHECK@example.com\",\"code\":\"${EC1:0:2} ${EC1:2:2}\"}")
check "verify: the right code (any case, with a space) confirms the email" "$(jget "$r" success)/$(jget "$r" confirmed)" "true/true"
check "DB: verified_at is set" "$(sql "SELECT verified_at IS NOT NULL FROM $DB.license_email_codes WHERE device_id='$EDEV';")" "1"
r=$(post checkout_email_verify "{\"device_id\":\"$EDEV\",\"email\":\"check@example.com\",\"code\":\"$EC1\"}")
check "verify: a code works only once" "$r" "not right"
N=$(mail_count check@example.com)
r=$(post checkout_email_code "{\"device_id\":\"$EDEV\",\"email\":\"check@example.com\"}")
check "send again on the same device: already confirmed, no new code" "$(jget "$r" success)/$(jget "$r" confirmed)" "true/true"
check "...and no second email" "$(mail_count check@example.com)" "$N"

EDEV2="dev-emailcheck2-$TS"
post checkout_email_code "{\"device_id\":\"$EDEV2\",\"email\":\"second@example.com\"}" >/dev/null; OLDC=$(ecode second@example.com)
post checkout_email_code "{\"device_id\":\"$EDEV2\",\"email\":\"second@example.com\"}" >/dev/null; NEWC=$(ecode second@example.com)
if [ "$OLDC" != "$NEWC" ]; then
  r=$(post checkout_email_verify "{\"device_id\":\"$EDEV2\",\"email\":\"second@example.com\",\"code\":\"$OLDC\"}")
  check "a newer code cancels the earlier one" "$r" "not right"
else
  check "a newer code cancels the earlier one (same digits by chance - skipped)" "x" "x"
fi
W2=$([ "$NEWC" = "1111" ] && echo 2222 || echo 1111)
for i in 1 2 3 4; do post checkout_email_verify "{\"device_id\":\"$EDEV2\",\"email\":\"second@example.com\",\"code\":\"$W2\"}" >/dev/null; done
r=$(post checkout_email_verify "{\"device_id\":\"$EDEV2\",\"email\":\"second@example.com\",\"code\":\"$NEWC\"}")
check "after 5 tries even the right code is refused" "$r" "Too many wrong codes"
r=$(post checkout_email_code "{\"device_id\":\"$EDEV2\",\"email\":\"second@example.com\"}")
check "a 3rd code in the hour is still sent" "$(jget "$r" success)" "true"
r=$(post checkout_email_code "{\"device_id\":\"$EDEV2\",\"email\":\"second@example.com\"}")
check "a 4th code in the hour is refused (3 per email per hour)" "$r" "Too many codes"
# (security check 2026-12-30) and at most 10 codes a day per email: 9 earlier today still lets one more through, 10 do not
EDEVD="dev-emailcheck-day-$TS"
for i in 1 2 3 4 5 6 7 8 9; do sql "INSERT INTO $DB.license_email_codes (email, device_id, code_hash, created_at, expires_at) VALUES ('daily@example.com', 'dev-old-$i-$TS', REPEAT('0', 64), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 3 HOUR), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 165 MINUTE));"; done
r=$(post checkout_email_code "{\"device_id\":\"$EDEVD\",\"email\":\"daily@example.com\"}")
check "the 10th code of the day for one email is still sent" "$(jget "$r" success)" "true"
# (moved back and without an address, so the later checks' per-address and per-device limits see none of these)
sql "UPDATE $DB.license_email_codes SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR), ip_address = NULL WHERE email='daily@example.com';"
r=$(post checkout_email_code "{\"device_id\":\"$EDEVD\",\"email\":\"daily@example.com\"}")
check "an 11th code in a day for one email is refused (10 per email per day)" "$r" "Too many codes were asked for this email today"
check "...and it was not stored" "$(sql "SELECT COUNT(*) FROM $DB.license_email_codes WHERE email='daily@example.com';")" "10"
sql "UPDATE $DB.license_email_codes SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE email='daily@example.com';"
r=$(post checkout_email_code "{\"device_id\":\"$EDEVD\",\"email\":\"daily@example.com\"}")
check "codes are sent again once the day has passed" "$(jget "$r" success)" "true"
sql "UPDATE $DB.license_email_codes SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR), ip_address = NULL WHERE email='daily@example.com';"

EDEV3="dev-emailcheck3-$TS"
post checkout_email_code "{\"device_id\":\"$EDEV3\",\"email\":\"late@example.com\"}" >/dev/null; LC=$(ecode late@example.com)
sql "UPDATE $DB.license_email_codes SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE device_id='$EDEV3';"
r=$(post checkout_email_verify "{\"device_id\":\"$EDEV3\",\"email\":\"late@example.com\",\"code\":\"$LC\"}")
check "an expired code is refused" "$r" "not right"

fake mode '{"mail_500":true}'
r=$(post checkout_email_code "{\"device_id\":\"$EDEV3\",\"email\":\"bounce@example.com\"}")
fake mode '{"mail_500":false}'
check "mail service down: a clear message" "$r" "could not be emailed"
check "...and the unsent code does not count against the customer" "$(sql "SELECT COUNT(*) FROM $DB.license_email_codes WHERE email='bounce@example.com';")" "0"

# Old apps (no code step) keep working until the vendor switches the requirement on.
r=$(post checkout_start "{\"device_id\":\"$EDEV3\",\"plan_id\":\"m3\",\"email\":\"late@example.com\"}")
check "switch OFF: an unconfirmed email can still start a payment (apps before 2.1.8)" "$(jget "$r" success)" "true"
echo on > "$REQFLAG"
r=$(post checkout_start "{\"device_id\":\"$EDEV2\",\"plan_id\":\"m3\",\"email\":\"second@example.com\"}")
check "switch ON: an unconfirmed email cannot start a payment" "$(jget "$r" email_code_required)" "true"
check "switch ON: ...nothing was recorded" "$(sql "SELECT COUNT(*) FROM $DB.license_purchases WHERE device_id='$EDEV2';")" "0"
r=$(post checkout_start "{\"device_id\":\"other-$EDEV\",\"plan_id\":\"m3\",\"email\":\"check@example.com\"}")
check "switch ON: an email confirmed on ANOTHER device does not count" "$(jget "$r" email_code_required)" "true"
r=$(post checkout_start "{\"device_id\":\"$EDEV\",\"plan_id\":\"m3\",\"email\":\"Check@Example.com\"}")
check "switch ON: the confirmed email on its own device starts the payment" "$(jget "$r" success)" "true"
sql "UPDATE $DB.license_email_codes SET verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE device_id='$EDEV';"
r=$(post checkout_start "{\"device_id\":\"$EDEV\",\"plan_id\":\"m6\",\"email\":\"check@example.com\"}")
check "switch ON: a confirmation older than a day must be done again" "$(jget "$r" email_code_required)" "true"
rm -f "$REQFLAG"

section "website email check: nexapos.cc shows the downloads only after a 4-digit code (2026-12-13)"
sql "DELETE FROM $DB.lead_attempts; UPDATE $DB.license_email_codes SET ip_address='10.9.9.9' WHERE ip_address='127.0.0.1';"
BID="browserA${TS}xyz"; BID2="browserB${TS}xyz"; BID3="browserC${TS}xyz"
SEMAIL="site-$TS@example.com"
lead() { post register_lead "{\"name\":\"Ann\",\"email\":\"$1\",\"business_name\":\"Ann Shop\",\"phone\":\"0712345678\",\"browser_id\":\"$2\",\"code\":\"$3\"}"; }
r=$(post register_lead "{\"name\":\"Ann\",\"email\":\"$SEMAIL\",\"phone\":\"0712345678\"}")
check "register without a code (old page): refused, the page is told to ask for the code" "$(jget "$r" email_code_required)" "true"
check "...nothing was registered" "$(sql "SELECT COUNT(*) FROM $DB.leads WHERE email='$SEMAIL';")" "0"
check "...and no welcome email" "$(mail_count "$SEMAIL")" "0"
r=$(post site_email_code "{\"browser_id\":\"short\",\"email\":\"$SEMAIL\",\"purpose\":\"register\"}")
check "send: a bad browser id is refused" "$r" "Reload the page"
r=$(post site_email_code "{\"browser_id\":\"$BID\",\"email\":\"not-an-email\",\"purpose\":\"register\"}")
check "send: a bad email is refused" "$r" "valid email"
r=$(post site_email_code "{\"browser_id\":\"$BID\",\"email\":\"$SEMAIL\",\"purpose\":\"register\"}")
check "send (register): a code is emailed" "$(jget "$r" success)/$(jget "$r" confirmed)" "true/false"
SC=$(ecode "$SEMAIL")
check "send: 4 digits" "${#SC}" "4"
check "send: the email says to type it on the website" "$(jget "$(mail_last "$SEMAIL")" text)" "Type it on nexapos.cc"
check "send: ...in the HTML too" "$(jget "$(mail_last "$SEMAIL")" html)" "on nexapos.cc"
check_not "send: the response never carries the code" "$r" "\"$SC\""
check "DB: stored under site- + the browser id" "$(sql "SELECT COUNT(*) FROM $DB.license_email_codes WHERE device_id='site-$BID';")" "1"
WS=$([ "$SC" = "1111" ] && echo 2222 || echo 1111)
r=$(lead "$SEMAIL" "$BID" "$WS")
check "register with a wrong code: refused" "$r" "not right"
check "...and the page keeps the code step" "$(jget "$r" email_code_required)" "true"
check "...nothing registered" "$(sql "SELECT COUNT(*) FROM $DB.leads WHERE email='$SEMAIL';")" "0"
r=$(lead "$SEMAIL" "$BID2" "$SC")
check "register with the right code but from ANOTHER browser: refused" "$r" "not right"
r=$(lead "$SEMAIL" "$BID" "$SC")
check "register with the right code: registered" "$(jget "$r" success)/$(jget "$r" already_registered)" "true/"
check "DB: the lead is saved once" "$(sql "SELECT COUNT(*) FROM $DB.leads WHERE email='$SEMAIL';")" "1"
check "the welcome email is sent" "$(jget "$(mail_last "$SEMAIL")" subject)" "Welcome to NexaPOS"
WH=$(jget "$(mail_last "$SEMAIL")" html)
check "...in the glass look" "$WH" "Next steps"; check "...its button goes to nexapos.cc" "$WH" 'href="https://nexapos.cc/#get-started"'
check "...the text too" "$(jget "$(mail_last "$SEMAIL")" text)" "https://nexapos.cc/#get-started"
check_not "...never the old GitHub site" "$WH$(jget "$(mail_last "$SEMAIL")" text)" "keswift254.github.io"
N=$(mail_count "$SEMAIL")
r=$(lead "$SEMAIL" "$BID" "")
check "register again in the same browser today (no code): just the downloads" "$(jget "$r" success)/$(jget "$r" already_registered)" "true/true"
check "...no second welcome email" "$(mail_count "$SEMAIL")" "$N"
r=$(lead "$SEMAIL" "$BID3" "")
check "the same email from a new browser needs its own code" "$(jget "$r" email_code_required)" "true"
r=$(post site_email_code "{\"browser_id\":\"$BID\",\"email\":\"$SEMAIL\",\"purpose\":\"register\"}")
check "asking again in the confirmed browser: no new code needed" "$(jget "$r" confirmed)" "true"
check "...and no email" "$(mail_count "$SEMAIL")" "$N"

# Already registered? (lookup)
r=$(post site_email_code "{\"browser_id\":\"$BID3\",\"email\":\"nobody-$TS@example.com\",\"purpose\":\"lookup\"}")
check "lookup: an email not on file is told so" "$r" "don't have that email"
check "...and no code is mailed to it" "$(mail_count "nobody-$TS@example.com")" "0"
r=$(post check_lead "{\"email\":\"$SEMAIL\",\"browser_id\":\"$BID3\"}")
check "lookup without a code: refused (nobody can test emails without the inbox)" "$(jget "$r" email_code_required)" "true"
r=$(post check_lead "{\"email\":\"$SEMAIL\"}")
check "lookup from the old page (no browser id): refused" "$(jget "$r" email_code_required)" "true"
r=$(post site_email_code "{\"browser_id\":\"$BID3\",\"email\":\"$SEMAIL\",\"purpose\":\"lookup\"}")
check "lookup: a code is emailed for a registered email" "$(jget "$r" success)/$(jget "$r" confirmed)" "true/false"
LC2=$(ecode "$SEMAIL")
r=$(post check_lead "{\"email\":\"$SEMAIL\",\"browser_id\":\"$BID3\",\"code\":\"$LC2\"}")
check "lookup with the right code: the downloads" "$(jget "$r" success)" "true"
r=$(post check_lead "{\"email\":\"$SEMAIL\",\"browser_id\":\"$BID3\"}")
check "lookup again in that browser today: no code needed" "$(jget "$r" success)" "true"
r=$(post check_lead "{\"email\":\"check@example.com\",\"browser_id\":\"$EDEV\"}")
check "an email confirmed in the APP does not count on the website" "$(jget "$r" email_code_required)" "true"
r=$(post checkout_start "{\"device_id\":\"site-$BID\",\"plan_id\":\"m3\",\"email\":\"$SEMAIL\"}")
check "(switch OFF) a website confirmation is not an app device either - nothing special happens" "$(jget "$r" success)" "true"
echo on > "$REQFLAG"
r=$(post checkout_start "{\"device_id\":\"dev-site-x-$TS\",\"plan_id\":\"m3\",\"email\":\"$SEMAIL\"}")
check "switch ON: a website confirmation does not let an app device pay unconfirmed" "$(jget "$r" email_code_required)" "true"
rm -f "$REQFLAG"
for i in 1 2 3 4 5 6; do r=$(post site_email_code "{\"browser_id\":\"$BID2\",\"email\":\"nobody2-$TS@example.com\",\"purpose\":\"lookup\"}"); done
check "lookups are limited per connection (5 an hour, shared with registrations)" "$r" "Too many attempts"

section "signed releases: set_latest_version stores the signature, latest_version serves it"
SIG='OS+ifipPSr5nQzJYDfvd5KlR79MYveX+//57K8Rhf1rsNtk3O7e3vtdQ8l14r/vEjn6KbWhvFN/XkGkqIyPoCQ=='
H64=ab220a797bdad6b1b37c7cfcdf5129ac93a42a4c13cd9b28f57d69bf57b37d5a
pub() { curl -s -X POST "$LI?action=set_latest_version" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d "$1"; }
r=$(pub "{\"version\":\"2.1.8\",\"windows_installer_url\":\"https://x.example/s.exe\",\"windows_installer_sha256\":\"$H64\",\"android_url\":\"https://x.example/a.apk\",\"release_signature\":\"$SIG\"}")
check "publish with a signature" "$r" '"success":true'
r=$(curl -s "$LI?action=latest_version")
check "latest_version serves the signature unchanged" "$(jget "$r" release_signature)" "$SIG"
check "...with the release" "$(jget "$r" version)" "2.1.8"
r=$(pub "{\"version\":\"2.1.8\",\"windows_installer_url\":\"https://x.example/s.exe\",\"windows_installer_sha256\":\"$H64\",\"android_url\":\"https://x.example/a.apk\",\"release_signature\":\"abc\"}")
check "a signature that is not 64 bytes is refused" "$r" "64-byte signature"
r=$(pub "{\"version\":\"2.1.8\",\"windows_installer_url\":\"https://x.example/s.exe\\nandroid_url=y\",\"windows_installer_sha256\":\"$H64\",\"android_url\":\"https://x.example/a.apk\",\"release_signature\":\"$SIG\"}")
check "a line break inside a signed value is refused" "$r" "line breaks"
r=$(pub "{\"version\":\"2.1.8\",\"windows_installer_url\":\"https://x.example/s.exe\",\"windows_installer_sha256\":\"$H64\",\"android_url\":\"https://x.example/a.apk\"}")
check "publishing without a signature still works (the app decides)" "$r" '"success":true'
check "...and clears the old signature" "$(jget "$(curl -s "$LI?action=latest_version")" release_signature)" ""
r=$(curl -s -X POST "$LI?action=set_latest_version" -H "Content-Type: application/json" -d '{"version":"9.9.9"}')
check "publishing still needs the admin secret" "$r" "admin secret"

section "nothing else broke"
issue=$(curl -s -X POST "$LI?action=issue" -H "X-Admin-Secret: $SECRET" -H "Content-Type: application/json" -d '{"license_duration_days":30}')
check "the vendor's manual issue still works" "$issue" '"success":true'
check "health still works" "$(curl -s "$LI?action=health")" '"service":"nexapos_license"'
# (security check 2026-12-30) and names no database host
check "health names no database host" "$(curl -s "$LI?action=health" | grep -c db_host)" "0"

echo
echo "RESULT: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
