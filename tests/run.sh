#!/bin/bash
# End-to-end test: router daemon (ucode, mocked modem) <-> PHP server (SQLite)
# <-> fake Telegram API. Needs: ucode, php-cli with pdo_sqlite + curl, python3, openssl.
set -u
cd "$(dirname "$0")"
. ./env.sh

PASS=0 FAIL=0
ok()   { PASS=$((PASS + 1)); echo "  ok   $1"; }
bad()  { FAIL=$((FAIL + 1)); echo "  FAIL $1"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }
py()   { python3 -c "$1"; }
modem() { py "import json;d=json.load(open('$T/modem.json'));$1"; }

B=http://127.0.0.1:8099
PIDS=()
cleanup() { kill "${PIDS[@]}" 2>/dev/null; }
trap cleanup EXIT

reset_env
mkdir -p $T
PHP_CLI_SERVER_WORKERS=4 SMSGATE_CONFIG=$TESTS/server_config.php php -S 127.0.0.1:8099 -t ../server >/tmp/smsgate-php.log 2>&1 & PIDS+=($!)
php -S 127.0.0.1:8098 tgmock/router.php >$T/tg-php.log 2>&1 & PIDS+=($!)
sleep 1

KEY=$(SMSGATE_CONFIG=$TESTS/server_config.php php seed_server.php pull)
py "
import json; p='$T/uci.json'; d=json.load(open(p)); s=d['smsgate']
s['server'].update(enabled='1', url='$B/api.php', mode='pull')
s['telegram'].update(enabled='1', token='TEST', api_base='http://127.0.0.1:8098/tg')
json.dump(d, open(p, 'w'))"

api() { curl -s -H "Authorization: Bearer $KEY" "$@"; }
job() { api "$B/api.php?action=job&id=$1" | py "import sys,json;print(json.load(sys.stdin)['job']['$2'])"; }

echo "1. inbox -> server + Telegram, delete after stored"
$UCODE $ROOT/usr/sbin/smsgated once
N=$(api "$B/api.php?action=messages&limit=50" | py "import sys,json;print(len(json.load(sys.stdin)['messages']))")
check "3 complete messages stored on the server" '[ "$N" = 3 ]'
check "multipart message merged" "api '$B/api.php?action=messages' | grep -q 'first part, second part'"
LEFT=$(modem "print(','.join(sorted(m['sender'] for m in d['sms'])))")
check "SIM keeps only the 'keep' rule match and the partial message" '[ "$LEFT" = "+8801911000003,bKash" ]'
check "Telegram got a notification per forwarded message" '[ $(grep -c sendMessage $T/tg.log) -ge 3 ]'
check "spam rule deleted without forwarding" "! grep -q LOTTERY $T/tg.log"

echo "2. jobs from the server API (pull)"
api --data-urlencode action=send -d to=+8801700000009 --data-urlencode "text=হ্যালো from API" $B/api.php >/dev/null
api --data-urlencode action=ussd --data-urlencode "code=*566#" $B/api.php >/dev/null
$UCODE $ROOT/usr/sbin/smsgated once
check "SMS job done" '[ "$(job 1 status)" = done ]'
check "USSD job done with the network reply" "job 2 result | grep -q '99.50'"
check "modem sent the API SMS" "modem \"print(d['sent'][-1]['to'])\" | grep -q '+8801700000009'"

echo "2b. instant delivery (long polling)"
$UCODE $ROOT/usr/sbin/smsgated jobs >$T/jobs.log 2>&1 & JP=$!
sleep 3
T0=$(date +%s%N)
JID=$(api -d action=send --data-urlencode "to=+8801700000042" -d text=instant $B/api.php | py "import sys,json;print(json.load(sys.stdin)['job']['id'])")
for i in $(seq 1 40); do [ "$(job $JID status)" = done ] && break; sleep 0.1; done
MS=$(( ($(date +%s%N) - T0) / 1000000 ))
kill $JP 2>/dev/null; wait $JP 2>/dev/null
check "job delivered within 2 s while the router waits (${MS} ms)" '[ "$(job $JID status)" = done ] && [ $MS -lt 2000 ]'
# router side restarts while its long poll is still open on the server
$UCODE $ROOT/usr/sbin/smsgated jobs >>$T/jobs.log 2>&1 & JP=$!
sleep 2; kill $JP; wait $JP 2>/dev/null
$UCODE $ROOT/usr/sbin/smsgated jobs >>$T/jobs.log 2>&1 & JP=$!
sleep 2
JID=$(api -d action=send --data-urlencode "to=+8801700000043" -d text=after-restart $B/api.php | py "import sys,json;print(json.load(sys.stdin)['job']['id'])")
for i in $(seq 1 40); do [ "$(job $JID status)" = done ] && break; sleep 0.1; done
kill $JP 2>/dev/null; wait $JP 2>/dev/null
check "a poll left open by a restarted router does not swallow jobs" '[ "$(job $JID status)" = done ]'

echo "3. input validation"
check "invalid number rejected" "api -d action=send -d to=abc -d text=x $B/api.php | grep -q 'invalid phone number'"
check "USSD injection rejected" "api -d action=ussd --data-urlencode 'code=*1#;reboot' $B/api.php | grep -q 'invalid'"
check "USSD closed without reply is reported as an error" "$UCODE $ROOT/usr/sbin/smsgated rpc ussd '{\"code\":\"*000#\"}' | grep -q 'without a reply'"
check "wrong API key rejected" "curl -s -H 'Authorization: Bearer nope' -d action=send $B/api.php | grep -q '\"ok\":false'"

echo "4. Telegram bot"
: > $T/tg.log
$UCODE tg_send.uc '/status' '✉️ Send SMS' '+8801700000055' 'from telegram' '/ussd *121#' '1' '@999 /inbox'
check "status reply" "grep -q 'Grameenphone' $T/tg.log"
check "guided send flow sends the SMS" "modem \"print(d['sent'][-1])\" | grep -q 'from telegram'"
check "USSD menu session continues with the reply" "grep -q 'Balance: 50.25' $T/tg.log"
check "unauthorised chat is refused" "grep -q 'not authorised' $T/tg.log"

echo "5. push mode (server -> router)"
python3 cgiwrap.py $ROOT/www/smsgate-api/cgi-bin/api >$T/cgi.log 2>&1 & PIDS+=($!)
sleep 1
py "
import json; p='$T/uci.json'; d=json.load(open(p)); d['smsgate']['server']['mode']='both'; json.dump(d, open(p, 'w'))"
SMSGATE_CONFIG=$TESTS/server_config.php php seed_server.php both http://127.0.0.1:8765/cgi-bin/api >/dev/null
R=$(api --data-urlencode "to=+8801700000099" -d action=send -d text=pushed $B/api.php)
check "pushed job completes immediately" "echo '$R' | grep -q '\"status\":\"done\"'"
sig() { printf '%s\n%s' "$1" "$2" | openssl dgst -sha256 -hmac s3cr3t -r | cut -d' ' -f1; }
TS=$(date +%s); BODY='{"action":"ping"}'
check "bad signature refused" "[ \$(curl -s -o /dev/null -w '%{http_code}' -H 'X-Device-Id: lt500e-test' -H 'X-Timestamp: $TS' -H 'X-Signature: 00' -d '$BODY' http://127.0.0.1:8765/cgi-bin/api) = 401 ]"
S=$(sig $TS "$BODY")
curl -s -o /dev/null -H "X-Device-Id: lt500e-test" -H "X-Timestamp: $TS" -H "X-Signature: $S" -d "$BODY" http://127.0.0.1:8765/cgi-bin/api
check "replayed request refused" "[ \$(curl -s -o /dev/null -w '%{http_code}' -H 'X-Device-Id: lt500e-test' -H 'X-Timestamp: $TS' -H 'X-Signature: $S' -d '$BODY' http://127.0.0.1:8765/cgi-bin/api) = 409 ]"
kill ${PIDS[2]} 2>/dev/null; sleep 0.3
R=$(api --data-urlencode "to=+8801700000100" -d action=send -d text=fallback $B/api.php)
check "router unreachable: job stays queued" "echo '$R' | grep -q '\"status\":\"queued\"'"
$UCODE $ROOT/usr/sbin/smsgated once
check "queued job picked up by pull fallback" "modem \"print(d['sent'][-1]['text'])\" | grep -q fallback"

echo "6. forwarding settings (only listed senders to the server, the rest to Telegram)"
reset_env
KEY=$(SMSGATE_CONFIG=$TESTS/server_config.php php seed_server.php pull)
py "
import json; p='$T/uci.json'; d=json.load(open(p)); s=d['smsgate']
s['server'].update(enabled='1', url='$B/api.php', mode='pull')
s['telegram'].update(enabled='1', token='TEST', api_base='http://127.0.0.1:8098/tg')
s['forward'].update(server='list', server_senders='01711000001, bKash', telegram='others', after='delete', unmatched='delete')
s['telegram'].update(commands='0')
json.dump(d, open(p, 'w'))"
: > $T/tg.log
$UCODE $ROOT/usr/sbin/smsgated once
SENDERS=$(api "$B/api.php?action=messages" | py "import sys,json;print(','.join(sorted(m['sender'] for m in json.load(sys.stdin)['messages'])))")
check "server got only the listed senders (number matched without +88)" '[ "$SENDERS" = "+8801711000001,bKash" ]'
check "unlisted sender went to Telegram" "grep -q 'first part' $T/tg.log"
check "listed senders were not sent to Telegram" "! grep -q 'Hello from Dhaka' $T/tg.log"
check "with commands off, notifications carry no buttons" "! grep -q inline_keyboard $T/tg.log"
LEFT=$(modem "print(','.join(sorted(m['sender'] for m in d['sms'])))")
check "delivered messages deleted, keep-rule and partial stay" '[ "$LEFT" = "+8801911000003,bKash" ]'

echo "7. instant SMS detection and USSD replies on the notice port"
reset_env
mkfifo $T/urc
export MOCK_URC=$T/urc
py "
import json; p='$T/uci.json'; d=json.load(open(p)); m=d['smsgate']['main']
m.update(urc_device='$T/urc', detect='instant', safety_interval='30')
json.dump(d, open(p, 'w'))"
$UCODE $ROOT/usr/sbin/smsgated urc >$T/urc.log 2>&1 & UP=$!
$UCODE $ROOT/usr/sbin/smsgated main >$T/main.log 2>&1 & MP=$!
sleep 3
check "modem notices moved to the second port" "modem \"print(d.get('urcport'))\" | grep -q usbmodem"
modem "d['sms'].append({'index':9,'sender':'+8801555000009','timestamp':'2026-12-07T11:00:00Z','content':'instant hello'}); json.dump(d, open('$T/modem.json','w'))"
T0=$(date +%s%N)
printf '+CMTI: "ME",9\r\n' > $T/urc
for i in $(seq 1 30); do grep -q 'instant hello' $T/run/history.json 2>/dev/null && break; sleep 0.1; done
MS=$(( ($(date +%s%N) - T0) / 1000000 ))
check "new SMS picked up right after +CMTI (${MS} ms, safety check 30 s)" "grep -q 'instant hello' $T/run/history.json && [ $MS -lt 2000 ]"
U() { $UCODE $ROOT/usr/sbin/smsgated rpc ussd "{\"code\":\"$1\"}"; }
check "USSD reply read from the notice port" "U '*566#' | grep -q '12.00 Tk'"
check "multi-line USSD menu keeps its lines and session" "U '*121#' | grep -q '\"status\": 1' && U '*121#' | grep -q 'Packs'"
check "UCS2 USSD reply decoded" "U '*123#' | grep -q 'টাকা'"
check "USSD closed without text reported" "U '*000#' | grep -q 'without a reply'"
kill $UP $MP 2>/dev/null; wait $UP $MP 2>/dev/null
unset MOCK_URC

echo "8. router reports in while job polling is off"
reset_env
SMSGATE_CONFIG=$TESTS/server_config.php php seed_server.php pull >/dev/null
py "
import json; p='$T/uci.json'; d=json.load(open(p)); s=d['smsgate']
s['server'].update(enabled='1', url='$B/api.php', mode='pull', jobs='0')
json.dump(d, open(p, 'w'))"
$UCODE $ROOT/usr/sbin/smsgated main >$T/main.log 2>&1 & MP=$!
sleep 3
kill $MP 2>/dev/null; wait $MP 2>/dev/null
SEEN=$(SMSGATE_CONFIG=$TESTS/server_config.php php -r 'require "../server/lib/bootstrap.php"; $d = device_get("lt500e-test"); echo ($d["last_seen"] ? "seen" : "never"), " ", $d["status_json"];')
check "device marked as seen with its modem status" "echo '$SEEN' | grep -q '^seen .*operator'"

echo "9. dashboard: every page opens and every form saves"
CJ=$T/cookies
D() { curl -s -b $CJ -c $CJ "$@"; }
TOKEN() { D "$B/?p=$1" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -n1; }
P() { local tok; tok=$(TOKEN settings); D -o /dev/null -w '%{http_code}' --data-urlencode "csrf=$tok" "$@" "$B/"; }
TOK=$(D "$B/" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -n1)
if D "$B/" | grep -q 'Set up your gateway'; then
  D -o /dev/null -d "csrf=$TOK&user=admin&pass=longpassword1" "$B/"
else
  SMSGATE_CONFIG=$TESTS/server_config.php php -r 'require "../server/lib/bootstrap.php"; setting_set("admin_user","admin"); setting_set("admin_pass", password_hash("longpassword1", PASSWORD_DEFAULT));'
  D -o /dev/null -d "csrf=$TOK&user=admin&pass=longpassword1" "$B/"
fi
check "signed in" "D '$B/?p=dashboard' | grep -q 'data-nav=\"inbox\"'"
check "add a device (type modem)" '[ "$(P -d a=device_save -d id=modem-test1 -d name=USB -d secret=0123456789abcdef0 -d type=modem -d mode=pull -d notes=SIM1)" = 302 ] && D "$B/?p=devices" | grep -q "USB or serial\|Modem, modem-test1"'
check "edit the device" '[ "$(P -d a=device_save -d id=modem-test1 -d name=USB2 -d secret=0123456789abcdef0 -d type=phone -d mode=pull)" = 302 ] && D "$B/?p=devices" | grep -q USB2'
check "notes save (ajax)" "[ \"\$(P -d a=device_notes -d id=modem-test1 -d notes=hello -d ajax=1)\" = 200 ]"
check "send from the dashboard" '[ "$(P -d a=send -d to=+8801700000001 -d text=hi -d device=modem-test1)" = 302 ]'
check "send from a conversation (ajax)" '[ "$(P -d a=send -d to=+8801700000001 -d text=hi2 -d device=modem-test1 -d peer=+8801700000001 -d ajax=1)" = 200 ]'
check "dial USSD" '[ "$(P -d a=ussd -d code=*121# -d device=modem-test1)" = 200 ]'
check "mark read" '[ "$(P -d a=read_peer -d peer=+8801700000001)" = 200 ]'
check "API key, webhook, shortcuts, events" '[ "$(P -d a=key_create -d name=k)" = 302 ] && [ "$(P -d a=webhook_save -d webhook_url=)" = 302 ] && [ "$(P -d a=presets -d presets=*121#)" = 302 ] && [ "$(P -d a=events_clear)" = 302 ]'
check "remove the device" '[ "$(P -d a=device_delete -d id=modem-test1)" = 302 ]'
BADP=""
for pg in dashboard inbox "inbox&peer=%2B8801700000001" "inbox&peer=__new" "inbox&before=999" ussd jobs "jobs&before=999" devices "devices&add=1" api events settings; do
  c=$(D -o /dev/null -w '%{http_code}' "$B/?p=$pg"); [ "$c" = 200 ] || BADP="$BADP $pg:$c"
  c=$(D -o /dev/null -w '%{http_code}' -H 'X-SPA: 1' "$B/?p=$pg"); [ "$c" = 200 ] || BADP="$BADP spa-$pg:$c"
done
check "all pages open (full and in-app)${BADP:+ -$BADP}" '[ -z "$BADP" ]'
check "no PHP errors in the server log" "! grep -q 'PHP Fatal\|PHP Warning' /tmp/smsgate-php.log"

echo
echo "$PASS passed, $FAIL failed"
[ $FAIL = 0 ]
