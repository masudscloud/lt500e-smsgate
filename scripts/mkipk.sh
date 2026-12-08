#!/bin/sh
# Build luci-app-smsgate as an OpenWrt .ipk (opkg: OpenWrt 24.10 and older)
# without the OpenWrt SDK, the same way scripts/ipkg-build lays it out.
# Run as root or under fakeroot.
#
#   scripts/mkipk.sh [output-dir]
set -eu

TOP=$(cd "$(dirname "$0")/.." && pwd)
SRC=$TOP/luci-app-smsgate
OUT=$(mkdir -p "${1:-$TOP/out}" && cd "${1:-$TOP/out}" && pwd)
NAME=luci-app-smsgate

mkvar() { sed -n "s/^$1:=//p" "$SRC/Makefile" | head -n1; }
VERSION="$(mkvar PKG_VERSION)-r$(mkvar PKG_RELEASE)"
DEPENDS=$(sed -n '/^LUCI_DEPENDS:=/,/[^\\]$/p' "$SRC/Makefile" | sed 's/^LUCI_DEPENDS:=//; s/\\$//' |
	tr ' \t' '\n\n' | sed -n 's/^+//p' | tr '\n' ',' | sed 's/,$//; s/,/, /g')
DESCRIPTION=$(sed -n '/^LUCI_DESCRIPTION:=/,/[^\\]$/p' "$SRC/Makefile" | sed 's/^LUCI_DESCRIPTION:=//; s/\\$//' |
	tr -s ' \t\n' ' ' | sed 's/^ //; s/ $//')

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
D=$WORK/data C=$WORK/control
mkdir -p "$D/www" "$C"
cp -pR "$SRC/htdocs/." "$D/www/"
cp -pR "$SRC/root/." "$D/"

SIZE=$(du -sb "$D" | cut -f1)
cat > "$C/control" <<CTL
Package: $NAME
Version: $VERSION
Depends: $DEPENDS
Source: feeds/luci/applications/$NAME
SourceName: $NAME
License: $(mkvar PKG_LICENSE)
Section: luci
URL: $(mkvar LUCI_URL)
Maintainer: $(mkvar PKG_MAINTAINER)
Architecture: all
Installed-Size: $SIZE
Description: $DESCRIPTION
CTL
echo /etc/config/smsgate > "$C/conffiles"
cat > "$C/postinst" <<'SH'
#!/bin/sh
[ "${IPKG_NO_SCRIPT}" = "1" ] && exit 0
[ -s ${IPKG_INSTROOT}/lib/functions.sh ] || exit 0
. ${IPKG_INSTROOT}/lib/functions.sh
default_postinst $0 $@
[ -n "${IPKG_INSTROOT}" ] || {
	rm -f /tmp/luci-indexcache.*
	rm -rf /tmp/luci-modulecache/
	/etc/init.d/rpcd reload 2>/dev/null
	exit 0
}
SH
cat > "$C/prerm" <<'SH'
#!/bin/sh
[ -s ${IPKG_INSTROOT}/lib/functions.sh ] || exit 0
. ${IPKG_INSTROOT}/lib/functions.sh
default_prerm $0 $@
SH
chmod 755 "$C/postinst" "$C/prerm"

T="tar --format=gnu --numeric-owner --owner=0 --group=0 --sort=name --mtime=@0"
(cd "$D" && $T -czf "$WORK/data.tar.gz" .)
(cd "$C" && $T -czf "$WORK/control.tar.gz" .)
echo 2.0 > "$WORK/debian-binary"
(cd "$WORK" && $T -czf "$OUT/${NAME}_${VERSION}_all.ipk" ./debian-binary ./data.tar.gz ./control.tar.gz)
echo "$OUT/${NAME}_${VERSION}_all.ipk"
