#!/usr/bin/env python3
# SMS Gateway - minimal device client, for testing the server and as a
# starting point for your own device apps (see docs/device-api.md).
# Copyright (C) 2026 Masud Rana
# SPDX-License-Identifier: GPL-2.0-only
#
#   python3 sample-device.py URL DEVICE_ID SECRET ping
#   python3 sample-device.py URL DEVICE_ID SECRET sms "+8801712345678" "Hello from a test device"
#   python3 sample-device.py URL DEVICE_ID SECRET run      # take jobs and pretend to run them
#
# URL is the server's api.php, e.g. https://sms.example.com/api.php
# Uses only the Python standard library.

import hashlib, hmac, json, secrets, sys, time, urllib.error, urllib.request

VERSION = "sample-1.0"


def call(url, device_id, secret, payload, timeout=30):
    payload = dict(payload, device={"id": device_id, "version": VERSION})
    body = json.dumps(payload, ensure_ascii=False).encode()
    ts = str(int(time.time()))
    sig = hmac.new(secret.encode(), ts.encode() + b"\n" + body, hashlib.sha256).hexdigest()
    req = urllib.request.Request(url, data=body, method="POST", headers={
        "Content-Type": "application/json",
        "X-Device-Id": device_id,
        "X-Timestamp": ts,
        "X-Signature": sig,
    })
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return json.loads(r.read())
    except urllib.error.HTTPError as e:
        return json.loads(e.read() or b'{"ok": false}')


def status():
    # whatever your device knows; every field is optional
    return {"operator": "Test network", "tech": "4G", "dbm": -75, "quality": 70,
            "storage_used": 0, "storage_total": 50}


def main():
    if len(sys.argv) < 5:
        sys.exit("usage: sample-device.py URL DEVICE_ID SECRET ping | sms SENDER TEXT | run")
    url, dev, secret, cmd = sys.argv[1:5]

    if cmd == "ping":
        print(call(url, dev, secret, {"action": "ping", "status": status()}))

    elif cmd == "sms":
        sender, text = sys.argv[5], sys.argv[6]
        uid = secrets.token_hex(8)          # unique per message, hex, 8-32 characters
        r = call(url, dev, secret, {"action": "inbound", "messages": [{
            "uid": uid, "sender": sender, "text": text,
            "timestamp": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
            "parts": 1, "total": 1, "partial": False}]})
        print(r)
        if uid in r.get("stored", []):
            print("stored - the device may now delete it from the SIM")

    elif cmd == "run":
        pending = []        # results that could not be reported yet
        while True:
            r = call(url, dev, secret, {"action": "poll", "wait": 50, "status": status(),
                                        "results": pending}, timeout=80)
            if not r.get("ok"):
                print("poll failed:", r.get("error"))
                time.sleep(10)
                continue
            pending = []
            results = []
            for job in r["jobs"]:
                print("job", job)
                if job["type"] == "sms":
                    results.append({"id": job["id"], "ok": True})
                elif job["type"] == "ussd":
                    results.append({"id": job["id"], "ok": True,
                                    "response": "Test balance: Tk 0.00", "session": 0})
                elif job["type"] == "ussd_cancel":
                    results.append({"id": job["id"], "ok": True})
                else:
                    results.append({"id": job["id"], "ok": False, "error": "unsupported job"})
            if results and not call(url, dev, secret, {"action": "result", "results": results}).get("ok"):
                pending = results   # send them along with the next poll

    else:
        sys.exit("unknown command " + cmd)


if __name__ == "__main__":
    main()
