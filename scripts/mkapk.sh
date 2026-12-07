#!/bin/sh
# Build luci-app-smsgate as an OpenWrt .apk without the OpenWrt SDK.
#
# The package is architecture independent (scripts, JS, config), so it only
# needs to be laid out and packed. This follows what OpenWrt's luci.mk and
# include/package-pack.mk do for "PKGARCH:=all" packages. Needs apk-tools 3
# ("apk mkpkg") and should run as root or under fakeroot so files are owned
# by root in the package.
#
#   scripts/mkapk.sh [output-dir]       (APK=/path/to/apk to override)
set -eu

APK=${APK:-apk}
TOP=$(cd "$(dirname "$0")/.." && pwd)
SRC=$TOP/luci-app-smsgate
OUT=$(mkdir -p "${1:-$TOP/out}" && cd "${1:-$TOP/out}" && pwd)
NAME=luci-app-smsgate

mkvar() { sed -n "s/^$1:=//p" "$SRC/Makefile" | head -n1; }
VERSION="$(mkvar PKG_VERSION)-r$(mkvar PKG_RELEASE)"
DEPENDS=$(sed -n '/^LUCI_DEPENDS:=/,/[^\\]$/p' "$SRC/Makefile" | sed 's/^LUCI_DEPENDS:=//; s/\\$//' |
	tr ' \t' '\n\n' | sed -n 's/^+//p' | tr '\n' ' ' | sed 's/ $//')
DESCRIPTION=$(sed -n '/^LUCI_DESCRIPTION:=/,/[^\\]$/p' "$SRC/Makefile" | sed 's/^LUCI_DESCRIPTION:=//; s/\\$//' |
	tr -s ' \t\n' ' ' | sed 's/^ //; s/ $//')

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
IDIR=$WORK/root
ADIR=$WORK/scripts
mkdir -p "$IDIR/www" "$ADIR"

cp -pR "$SRC/htdocs/." "$IDIR/www/"
cp -pR "$SRC/root/." "$IDIR/"

mkdir -p "$IDIR/lib/apk/packages"
(cd "$IDIR" && find . -type f -o -type l | sed 's,^\.,,' | sort) > "$WORK/list"
mv "$WORK/list" "$IDIR/lib/apk/packages/$NAME.list"

echo /etc/config/smsgate > "$IDIR/lib/apk/packages/$NAME.conffiles"
for f in $(cat "$IDIR/lib/apk/packages/$NAME.conffiles"); do
	echo "$f $(sha256sum "$IDIR$f" | cut -d' ' -f1)"
done > "$IDIR/lib/apk/packages/$NAME.conffiles_static"

# same scripts package-pack.mk generates, with luci.mk's postinst appended
cat > "$ADIR/post-install" <<'SH'
#!/bin/sh
[ "${IPKG_NO_SCRIPT}" = "1" ] && exit 0
[ -s ${IPKG_INSTROOT}/lib/functions.sh ] || exit 0
. ${IPKG_INSTROOT}/lib/functions.sh
export root="${IPKG_INSTROOT}"
export pkgname="luci-app-smsgate"
add_group_and_user
default_postinst
[ -n "${IPKG_INSTROOT}" ] || {
	rm -f /tmp/luci-indexcache.*
	rm -rf /tmp/luci-modulecache/
	/etc/init.d/rpcd reload 2>/dev/null
	exit 0
}
SH
{ echo '#!/bin/sh'; echo 'export PKG_UPGRADE=1'; sed '/^\s*#!/d' "$ADIR/post-install"; } > "$ADIR/post-upgrade"
cat > "$ADIR/pre-deinstall" <<'SH'
#!/bin/sh
[ -s ${IPKG_INSTROOT}/lib/functions.sh ] || exit 0
. ${IPKG_INSTROOT}/lib/functions.sh
export root="${IPKG_INSTROOT}"
export pkgname="luci-app-smsgate"
default_prerm
SH

SOURCE_DATE_EPOCH=0 "$APK" mkpkg \
	--info "name:$NAME" \
	--info "version:$VERSION" \
	--info "description:$DESCRIPTION" \
	--info "arch:noarch" \
	--info "license:$(mkvar PKG_LICENSE)" \
	--info "origin:feeds/luci/applications/$NAME" \
	--info "url:$(mkvar LUCI_URL)" \
	--info "maintainer:$(mkvar PKG_MAINTAINER)" \
	--script "post-install:$ADIR/post-install" \
	--script "post-upgrade:$ADIR/post-upgrade" \
	--script "pre-deinstall:$ADIR/pre-deinstall" \
	--info "depends:$DEPENDS" \
	--files "$IDIR" \
	--output "$OUT/$NAME-$VERSION.apk"

echo "$OUT/$NAME-$VERSION.apk"
