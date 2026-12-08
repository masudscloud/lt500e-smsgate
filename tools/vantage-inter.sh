#!/bin/sh
# Use Inter (and Hind Siliguri for Bangla) as the text font of the Vantage
# LuCI theme. Fixed-width text (logs, addresses) keeps the theme's font.
# Copyright (C) 2026 Masud Rana
# SPDX-License-Identifier: GPL-2.0-only
#
#   vantage-inter        apply (run again after upgrading luci-theme-vantage)
#   vantage-inter off    back to the theme's own font
#
# The fonts are served by the router itself, so LuCI keeps working offline.

ROOT=${ROOT:-}
F=$ROOT/www/luci-static/inter
CSS=$ROOT/www/luci-static/vantage/vantage.css
RAW=https://raw.githubusercontent.com/masudscloud/lt500e-smsgate/main/server/assets/fonts
LINE='@import url("/luci-static/inter/inter.css");'

[ -f "$CSS" ] || { echo "Vantage theme is not installed ($CSS missing)."; exit 1; }

if [ "$1" = off ]; then
	grep -v 'luci-static/inter/inter.css' "$CSS" > "$CSS.new" && mv "$CSS.new" "$CSS"
	rm -rf "$F"
	echo "Back to the theme's own font. Press Ctrl+F5 in the browser."
	exit 0
fi

mkdir -p "$F"
for f in inter.woff2 inter-ext.woff2 hind-400.woff2 hind-500.woff2 LICENSE-Inter.txt LICENSE-HindSiliguri.txt; do
	[ -s "$F/$f" ] && continue
	uclient-fetch -q -O "$F/$f" "$RAW/$f" || { rm -f "$F/$f"; echo "Download of $f failed - is the router online?"; exit 1; }
done

cat > "$F/inter.css" <<'CSS'
/* Inter and Hind Siliguri: SIL Open Font License 1.1 (LICENSE-*.txt) */
@font-face{font-family:Inter;font-style:normal;font-display:swap;font-weight:100 900;src:url(inter.woff2) format("woff2");unicode-range:U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD}
@font-face{font-family:Inter;font-style:normal;font-display:swap;font-weight:100 900;src:url(inter-ext.woff2) format("woff2");unicode-range:U+0100-02BA,U+02BD-02C5,U+02C7-02CC,U+02CE-02D7,U+02DD-02FF,U+1D00-1DBF,U+1E00-1E9F,U+1EF2-1EFF,U+2020,U+20A0-20AB,U+20AD-20C0,U+2113,U+2C60-2C7F,U+A720-A7FF}
@font-face{font-family:"Hind Siliguri";font-style:normal;font-display:swap;font-weight:100 400;src:url(hind-400.woff2) format("woff2");unicode-range:U+0951-0952,U+0964-0965,U+0980-09FE,U+200C-200D,U+20B9,U+25CC}
@font-face{font-family:"Hind Siliguri";font-style:normal;font-display:swap;font-weight:500 900;src:url(hind-500.woff2) format("woff2");unicode-range:U+0951-0952,U+0964-0965,U+0980-09FE,U+200C-200D,U+20B9,U+25CC}
/* stronger than the theme's :root, so it wins although the theme comes later */
html:root{--font:Inter,"Hind Siliguri",system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;--vt-font:var(--font)}
body{font-feature-settings:"cv11"}
CSS

if ! grep -q 'luci-static/inter/inter.css' "$CSS"; then
	{ echo "$LINE"; cat "$CSS"; } > "$CSS.new" && mv "$CSS.new" "$CSS"
fi
grep -qx /usr/bin/vantage-inter "$ROOT/etc/sysupgrade.conf" 2>/dev/null || echo /usr/bin/vantage-inter >> "$ROOT/etc/sysupgrade.conf"

echo "Inter is now the LuCI font. Press Ctrl+F5 in the browser to see it."
echo "After upgrading luci-theme-vantage, run vantage-inter again."
