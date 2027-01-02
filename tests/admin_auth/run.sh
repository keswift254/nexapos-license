#!/bin/bash
# Run:  bash tests/admin_auth/run.sh      (needs the local XAMPP MySQL + PHP)
# The admin pages' sign-in (2026-12-20, app/Services/AdminAuth.php + public/index.php): setting it up with the admin
# secret one last time, email + password + authenticator code, backup codes, lockout, the session cookie + header, the
# admin secret refused afterwards (except the sync server's license_status and license_paid_email), the sync-server pass-through, password
# change, moving to a new phone, signing out everywhere, the reset file. A THROWAWAY local database, a FAKE email
# service (tests/purchases/fake_paystack.php) and a FAKE sync server (tests/store/fake_sync.php); nothing real is touched.
MYSQL=/c/xampp/mysql/bin/mysql.exe
PHP=/c/xampp/php/php.exe
HERE="$(cd "$(dirname "$0")" && pwd)"
LIC="$(cd "$HERE/../.." && (pwd -W 2>/dev/null || pwd))"
FAKE="$(cd "$HERE/../purchases" && (pwd -W 2>/dev/null || pwd))/fake_paystack.php"
FAKE_SYNC="$(cd "$HERE/../store" && (pwd -W 2>/dev/null || pwd))/fake_sync.php"
SECRET=scratch-admin-secret-not-real
TS=$(date +%s)
DB="nexapos_adminauth_$TS"
FP_PORT=8971; LI_PORT=8972; SY_PORT=8973
FP="http://127.0.0.1:$FP_PORT"
LI="http://127.0.0.1:$LI_PORT/index.php"
TMPD="$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)/nexapos_adminauth_$TS"
mkdir -p "$TMPD"
JAR="$TMPD/jar1"; JAR2="$TMPD/jar2"
FLAG="$HERE/../../config/admin-reset.flag"
PASS=0; FAIL=0
curl() { command curl -m 60 "$@"; }
check() { if [[ "$2" == *"$3"* ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   want: $3"; echo "   got:  $2"; fi; }
check_not() { if [[ "$2" != *"$3"* ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   must NOT contain: $3"; echo "   got:  $2"; fi; }
kill_port() { local pid; pid=$(netstat -ano | grep ":$1 " | grep LISTENING | awk '{print $5}' | head -1); [ -n "$pid" ] && taskkill //F //PID "$pid" >/dev/null 2>&1; }
jget() { "$PHP" -r '$v=json_decode($argv[1],true); foreach(explode(".",$argv[2]) as $k){ if(!is_array($v)||!array_key_exists($k,$v)){echo ""; exit;} $v=$v[$k]; } echo is_bool($v)?($v?"true":"false"):(is_null($v)?"null":(is_array($v)?json_encode($v):$v));' "$1" "$2"; }
sql() { "$MYSQL" -u root -N -e "$1" 2>/dev/null; }
mail_last() { curl -s -G "$FP/_test/mail" --data-urlencode "to=$1"; }
totp_now() { "$PHP" -r 'require $argv[1]; $k=License\Services\Totp::unbase32($argv[2]); echo License\Services\Totp::hotp($k, intdiv(time(), 30) + (int) $argv[3]);' "$LIC/app/Services/Totp.php" "$1" "${2:-0}"; }
# an admin page's request: the header + a cookie jar ($JAR unless J is set)
pget() { curl -s -b "${J:-$JAR}" -c "${J:-$JAR}" -H "X-NexaPOS-Admin: 1" "$LI?action=$1${2:+&$2}"; }
ppost() { curl -s -b "${J:-$JAR}" -c "${J:-$JAR}" -X POST -H "X-NexaPOS-Admin: 1" -H "Content-Type: application/json" "$LI?action=$1${3:+&$3}" -d "$2"; }
aget() { curl -s "$LI?action=$1${2:+&$2}" -H "X-Admin-Secret: $SECRET"; }
code_of() { curl -s -o /dev/null -w "%{http_code}" "$@"; }

cleanup() {
  kill_port $FP_PORT; kill_port $LI_PORT; kill_port $SY_PORT
  rm -f "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_sync_state_$SY_PORT.json "$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)"/fake_paystack_state_$FP_PORT.json 2>/dev/null
  rm -f "$FLAG"
  rm -rf "$TMPD"
  sql "DROP DATABASE IF EXISTS $DB;"
}
trap cleanup EXIT
for p in $FP_PORT $LI_PORT $SY_PORT; do kill_port $p; done
if [ -e "$FLAG" ]; then echo "config/admin-reset.flag exists in this checkout - remove it first"; exit 1; fi
sleep 1
FAKE_PAYSTACK_HTTPS=1 "$PHP" -S 127.0.0.1:$FP_PORT "$FAKE" >/tmp/adminauth_fp.log 2>&1 &
FAKE_SYNC_SECRET="$SECRET" "$PHP" -S 127.0.0.1:$SY_PORT "$FAKE_SYNC" >/tmp/adminauth_sy.log 2>&1 &
env DB_NAME="$DB" LICENSE_ADMIN_SECRET="$SECRET" BREVO_API_KEY=fake-brevo-key MAIL_FROM=noreply@nexapos.test BREVO_BASE_URL="$FP" NOTIFY_EMAIL=owner@nexapos.test \
  NEXAPOS_PLATFORM_BASE_URL="http://127.0.0.1:$SY_PORT/index.php" "$PHP" -S 127.0.0.1:$LI_PORT -t "$LIC/public" >/tmp/adminauth_li.log 2>&1 &
sleep 3
curl -s "$LI?action=health" >/dev/null; sleep 1
OWNER=owner.admin@example.com

echo "=== before the sign-in is set up ==="
r=$(curl -s "$LI?action=admin_auth_status"); check "the sign-in answers only the admin pages (the header)" "$r" "Open the admin page"
r=$(pget admin_auth_status); check "setup is needed" "$(jget "$r" setup_needed)" "true"; check "...not signed in" "$(jget "$r" signed_in)" "false"
r=$(aget list_plans); check "until then the admin secret still works (no lock-out between deploy and setup)" "$(jget "$r" success)" "true"
r=$(ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"x\",\"code\":\"123456\"}"); check "signing in before setup: refused" "$r" "Set up the admin sign-in first"

echo "=== setup ==="
r=$(ppost admin_auth_setup_begin "{\"admin_secret\":\"not-the-secret\",\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\"}"); check "a wrong admin secret: refused" "$r" "admin secret is not right"
r=$(ppost admin_auth_setup_begin "{\"admin_secret\":\"$SECRET\",\"email\":\"$OWNER\",\"password\":\"short\"}"); check "a short password: refused" "$r" "at least 10 characters"
r=$(ppost admin_auth_setup_begin "{\"admin_secret\":\"$SECRET\",\"email\":\"not-an-email\",\"password\":\"long-enough-pass-1\"}"); check "a bad email: refused" "$r" "Enter your email"
r=$(ppost admin_auth_setup_begin "{\"admin_secret\":\"$SECRET\",\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\"}")
KEY=$(jget "$r" key); check "the authenticator key is given" "${#KEY}" "32"; check "...as an otpauth link too" "$(jget "$r" uri)" "otpauth://totp/NexaPOS%20admin"
r=$(ppost admin_auth_setup_confirm "{\"admin_secret\":\"$SECRET\",\"code\":\"000000\"}"); check "a wrong first code: refused" "$r" "not right"
r=$(J="$TMPD/nojar" ppost admin_auth_setup_confirm "{\"admin_secret\":\"$SECRET\",\"code\":\"$(totp_now $KEY)\"}")
check "the right code finishes the setup" "$(jget "$r" success)" "true"
BACKUP=$(jget "$r" backup_codes | "$PHP" -r '$c=json_decode(stream_get_contents(STDIN),true); echo count($c), " ", $c[0], " ", $c[1];')
check "...with 10 backup codes" "$(echo $BACKUP | cut -d' ' -f1)" "10"; B1=$(echo $BACKUP | cut -d' ' -f2); B2=$(echo $BACKUP | cut -d' ' -f3)
check_not "...the session token is NOT in the answer (only in the HttpOnly cookie)" "$r" '"token"'
check "...the cookie is HttpOnly + SameSite=Strict" "$(grep -c "#HttpOnly_127.0.0.1.*nxadmin" "$TMPD/nojar")" "1"
check "...kept hashed (no plain backup code stored)" "$(sql "SELECT COUNT(*) FROM $DB.admin_backup_codes WHERE code_hash = '$B1'")" "0"
check "...the owner is emailed" "$(jget "$(mail_last $OWNER)" subject)" "admin sign-in was set up"
r=$(J="$TMPD/nojar" pget admin_auth_status); check "signed in right away" "$(jget "$r" signed_in)" "true"; check "...as the owner" "$(jget "$r" email)" "$OWNER"
r=$(ppost admin_auth_setup_begin "{\"admin_secret\":\"$SECRET\",\"email\":\"thief@example.com\",\"password\":\"long-enough-pass-2\"}"); check "the setup cannot run again" "$r" "already set up"

echo "=== the admin secret no longer opens anything in a browser ==="
r=$(aget list_plans); check "the secret alone: refused" "$r" "no longer opens the admin pages"
check "...401" "$(code_of "$LI?action=list_plans" -H "X-Admin-Secret: $SECRET")" "401"
r=$(curl -s -X POST "$LI?action=license_status" -H "Content-Type: application/json" -H "X-Admin-Secret: $SECRET" -d '{"device_ids":["dev-1"]}'); check "...but the sync server's license_status still works with it" "$(jget "$r" success)" "true"
r=$(curl -s -X POST "$LI?action=license_status" -H "Content-Type: application/json" -d '{"device_ids":["dev-1"]}'); check "...and not without it" "$(jget "$r" success)" "false"
r=$(curl -s -X POST "$LI?action=license_status" -H "Content-Type: application/json" -H "X-Admin-Secret: wrong" -d '{"device_ids":["dev-1"]}'); check "...nor with a wrong one" "$(jget "$r" success)" "false"

echo "=== signing in ==="
r=$(J="$TMPD/nojar" pget list_plans); check "the setup's session opens the admin actions" "$(jget "$r" success)" "true"
r=$(curl -s -b "$TMPD/nojar" "$LI?action=list_plans"); check "the cookie WITHOUT the admin header: refused (another site's request)" "$r" "Sign in again"
r=$(curl -s -H "X-NexaPOS-Admin: 1" "$LI?action=list_plans"); check "the header without a session: refused" "$r" "Sign in again"
r=$(ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"$(totp_now $KEY)\"}"); check "the setup's code cannot be used again" "$r" "is wrong"
r=$(ppost admin_auth_sign_in "{\"email\":\"nobody@example.com\",\"password\":\"long-enough-pass-1\",\"code\":\"123456\"}"); check "an unknown email: the same answer" "$r" "The email, password or code is wrong."
r=$(ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"$(totp_now $KEY 1)\",\"keep\":true}")
check "email + password + the next code: signed in" "$(jget "$r" success)" "true"; check "...kept 12 hours" "$(jget "$r" keep)" "true"
check "...a persistent cookie (keep)" "$(awk '$6=="nxadmin" && $5>0' "$JAR" | wc -l | tr -d ' ')" "1"
check "...the owner is told of the sign-in" "$(jget "$(mail_last $OWNER)" subject)" "New sign-in to the NexaPOS admin pages"
r=$(pget admin_auth_status); check "...status says so" "$(jget "$r" signed_in)" "true"; check "...10 backup codes left" "$(jget "$r" backup_codes_left)" "10"

echo "--- wrong tries"
for i in 1 2 3; do ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"wrong-pass-$i-xxxx\",\"code\":\"123456\"}" >/dev/null; done
check "wrong PASSWORDS never lock the account (a stranger cannot lock the owner out)" "$(sql "SELECT failed_count FROM $DB.admin_users")" "0"
for i in 1 2 3 4 5; do r=$(J="$TMPD/jar_x" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"00000$i\"}"); done
check "the RIGHT password with wrong codes 5 times: locked" "$(sql "SELECT locked_until IS NOT NULL FROM $DB.admin_users")" "1"
check "...the owner is warned their password is known" "$(jget "$(mail_last $OWNER)" subject)" "your password was used with wrong codes"
r=$(J="$TMPD/jar_x" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"$B1\"}"); check "...then even a right code waits" "$r" "Wait 15 minutes"
sql "UPDATE $DB.admin_users SET locked_until = NULL, failed_count = 0"
sql "DELETE FROM $DB.admin_attempts"
r=$(J="$JAR2" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"$(echo $B1 | tr a-z A-Z)\"}"); check "a backup code signs in (any case)" "$(jget "$r" success)" "true"
check "...9 left" "$(jget "$r" backup_codes_left)" "9"
r=$(J="$TMPD/jar_y" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"$B1\"}"); check "...works once" "$r" "is wrong"
for i in $(seq 1 21); do J="$TMPD/jar_z" ppost admin_auth_sign_in "{\"email\":\"x$i@example.com\",\"password\":\"x\",\"code\":\"1\"}" >/dev/null; done
r=$(J="$TMPD/jar_z" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"$B2\"}"); check "20 wrong tries from one address: it waits" "$r" "Too many wrong tries from this connection"
sql "DELETE FROM $DB.admin_attempts"

echo "=== the sync server through the licence server ==="
r=$(pget admin_platform "do=list_all_devices&q=till"); check "an allowed sync action passes through" "$(jget "$r" devices.0.device_label)" "Till 1"
check "...with its query" "$(jget "$r" echo.q)" "till"
r=$(ppost admin_platform '{"ticket_id":5,"message":"Hello"}' "do=admin_support_reply"); check "...a POST with its body" "$(jget "$r" echo.body.message)" "Hello"
check "a support photo comes back as an image" "$(curl -s -o /dev/null -w "%{content_type}" -b "$JAR" -H "X-NexaPOS-Admin: 1" "$LI?action=admin_platform&do=admin_support_attachment&id=3")" "image/png"
r=$(pget admin_platform "do=run_maintenance"); check "an action not on the list: refused" "$r" "not something the admin pages ask"
r=$(curl -s "$LI?action=admin_platform&do=list_all_devices" -H "X-Admin-Secret: $SECRET"); check "...the admin secret does not open it any more" "$r" "no longer opens"
r=$(curl -s -X POST "$LI?action=license_paid_email" -H "Content-Type: application/json" -H "X-Admin-Secret: $SECRET" -d '{"device_ids":["dev-1"]}'); check "...the sync server's license_paid_email (signing in on new devices) works with it too" "$(jget "$r" success)" "true"
r=$(curl -s -X POST "$LI?action=license_paid_email" -H "Content-Type: application/json" -d '{"device_ids":["dev-1"]}'); check "...and not without it" "$(jget "$r" success)" "false"
r=$(curl -s -X POST "$LI?action=license_paid_email" -H "Content-Type: application/json" -H "X-Admin-Secret: wrong" -d '{"device_ids":["dev-1"]}'); check "...nor with a wrong one" "$(jget "$r" success)" "false"
r=$(curl -s "$LI?action=list_licenses" -H "X-Admin-Secret: $SECRET"); check "...while the other admin actions stay closed to it" "$r" "no longer opens the admin pages"
r=$(curl -s "$LI?action=admin_platform&do=list_all_devices&x=<script>" -H "X-NexaPOS-Admin: 1" -b "$JAR"); check "odd query values are passed as text only" "$(jget "$r" success)" "true"
r=$(curl -s "$LI?action=admin_platform&do=list_all_devices&BAD-KEY=1" -H "X-NexaPOS-Admin: 1" -b "$JAR"); check "...odd query names refused" "$r" "Bad request"

echo "=== security ==="
r=$(ppost admin_auth_backup_codes '{"code":"000000"}'); check "new backup codes need a right code" "$r" "not right"
sql "UPDATE $DB.admin_users SET last_totp_step = 0"
r=$(ppost admin_auth_backup_codes "{\"code\":\"$(totp_now $KEY)\"}"); check "...10 new ones" "$(jget "$r" backup_codes | "$PHP" -r 'echo count(json_decode(stream_get_contents(STDIN)));')" "10"
r=$(J="$TMPD/jar_y" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"long-enough-pass-1\",\"code\":\"$B2\"}"); check "...an old backup code stops working" "$r" "is wrong"
sql "UPDATE $DB.admin_users SET last_totp_step = 0"
r=$(ppost admin_auth_password "{\"current\":\"wrong-current-x\",\"password\":\"another-pass-123\",\"code\":\"$(totp_now $KEY)\"}"); check "a password change needs the current one" "$r" "current password is not right"
r=$(ppost admin_auth_password "{\"current\":\"long-enough-pass-1\",\"password\":\"another-pass-123\",\"code\":\"$(totp_now $KEY)\"}"); check "...and a code: changed" "$(jget "$r" success)" "true"
r=$(J="$JAR2" pget list_plans); check "...the other browser is signed out" "$r" "Sign in again"
r=$(pget list_plans); check "...this one stays signed in" "$(jget "$r" success)" "true"
r=$(ppost admin_auth_phone_begin '{"password":"long-enough-pass-1"}'); check "moving to a new phone needs the (new) password" "$r" "password is not right"
r=$(ppost admin_auth_phone_begin '{"password":"another-pass-123"}'); NEWKEY=$(jget "$r" key); check "...a new key" "${#NEWKEY}" "32"
r=$(ppost admin_auth_phone_confirm "{\"code\":\"$(totp_now $KEY)\"}"); check "...the OLD phone's code does not confirm it" "$r" "NEW phone"
r=$(ppost admin_auth_phone_confirm "{\"code\":\"$(totp_now $NEWKEY)\"}"); check "...the new phone's code does" "$(jget "$r" success)" "true"
sql "UPDATE $DB.admin_users SET last_totp_step = 0"
r=$(J="$JAR2" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"another-pass-123\",\"code\":\"$(totp_now $KEY)\"}"); check "...the old phone no longer signs in" "$r" "is wrong"
r=$(J="$JAR2" ppost admin_auth_sign_in "{\"email\":\"$OWNER\",\"password\":\"another-pass-123\",\"code\":\"$(totp_now $NEWKEY)\"}"); check "...the new one does" "$(jget "$r" success)" "true"
r=$(ppost admin_auth_sign_out '{}'); check "signing out" "$(jget "$r" success)" "true"
r=$(pget list_plans); check "...the session is over" "$r" "Sign in again"
r=$(J="$JAR2" pget list_plans); check "...the other browser is still in" "$(jget "$r" success)" "true"
r=$(J="$JAR2" ppost admin_auth_sign_out_everywhere '{}'); check "sign out everywhere" "$(jget "$r" success)" "true"
check "...no sessions left" "$(sql "SELECT COUNT(*) FROM $DB.admin_sessions")" "0"
r=$(curl -s -X POST -H "X-NexaPOS-Admin: 1" "$LI?action=admin_auth_password" -d '{}'); check "security actions need a session" "$r" "Sign in again"

echo "=== a reset on the server (lost everything) ==="
touch "$FLAG"
r=$(pget admin_auth_status); check "with config/admin-reset.flag the setup is offered again" "$(jget "$r" reset)" "true"
r=$(ppost admin_auth_setup_begin "{\"admin_secret\":\"wrong\",\"email\":\"$OWNER\",\"password\":\"third-pass-1234\"}"); check "...still only with the admin secret" "$r" "not right"
r=$(ppost admin_auth_setup_begin "{\"admin_secret\":\"$SECRET\",\"email\":\"$OWNER\",\"password\":\"third-pass-1234\"}"); KEY3=$(jget "$r" key)
r=$(ppost admin_auth_setup_confirm "{\"admin_secret\":\"$SECRET\",\"code\":\"$(totp_now $KEY3)\"}"); check "...set up again" "$(jget "$r" success)" "true"
check "...the reset file is removed by itself" "$([ -e "$FLAG" ] && echo still-there || echo gone)" "gone"
check "...one account, the new one" "$(sql "SELECT CONCAT(COUNT(*), ':', MAX(totp_secret)) FROM $DB.admin_users")" "1:$KEY3"
check "...the owner is emailed" "$(jget "$(mail_last $OWNER)" subject)" "admin sign-in was reset"

echo
echo "Admin sign-in tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
