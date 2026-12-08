# SMS Gateway for OpenWrt

SMS and USSD control for OpenWrt routers with a built-in LTE modem, written for the **Cudy LT500E** (Quectel EC200A) running [OpenWrt for Cudy LT500E](https://github.com/masudscloud/OpenWRT-for-Cudy-LT500E). Includes a LuCI app on the router, a PHP/MySQL server you host yourself, and an optional Telegram bot. The router app runs on any OpenWrt 24.10+ router with an AT-command modem (e.g. Cudy LT400E), and other devices (USB modems, phones, servers) can connect to the same server through the [device API](docs/device-api.md).

Author and maintainer: **Masud Rana** ([@masudscloud](https://github.com/masudscloud))

| Messages | USSD |
|---|---|
| ![Messages page](docs/messages.png) | ![USSD page](docs/ussd.png) |

<sub>Screenshots use sample data.</sub>

## Features

**On the router (LuCI → Modem → SMS & USSD)**
- Chat-style inbox. Long messages are joined into one, and Bangla and other Unicode text works. You can search conversations, see unread counts and delete single messages or whole threads.
- The compose box shows a live character and SMS-part counter (GSM-7 or Unicode).
- USSD console with menu sessions: reply to operator menus, end a session, one-tap shortcuts and a history of recent codes.
- Status bar with SIM state, operator, network type, signal and SIM storage use.
- Activity log, service status and an AT command console.

**Server sync**
- Every received SMS goes to your server right away. The modem tells the router the moment a message arrives (instant detection on the modem's notice port), with a regular SIM check as a safety net. Once the server confirms it is stored, the router deletes it from the SIM.
- Your server or app can send SMS and dial USSD (and get the reply) through the router.
- Jobs reach the router in one of two ways. Sending through the server can be switched off. In **pull** mode the router either keeps one request open to the server (long polling, the default), so a queued job starts within about a second while the router makes only about one request a minute when idle, or checks every N seconds (1 or more). This works behind carrier NAT. In **push** mode the server calls the router directly, which needs a public IP. **Both** uses push and falls back to pull.
- Every request in both directions is signed with HMAC-SHA256 and carries a timestamp. The router rejects replayed requests.

**Forwarding** (Settings → Forwarding): choose what goes to the server and to Telegram. The choices are all messages, only listed senders (e.g. `16247, bKash, Nagad`), all except listed senders, or nothing; Telegram can also take everything the server does not get. You also choose whether delivered messages are deleted from the SIM or kept, and what happens to messages that go nowhere.

**Rules** for incoming SMS: match by sender pattern (`+8801*`, `*bKash*`) and/or text. Each rule can keep the message on the SIM, send it to the server only or Telegram only, auto-reply, ignore it, or delete it.

**Telegram bot**: new SMS arrive with *Reply* and *Delete* buttons. The bot also has `/inbox`, guided `/send`, `/ussd` with menu replies and shortcut buttons and `/status`. Only the chat IDs you allow can use it.

**Server dashboard** (PHP 7.4+, MySQL/MariaDB), installable as an app on phones and desktops
- Messages, compose, USSD console, outbox with job status, router status. Pages switch without reloading, and on phones the main sections sit in a bottom bar.
- Feels instant: a tap shows the page from memory (or a loading skeleton the first time) and the fresh copy is swapped in quietly. The main pages are loaded ahead, and replies and deletions show up before the server answers.
- Several devices (router, modem, phone, server or other, chosen with its type when you add it): messages and the outbox can be filtered by device. Without a filter, a sender that wrote to several SIMs is one conversation; each message shows the device it came in on or went out from, and you pick the device a reply goes out through. Each device has a notes box (SIM number, what it is used for).
- Long lists load in pages as you scroll (conversations, messages in a conversation, outbox, activity).
- Light and dark theme. Works over HTTPS as an installable app ("Install app" in Settings, or the browser's install button).
- API keys for your own apps, and a signed webhook for every new SMS.
- Security: hashed password and API keys, CSRF tokens, signed router requests with replay protection, sign-in lockout after 8 failed attempts per address (15 minutes), and strict browser headers (Content-Security-Policy, HSTS on HTTPS, no framing).

## Install on the router

Log in to the router with SSH and run:
```sh
uclient-fetch -q -O - https://raw.githubusercontent.com/masudscloud/lt500e-smsgate/main/install.sh | sh
```
It installs the right package for your OpenWrt (`apk` on 25.x/snapshot, `opkg` on 24.10) with its dependencies, finds the modem's AT port and starts the service. Then open **LuCI → Modem → SMS & USSD** (log out and in once if the menu is missing).

Step-by-step guide, manual install and troubleshooting: [docs/install-router.md](docs/install-router.md). To update later, run `smsgate-update` on the router.

## Your own devices

Anything that can receive and send SMS can deliver to the server with a few signed JSON requests: upload received SMS, take send/USSD jobs, report results. The protocol, with examples, is in [docs/device-api.md](docs/device-api.md); [`tools/sample-device.py`](tools/sample-device.py) is a working client.

## Server

Requirements: PHP 7.4 or newer with `pdo_mysql` and `curl`, and MySQL or MariaDB. Any normal shared host works.

1. Download `smsgate-server-*.tar.gz` from Releases, or copy the [`server/`](server) folder. Upload it to your web space, e.g. `https://example.com/smsgate/`.
2. Create a database and user:
   ```sql
   CREATE DATABASE smsgate CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'smsgate'@'localhost' IDENTIFIED BY 'a-strong-password';
   GRANT ALL ON smsgate.* TO 'smsgate'@'localhost';
   ```
3. Copy `config.sample.php` to `config.php` and enter the database details. The tables are created automatically.
4. Open `https://example.com/smsgate/` and create your admin account.
5. In LuCI go to **Settings → Server API**. Enable it, enter `https://example.com/smsgate/api.php` and press *Generate new secret*. Then **Save & Apply**.
6. On the dashboard go to **Devices → Add device**, choose **Router** and add the router with the same *Device ID* and *Shared secret*. Back in LuCI, *Test server* should report success.

On Apache the included `.htaccess` protects `config.php` and `lib/`. On nginx add:
```nginx
location ~ ^/smsgate/(config\.php|config\.sample\.php|lib/) { deny all; }
```

### Push mode

Choose *Push* or *Both* in LuCI. The router then opens TCP port 8765 (configurable) on WAN. On the server, set the device's push URL to `http://ROUTER-PUBLIC-IP:8765/cgi-bin/api`. Most mobile networks use carrier NAT and give no reachable public IP; in that case stay with **Pull**.

## Telegram bot

1. In Telegram, talk to **@BotFather**, send `/newbot` and copy the token.
2. In LuCI go to **Settings → Telegram bot**. Enable it, paste the token, then **Save & Apply**.
3. Open your bot and send `/start`. It answers with your chat ID.
4. Add that chat ID under *Allowed chat ids*, **Save & Apply**, then press *Send test message*.

## API for your apps

Create a key under **API & Webhook** on the dashboard. Parameters can be JSON, form fields or a query string.

```sh
# send an SMS
curl -H "Authorization: Bearer KEY" -d action=send \
     --data-urlencode "to=+8801XXXXXXXXX" --data-urlencode "text=Hello" https://example.com/smsgate/api.php

# dial USSD, then read the job for the answer
curl -H "Authorization: Bearer KEY" -d action=ussd --data-urlencode "code=*566#" https://example.com/smsgate/api.php
curl -H "Authorization: Bearer KEY" "https://example.com/smsgate/api.php?action=job&id=JOB_ID"

# messages received after a given id
curl -H "Authorization: Bearer KEY" "https://example.com/smsgate/api.php?action=messages&since_id=0"
```

A job moves through the states `queued` → `sent_to_device` → `done` or `failed`. A USSD reply is in `job.result.text`. If `job.result.session` is `1`, the network expects an answer; send it as another `ussd` job. Add `device=<id>` when you have more than one router.

**Webhook**: each new SMS is POSTed as `{"event":"sms.received","message":{...}}`. Verify it with `X-SMSGate-Signature = HMAC-SHA256(secret, X-SMSGate-Timestamp + "\n" + body)`.

## Development

`tests/run.sh` runs the router daemon (with a simulated modem) against the PHP server (SQLite) and a fake Telegram API. It checks forwarding, deletion after storage, rules, multipart joining, server jobs in pull and push mode, signature and replay checks, and the bot commands.

```sh
UCODE_LIB=/usr/local/lib/ucode tests/run.sh
```

`tests/luci/harness.py` serves the LuCI pages on a PC, backed by the same simulated modem.

The package contains no compiled code, so GitHub Actions packs it directly with apk-tools ([`scripts/mkapk.sh`](scripts/mkapk.sh)). The result has the same layout as an OpenWrt SDK build. `luci-app-smsgate/Makefile` is a normal LuCI package Makefile, so the app also builds inside an OpenWrt tree or the SDK (`feeds/luci`).

Icons: `scripts/mkicons.py` builds `server/lib/icons.php` from the npm package `lucide-static`.

## License

GPL-2.0-only. Copyright © 2026 Masud Rana.

The dashboard bundles the Inter and Hind Siliguri fonts (SIL Open Font License 1.1) and Lucide icons (ISC); their licences are in `server/assets/`.
