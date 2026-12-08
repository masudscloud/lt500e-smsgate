#!/bin/sh
# SMS Gateway for OpenWrt - installer
# Copyright (C) 2026 Masud Rana
# SPDX-License-Identifier: GPL-2.0-only
#
# Run on the router:
#   uclient-fetch -q -O - https://raw.githubusercontent.com/masudscloud/lt500e-smsgate/main/install.sh | sh
#
# Picks the right package for the router (apk on OpenWrt 25.x and snapshots,
# opkg/ipk on 24.10), installs it with its dependencies and looks for the
# modem's AT port.

REL=https://github.com/masudscloud/lt500e-smsgate/releases/latest/download

fail() { echo "Error: $*" >&2; exit 1; }

if command -v apk >/dev/null 2>&1; then
	PKG=luci-app-smsgate.apk
	echo "Updating the package lists (apk)..."
	apk update >/dev/null || fail "apk update failed - is the router online?"
	uclient-fetch -q -O /tmp/$PKG "$REL/$PKG" || fail "download failed"
	apk add --allow-untrusted /tmp/$PKG || fail "installation failed"
elif command -v opkg >/dev/null 2>&1; then
	PKG=luci-app-smsgate.ipk
	echo "Updating the package lists (opkg)..."
	opkg update >/dev/null || fail "opkg update failed - is the router online?"
	uclient-fetch -q -O /tmp/$PKG "$REL/$PKG" || fail "download failed"
	opkg install /tmp/$PKG || fail "installation failed"
else
	fail "neither apk nor opkg found - this is not OpenWrt?"
fi
rm -f /tmp/$PKG

# find the port that answers AT commands
CUR=$(uci -q get smsgate.main.device)
FOUND=
for p in $CUR /dev/ttyUSB* /dev/ttyACM*; do
	[ -c "$p" ] || continue
	if timeout 4 sms_tool -d "$p" at "AT" 2>/dev/null | grep -q OK; then
		FOUND=$p
		break
	fi
done

echo
if [ -z "$FOUND" ]; then
	echo "No modem answered on /dev/ttyUSB* or /dev/ttyACM*."
	echo "Check that the modem is connected, then set the port under"
	echo "LuCI -> Modem -> SMS & USSD -> Settings -> General -> Modem AT port."
elif [ "$FOUND" != "$CUR" ]; then
	uci set smsgate.main.device="$FOUND"
	uci commit smsgate
	echo "Modem found on $FOUND (saved)."
else
	echo "Modem found on $FOUND."
fi
service smsgate restart 2>/dev/null

echo
echo "SMS Gateway $(ucode -e "import { VERSION } from 'smsgate.common'; print(VERSION)" 2>/dev/null) is installed."
echo "Open LuCI -> Modem -> SMS & USSD (log out and in again if the menu is missing)."
