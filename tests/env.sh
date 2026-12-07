# source me: test environment for the SMS gateway (no router needed)
#   UCODE_BIN  ucode interpreter (default: ucode from PATH)
#   UCODE_LIB  directory with ucode's native modules (fs.so), if not in the default path
TESTS=$(cd "$(dirname "${BASH_SOURCE[0]:-$0}")" && pwd)
REPO=$(dirname "$TESTS")
export T=/tmp/smsgate-test
export ROOT=$REPO/luci-app-smsgate/root
export UCODE="${UCODE_BIN:-ucode} -L $TESTS/shims -L $ROOT/usr/share/ucode${UCODE_LIB:+ -L $UCODE_LIB}"
export SMSGATE_RUN=$T/run SMSGATE_PERSIST=$T/persist SMSGATE_LOCK=$T/modem.lock
export SMSGATE_SMS_TOOL=$TESTS/mock/sms_tool SMSGATE_UCI=$T/uci.json MOCK_MODEM=$T/modem.json
reset_env() {
  rm -rf $T; mkdir -p $T/run $T/persist
  cat > $T/uci.json <<'J'
{"smsgate":{
 "main":{".type":"smsgate","enabled":"1","device":"/dev/ttyUSB1","poll_interval":"5","ussd_raw":"1","partial_wait":"300"},
 "server":{".type":"server","enabled":"0","url":"","device_id":"lt500e-test","secret":"s3cr3t","mode":"pull","pull_interval":"5"},
 "forward":{".type":"forward","server":"all","server_senders":"","telegram":"all","telegram_senders":"","after":"delete","unmatched":"keep"},
 "telegram":{".type":"telegram","enabled":"0","token":"","chat_id":["111"],"api_base":"http://127.0.0.1:8099/tg"},
 "p1":{".type":"preset","name":"Balance","code":"*566#"},
 "r1":{".type":"rule","name":"OTP stays","sender":"bKash","contains":"","action":"keep"},
 "r2":{".type":"rule","name":"Spam","sender":"*","contains":"lottery","action":"delete"}
}}
J
  cat > $T/modem.json <<'J'
{"sms":[
 {"index":0,"sender":"+8801711000001","timestamp":"2026-12-07T10:00:00Z","content":"Hello from Dhaka"},
 {"index":1,"sender":"bKash","timestamp":"2026-12-07T10:05:00Z","content":"Your OTP is 123456"},
 {"index":2,"sender":"+8801811000002","timestamp":"2026-12-07T10:06:00Z","reference":7,"part":2,"total":2,"content":" second part."},
 {"index":3,"sender":"+8801811000002","timestamp":"2026-12-07T10:06:00Z","reference":7,"part":1,"total":2,"content":"আমি ভালো আছি, first part,"},
 {"index":4,"sender":"Promo","timestamp":"2026-12-07T10:07:00Z","content":"Win the LOTTERY now!"},
 {"index":5,"sender":"+8801911000003","timestamp":"2026-12-07T10:08:00Z","reference":9,"part":1,"total":3,"content":"only first of three"}
],"sent":[],"ussd":null,"calls":[],"log":[]}
J
}
