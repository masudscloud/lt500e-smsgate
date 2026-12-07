# SPDX-License-Identifier: GPL-2.0-only
#
# Copyright (C) 2026 Masud Rana

include $(TOPDIR)/rules.mk

PKG_NAME:=luci-app-smsgate
PKG_VERSION:=1.0.0
PKG_RELEASE:=1
PKG_LICENSE:=GPL-2.0-only
PKG_MAINTAINER:=Masud Rana <masudscloud@gmail.com>

LUCI_TITLE:=SMS, USSD and call gateway for LTE modems
LUCI_DESCRIPTION:=Read and send SMS, run USSD codes and ring numbers from LuCI. \
	Forwards incoming SMS to your own server (signed HTTP API) and to a Telegram bot, \
	and runs SMS/USSD/call jobs queued by the server or sent from Telegram.
LUCI_DEPENDS:=+luci-base +sms-tool +curl +ca-bundle +ucode +ucode-mod-fs +ucode-mod-uci \
	+ucode-mod-digest +ucode-mod-ubus +rpcd-mod-ucode +rpcd-mod-file +uhttpd
LUCI_PKGARCH:=all
LUCI_URL:=https://github.com/masudscloud/lt500e-smsgate
LUCI_MAINTAINER:=Masud Rana <masudscloud@gmail.com>

define Package/luci-app-smsgate/conffiles
/etc/config/smsgate
/etc/smsgate/
endef

include $(TOPDIR)/feeds/luci/luci.mk

# call BuildPackage - OpenWrt buildroot signature
