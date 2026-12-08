# Device API: connecting your own devices

Anything that can receive and send SMS can work with the SMS Gateway server. That includes a router, a USB modem on a PC, an Android phone or another server. The OpenWrt app in this repository is one such device. This document describes the protocol it uses, so other device apps can do the same.

A device does four things:

1. **Reports in** with its status (signal, operator, SIM storage), so the dashboard shows it online.
2. **Uploads received SMS**, and deletes them from the SIM once the server confirms it stored them.
3. **Takes jobs** (send an SMS, dial USSD, end a USSD session) and runs them.
4. **Reports job results**.

All of it is plain HTTPS with JSON. [`tools/sample-device.py`](../tools/sample-device.py) is a complete client in about 100 lines of standard-library Python. Use it as a reference or to test a server.

## 1. Registering a device

On the dashboard: **Devices → Add device**, then pick the type (Router, Modem, Phone, Server, Other). Press **Generate** for the Device ID and the secret, and save. Enter the same two values in your device app, with the server's API address:

```
https://sms.example.com/api.php
```

The Device ID is 3–64 characters from `A-Z a-z 0-9 . _ -`. The secret is at least 16 characters. Keep the secret private: anyone who has it can upload messages as this device.

## 2. Requests

Every request from the device is:

- `POST` to the API address,
- a JSON body (UTF-8, at most 1 MB),
- signed with three headers:

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `X-Device-Id` | the Device ID |
| `X-Timestamp` | current Unix time in seconds |
| `X-Signature` | lowercase hex `HMAC-SHA256(secret, timestamp + "\n" + body)` |

The signature covers the exact body bytes you send. Build the JSON once, sign it, and send those same bytes. The server rejects timestamps more than 300 seconds off, so keep the device clock synchronised (NTP).

Every body contains `action`, and may contain `device` (informational) and `status`:

```json
{
  "action": "ping",
  "device": { "id": "phone-3fa9c2", "version": "1.0.0" },
  "status": { "operator": "Grameenphone", "tech": "4G", "dbm": -81, "quality": 62 }
}
```

`device.version` is shown on the dashboard. `status` is optional on every request; when present it replaces the stored status.

### Status fields

All of these are optional. Send what your device knows.

| Field | Type | Shown as |
|---|---|---|
| `operator` | string | Network name |
| `tech` | string | `2G`, `3G`, `4G`, `5G`, `LTE`… |
| `band` | string | e.g. `B3` |
| `dbm` | number | Signal in dBm |
| `quality` | 0–100 | Signal bars (75+ four bars, 50+ three, 25+ two) |
| `storage_used`, `storage_total` | numbers | SIM storage meter |

### Answers

The server answers with JSON. Success is HTTP 200 with `"ok": true`. Errors look like this:

```json
{ "ok": false, "error": "bad signature - check the secret" }
```

| HTTP | `error` | Meaning |
|---|---|---|
| 401 | `unknown device - add it in the dashboard` | Device ID not registered |
| 401 | `timestamp out of range - check the router clock` | Clock more than 5 minutes off |
| 401 | `bad signature - check the secret` | Wrong secret, or the body changed after signing |
| 400 | `invalid JSON` / `unknown action` | Malformed request |
| 405 | `POST only` | |
| 413 | `body too large` | Over 1 MB: send messages in smaller batches |

Any accepted request marks the device as seen. The dashboard shows a device as **online** if it was seen in the last 3 minutes.

## 3. Actions

### `ping`: report in

Send this about once a minute when you are not long-polling (see `poll`), so the device stays online on the dashboard. Include `status`.

```json
{ "action": "ping", "status": { "dbm": -79, "quality": 68, "operator": "Airtel", "tech": "4G" } }
```
Answer:
```json
{ "ok": true, "server_time": 1796754415, "version": "1.3.0" }
```

### `inbound`: upload received SMS

```json
{
  "action": "inbound",
  "messages": [
    {
      "uid": "9f2c4a1b0e7d3c55",
      "sender": "bKash",
      "text": "You have received Tk 500.00 from 01712345678 ...",
      "timestamp": "2026-12-09T04:10:55Z",
      "parts": 1,
      "total": 1,
      "partial": false
    }
  ]
}
```

| Field | Required | Description |
|---|---|---|
| `uid` | yes | Unique id of this message on this device, **8–32 lowercase hex characters**. Use the same uid if you upload it again. Messages with an invalid uid are skipped. |
| `sender` | yes | Number or name as received (up to 64 characters) |
| `text` | yes | Full text. Join multipart SMS on the device first. |
| `timestamp` | no | Time the network gave the SMS (any format, up to 32 characters) |
| `parts`, `total` | no | Parts received and parts expected for a multipart SMS |
| `partial` | no | `true` if some parts never arrived |

Answer:
```json
{ "ok": true, "stored": ["9f2c4a1b0e7d3c55"] }
```

`stored` lists every uid the server now has, including ones it had already. Only after a uid appears there should the device delete that SMS from the SIM (if it deletes at all). Uploading the same uid twice is harmless, so after a network error just send the batch again.

Each new message also triggers the dashboard's webhook.

### `poll`: take jobs

```json
{ "action": "poll", "wait": 50, "status": { "...": "..." }, "results": [] }
```

| Field | Description |
|---|---|
| `wait` | Seconds the server may hold the request open while no job is waiting (0–300; the server lowers it to fit PHP's `max_execution_time`). It answers as soon as a job is queued, so jobs start within about half a second. Use `0` to just check. |
| `status` | Device status, as above |
| `results` | Results that could not be reported earlier (same format as `result`) |

Answer:
```json
{
  "ok": true,
  "jobs": [
    { "id": 42, "type": "sms", "to": "+8801712345678", "text": "Hello" },
    { "id": 43, "type": "ussd", "code": "*566#" },
    { "id": 44, "type": "ussd_cancel" }
  ]
}
```

At most 10 jobs come per poll. Run them in order, then report the results (with `result`, or inside the next `poll`) **before polling again**. The server assumes that jobs handed out earlier and not reported by the next poll were lost (for example the device restarted), and queues them again.

Only the newest poll of a device receives jobs. If two polls overlap, the older one returns empty.

Recommended loop:
```
loop:
    answer = poll(wait=50, status, results=unsent)
    if the request failed: sleep (10 s, growing to 60 s), retry
    results = run each job
    if result(results) fails: unsent = results   (they go with the next poll)
```
The device stays online through its polls and needs no separate `ping`.

### Job types

| `type` | Fields | What to do |
|---|---|---|
| `sms` | `to`, `text` | Send the SMS. Long texts go out as a multipart SMS (UCS-2 for Bangla and other non-GSM text). |
| `ussd` | `code` | Dial the USSD code, or send the reply in an open session (then `code` is the menu choice, e.g. `1`). |
| `ussd_cancel` | none | End the open USSD session. |

Answer any other type with `ok: false` and an error, so new job types do not get stuck.

### `result`: report finished jobs

```json
{
  "action": "result",
  "results": [
    { "id": 42, "ok": true },
    { "id": 43, "ok": true, "response": "Your balance is Tk 54.20", "session": 0 },
    { "id": 45, "ok": false, "error": "+CMS ERROR: 38" }
  ]
}
```

| Field | Description |
|---|---|
| `id` | Job id |
| `ok` | `true` if it worked |
| `error` | Short reason when `ok` is false; shown in the dashboard and the API |
| `response` | USSD only: the network's text |
| `session` | USSD only, as in `+CUSD`: `0` done, `1` the network expects a reply (the dashboard asks the user to answer), `2` ended by the network |

Answer: `{ "ok": true }`. Results for unknown jobs, jobs of another device or jobs already finished are ignored.

### `event`: add to the activity log (optional)

```json
{ "action": "event", "events": [ { "type": "modem", "message": "SIM card removed" } ] }
```
Each event is stored as is and shown under **Activity**.

## 4. Push mode (optional)

A device with a public address can receive jobs without polling. Set **How jobs reach the device** to *Server sends them* and enter the device's URL. The server then POSTs to that URL with the same three headers, signed with the same secret, with `X-Device-Id` set to the device's own ID.

Check the signature and the timestamp, and reject a signature you have already seen in the last 10 minutes (replay protection).

```json
{ "action": "job", "job": { "id": 42, "type": "sms", "to": "+8801712345678", "text": "Hello" } }
```
Run the job and answer within 40 seconds with the result record:
```json
{ "id": 42, "ok": true }
```
`{ "action": "ping" }` comes from the dashboard's **Test push** button; answer `{ "ok": true, "version": "1.0.0" }`.

With *Server sends them, device also fetches*, jobs the push could not deliver are queued for the next poll.

## 5. Checklist for a new device app

- [ ] Device ID, secret and API address are configurable; the clock is synchronised.
- [ ] Requests are signed over the exact body bytes.
- [ ] Each SMS gets a stable hex uid; it is deleted from the SIM only after it appears in `stored`.
- [ ] Failed uploads are retried, and uploading twice does no harm.
- [ ] Either a long-poll loop (`poll` with `wait` 50), or `ping` every 60 s and push mode.
- [ ] Results are reported before the next poll; unreported results travel with the next poll.
- [ ] `status` is sent with `poll` or `ping`, so the dashboard shows the signal.

## Example: the signature in other languages

**PHP**
```php
$body = json_encode($payload);
$ts = (string)time();
$sig = hash_hmac('sha256', $ts . "\n" . $body, $secret);
```

**Kotlin (Android)**
```kotlin
val body = json.toString().toByteArray(Charsets.UTF_8)
val ts = (System.currentTimeMillis() / 1000).toString()
val mac = Mac.getInstance("HmacSHA256").apply { init(SecretKeySpec(secret.toByteArray(), "HmacSHA256")) }
mac.update("$ts\n".toByteArray()); mac.update(body)
val sig = mac.doFinal().joinToString("") { "%02x".format(it) }
```

**Shell (curl + openssl)**
```sh
BODY='{"action":"ping"}'
TS=$(date +%s)
SIG=$(printf '%s\n%s' "$TS" "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | sed 's/^.* //')
curl -X POST "$URL" -H 'Content-Type: application/json' -H "X-Device-Id: $ID" \
  -H "X-Timestamp: $TS" -H "X-Signature: $SIG" --data-binary "$BODY"
```
