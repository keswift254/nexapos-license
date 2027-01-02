#!/bin/bash
# Run:  bash tests/visitors/run.sh      (needs the local XAMPP MySQL + PHP)
# Website visitors (2027-01-02, app/Services/Visitors.php + public/index.php actions visit and admin_visitors): the
# beacon counts a person once per day per site, pages every time; robots, other sites, unknown sites and floods are
# not counted; nothing about a person is kept (no address, no user agent, salts gone with the day); the admin card's
# answer, including the AWStats figures read from a FAKE AWStats folder. A THROWAWAY local database; nothing real.
MYSQL=/c/xampp/mysql/bin/mysql.exe
PHP=/c/xampp/php/php.exe
HERE="$(cd "$(dirname "$0")" && pwd)"
LIC="$(cd "$HERE/../.." && (pwd -W 2>/dev/null || pwd))"
SECRET=scratch-admin-secret-not-real
TS=$(date +%s)
DB="nexapos_visitors_$TS"
LI_PORT=8951
LI="http://127.0.0.1:$LI_PORT/index.php"
TMPD="$(cygpath -u "$TEMP" 2>/dev/null || echo /tmp)/nexapos_visitors_$TS"
AWS="$TMPD/awstats"
mkdir -p "$AWS/.data"
PASS=0; FAIL=0
curl() { command curl -m 60 "$@"; }
check() { if [[ "$2" == *"$3"* ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   want: $3"; echo "   got:  $2"; fi; }
check_eq() { if [[ "$2" == "$3" ]]; then PASS=$((PASS+1)); echo "PASS: $1"; else FAIL=$((FAIL+1)); echo "FAIL: $1"; echo "   want: $3"; echo "   got:  $2"; fi; }
kill_port() { local pid; pid=$(netstat -ano | grep ":$1 " | grep LISTENING | awk '{print $5}' | head -1); [ -n "$pid" ] && taskkill //F //PID "$pid" >/dev/null 2>&1; }
jget() { "$PHP" -r '$v=json_decode($argv[1],true); foreach(explode(".",$argv[2]) as $k){ if(!is_array($v)||!array_key_exists($k,$v)){echo ""; exit;} $v=$v[$k]; } echo is_bool($v)?($v?"true":"false"):(is_null($v)?"null":(is_array($v)?json_encode($v):$v));' "$1" "$2"; }
sql() { "$MYSQL" -u root -N -e "$1" 2>/dev/null; }
UA_A="Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36"
UA_B="Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1"
# beacon SITE [ORIGIN] [UA] [extra curl args...]: the status code (always 204)
beacon() {
  local site="$1" origin="${2-https://nexapos.cc}" ua="${3-$UA_A}"; shift $(( $# < 3 ? $# : 3 ))
  local args=(-s -o "$TMPD/body" -w "%{http_code}" -X POST "$LI?action=visit" -H "Content-Type: text/plain;charset=UTF-8" -A "$ua")
  [ -n "$origin" ] && args+=(-H "Origin: $origin")
  curl "${args[@]}" "$@" --data-binary "{\"s\":\"$site\"}"
}
day_row() { sql "SELECT CONCAT(visitors, '/', pageviews) FROM $DB.site_visit_days WHERE day = '$TODAY' AND site = '$1';"; }

cleanup() {
  kill_port $LI_PORT
  rm -rf "$TMPD"
  sql "DROP DATABASE IF EXISTS $DB;"
}
trap cleanup EXIT
kill_port $LI_PORT
TODAY=$("$PHP" -r 'echo (new DateTime("now", new DateTimeZone("Africa/Nairobi")))->format("Y-m-d");')
YESTERDAY=$("$PHP" -r 'echo (new DateTime("yesterday", new DateTimeZone("Africa/Nairobi")))->format("Y-m-d");')
MONTH=$("$PHP" -r 'echo (new DateTime("now", new DateTimeZone("Africa/Nairobi")))->format("mY");')
PREV=$("$PHP" -r 'echo (new DateTime("first day of last month", new DateTimeZone("Africa/Nairobi")))->format("mY");')
YMD=$(echo "$TODAY" | tr -d '-')
YDAY=$(echo "$YESTERDAY" | tr -d '-')
# A fake AWStats folder: the website's files for this month and last (the format AWStats writes), none for billing.
cat > "$AWS/.data/awstats$MONTH.nexapos.cc.txt" <<EOF
AWSTATS DATA FILE 7.9 (build 20230108)
BEGIN_GENERAL 8
LastLine 20270101001212 62 13421 11921476797447
FirstTime 20270101000245
LastTime 20270101233348
LastUpdate ${YMD}0901 62 0 61 0 0
TotalVisits 41
TotalUnique 27
MonthHostsKnown 0
MonthHostsUnknown 30
END_GENERAL
BEGIN_DAY 2
$YDAY 43 102 790631 33
${YMD} 12 20 1000 8
END_DAY
EOF
cat > "$AWS/.data/awstats$PREV.nexapos.cc.txt" <<EOF
BEGIN_GENERAL 2
LastUpdate 20261231235900 1 0 1 0 0
TotalUnique 673
END_GENERAL
BEGIN_DAY 1
20200101 9 9 9 9
END_DAY
EOF
sleep 1
env DB_NAME="$DB" LICENSE_ADMIN_SECRET="$SECRET" LICENSE_AWSTATS_DIR="$(cygpath -m "$AWS" 2>/dev/null || echo "$AWS")" \
  LICENSE_VISITORS_PER_ADDRESS=4 LICENSE_VISITOR_PAGES=5 "$PHP" -S 127.0.0.1:$LI_PORT -t "$LIC/public" >/tmp/visitors_li.log 2>&1 &
sleep 3
curl -s "$LI?action=health" >/dev/null; sleep 1

echo "=== not counted ==="
check_eq "a beacon from another site: 204" "$(beacon website https://evil.example)" "204"
check_eq "...with an empty answer" "$(cat "$TMPD/body")" ""
check_eq "the tables exist now, nothing counted" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_days;")" "0"
check_eq "...and no salt made for it" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_salts;")" "0"
# Yesterday's leftovers, as if the server had counted yesterday: the first visit of today must delete the salt and hashes.
sql "INSERT INTO $DB.site_visit_salts (day, salt) VALUES ('$YESTERDAY', REPEAT('a', 64));
     INSERT INTO $DB.site_visit_seen (day, site, visitor, address) VALUES ('$YESTERDAY', 'website', REPEAT('b', 32), REPEAT('c', 32));
     INSERT INTO $DB.site_visit_days (day, site, visitors, pageviews) VALUES ('$YESTERDAY', 'website', 5, 9);"
check_eq "nexapos.cc.evil.example is not nexapos.cc" "$(beacon website https://nexapos.cc.evil.example)" "204"
check_eq "http:// (not https) is not counted" "$(beacon website http://nexapos.cc)" "204"
check_eq "an unknown site name" "$(beacon admin)" "204"
check_eq "Googlebot" "$(beacon website https://nexapos.cc 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')" "204"
check_eq "a WhatsApp link preview" "$(beacon website https://nexapos.cc 'WhatsApp/2.23.20.0 A')" "204"
check_eq "HeadlessChrome" "$(beacon website https://nexapos.cc 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0 Safari/537.36')" "204"
check_eq "curl" "$(beacon website https://nexapos.cc 'curl/8.4.0')" "204"
check_eq "no user agent" "$(beacon website https://nexapos.cc '')" "204"
r=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=visit" -H "Origin: https://nexapos.cc" -A "$UA_A" --data-binary 'not json')
check_eq "a body that is not JSON: 204" "$r" "204"
r=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=visit" -H "Origin: https://nexapos.cc" -A "$UA_A" --data-binary '{"s":["website"]}')
check_eq "a site that is not text: 204" "$r" "204"
check_eq "none of those counted" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_days WHERE day = '$TODAY';")" "0"
check_eq "...and yesterday's salt is still there (no visit counted today yet)" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_salts WHERE day = '$YESTERDAY';")" "1"

echo "=== counted ==="
check_eq "a page of nexapos.cc: 204" "$(beacon website)" "204"
check_eq "...one person, one page" "$(day_row website)" "1/1"
check_eq "the first visit of the day deleted yesterday's salt" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_salts WHERE day < '$TODAY';")" "0"
check_eq "...and yesterday's hashes" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_seen WHERE day < '$TODAY';")" "0"
check_eq "...but kept yesterday's totals" "$(sql "SELECT CONCAT(visitors, '/', pageviews) FROM $DB.site_visit_days WHERE day = '$YESTERDAY';")" "5/9"
beacon website >/dev/null; beacon website >/dev/null
check_eq "the same person opening 2 more pages: still one person, 3 pages" "$(day_row website)" "1/3"
beacon website https://www.nexapos.cc "$UA_B" >/dev/null
check_eq "another browser from www.nexapos.cc: a second person" "$(day_row website)" "2/4"
r=$(curl -s -o /dev/null -w "%{http_code}" -X POST "$LI?action=visit" -H "Referer: https://nexapos.cc/shop/?item=4" -A "$UA_A" --data-binary '{"s":"shop"}')
check_eq "no Origin but a nexapos.cc Referer (the shop): counted" "$r" "204"
check_eq "...the shop is counted on its own: the same person is new there" "$(day_row shop)" "1/1"
beacon pos >/dev/null; beacon lite https://nexapos.cc "$UA_B" >/dev/null
check_eq "the web POS" "$(day_row pos)" "1/1"
check_eq "the Lite till" "$(day_row lite)" "1/1"

echo "=== nothing about a person is kept ==="
check_eq "one salt: today's" "$(sql "SELECT GROUP_CONCAT(day) FROM $DB.site_visit_salts;")" "$TODAY"
check_eq "hashes are 32 hex characters" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_seen WHERE visitor REGEXP '^[0-9a-f]{32}\$' AND address REGEXP '^[0-9a-f]{32}\$';")" "$(sql "SELECT COUNT(*) FROM $DB.site_visit_seen;")"
dump=$("$MYSQL" -u root -e "SELECT * FROM $DB.site_visit_seen; SELECT * FROM $DB.site_visit_days; SELECT * FROM $DB.site_visit_salts;" 2>/dev/null)
check_eq "no address anywhere in the tables" "$(echo "$dump" | grep -c '127.0.0.1')" "0"
check_eq "no user agent anywhere in the tables" "$(echo "$dump" | grep -ci 'mozilla\|android\|iphone')" "0"

echo "=== floods ==="
for i in 1 2 3 4 5 6; do beacon website https://nexapos.cc "$UA_B" >/dev/null; done
check_eq "one person's pages stop at the limit (5 a day here: the 2nd browser had 1, 4 more count)" "$(sql "SELECT pageviews FROM $DB.site_visit_days WHERE day = '$TODAY' AND site = 'website';")" "8"
for i in 1 2 3 4; do beacon website https://nexapos.cc "$UA_A flood-$i" >/dev/null; done
check_eq "new people from one address stop at the limit (4 a site a day here: 2 of the 4 new ones count)" "$(day_row website)" "4/10"
beacon shop https://nexapos.cc "$UA_B" >/dev/null
check_eq "...the limit is per site: the shop still counts from that address" "$(day_row shop | cut -d/ -f1)" "2"

echo "=== the admin card's answer ==="
r=$(curl -s -w " %{http_code}" "$LI?action=admin_visitors")
check "without the admin secret: refused" "$r" "401"
r=$(curl -s "$LI?action=admin_visitors" -H "X-Admin-Secret: wrong")
check_eq "a wrong secret: refused" "$(jget "$r" success)" "false"
r=$(curl -s -X POST "$LI?action=admin_visitors" -H "X-Admin-Secret: $SECRET" -o /dev/null -w "%{http_code}")
check_eq "POST is not the admin card" "$r" "404"
r=$(curl -s "$LI?action=admin_visitors" -H "X-Admin-Secret: $SECRET")
check_eq "with the secret (no admin accounts in this database): success" "$(jget "$r" success)" "true"
check_eq "today, in Nairobi time" "$(jget "$r" today)" "$TODAY"
check_eq "counting since yesterday's row" "$(jget "$r" counting_since)" "$YESTERDAY"
check_eq "30 days for the website" "$(jget "$r" sites.website.days | "$PHP" -r 'echo count(json_decode(stream_get_contents(STDIN), true));')" "30"
check_eq "...the last one is today: 4 people" "$(jget "$r" sites.website.days.29.visitors)" "4"
check_eq "...with 10 pages" "$(jget "$r" sites.website.days.29.pageviews)" "10"
check_eq "...the one before is yesterday: 5 people" "$(jget "$r" sites.website.days.28.visitors)" "5"
check_eq "...the 30 days before: none" "$(jget "$r" sites.website.previous_30)" "0"
check_eq "the shop's today" "$(jget "$r" sites.shop.days.29.visitors)" "2"
check_eq "the web POS's today" "$(jget "$r" sites.pos.days.29.visitors)" "1"
check_eq "the Lite till's today" "$(jget "$r" sites.lite.days.29.visitors)" "1"
check_eq "AWStats for nexapos.cc: read" "$(jget "$r" host.website.available)" "true"
check_eq "...unique visitors this month" "$(jget "$r" host.website.unique_this_month)" "27"
check_eq "...and last month" "$(jget "$r" host.website.unique_last_month)" "673"
check_eq "...last updated" "$(jget "$r" host.website.updated)" "$TODAY 09:01"
check_eq "...yesterday's visits" "$(jget "$r" host.website.days.28.visits)" "33"
check_eq "...today's visits so far" "$(jget "$r" host.website.days.29.visits)" "8"
check_eq "...30 days" "$(jget "$r" host.website.days | "$PHP" -r 'echo count(json_decode(stream_get_contents(STDIN), true));')" "30"
check_eq "AWStats for billing: no files here, so not available" "$(jget "$r" host.billing.available)" "false"

echo
echo "Visitors tests: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
