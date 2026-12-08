# Installing SMS Gateway on an OpenWrt router

This guide installs the router app (`luci-app-smsgate`) and connects it to your SMS Gateway server.

## What you need

- A router running **OpenWrt 24.10 or newer** (24.10 uses `opkg`; 25.x and snapshot builds use `apk`; the installer handles both).
- A **4G/LTE modem with an AT command port**, built in or on USB. The app talks to it with `sms_tool`.
- Internet on the router (4G, Wi-Fi client or a cable), so it can download packages.

### Which routers work

The app has no compiled code, so it runs on every CPU type. What matters is the modem.

| Router | Modem | AT port | Notes |
|---|---|---|---|
| Cudy LT500E v1 | Quectel EC200A | `/dev/ttyUSB1` | The router it was built on. |
| Cudy LT400E v1 | Quectel EC200A | `/dev/ttyUSB1` | Same modem and ports as the LT500E. Supported by OpenWrt snapshot builds. |
| Other Quectel modems (EC25, EG25, EP06, EM12…) | Quectel | often `/dev/ttyUSB2` | The installer finds the port. |
| Other modems with AT commands | any | varies | SMS, USSD and forwarding work. Set **New SMS detection** to *Check at a fixed interval* (instant detection uses a Quectel command). |

## Step 1: open a terminal on the router

**Windows:** open PowerShell and run (replace the address if your router uses another one):
```powershell
ssh root@192.168.1.1
```
Or use PuTTY: host `192.168.1.1`, port 22, user `root`.

**macOS/Linux:** `ssh root@192.168.1.1` in a terminal.

## Step 2: install

Paste this line and press Enter:
```sh
uclient-fetch -q -O - https://raw.githubusercontent.com/masudscloud/lt500e-smsgate/main/install.sh | sh
```
The installer:
1. updates the package lists,
2. downloads the latest release (`.apk` or `.ipk`, whichever your OpenWrt uses) and installs it with its dependencies (`sms-tool`, `curl`, ucode modules),
3. looks for the port where the modem answers `AT` and saves it,
4. starts the service.

At the end it prints `Modem found on /dev/ttyUSB…` and the installed version.

### Installing without the script

Download the package from the [latest release](https://github.com/masudscloud/lt500e-smsgate/releases/latest) on your computer, then copy it to the router. In PowerShell:

```powershell
# OpenWrt 25.x / snapshot (apk)
scp -O "$env:USERPROFILE\Downloads\luci-app-smsgate.apk" root@192.168.1.1:/tmp/
ssh root@192.168.1.1 "apk update && apk add --allow-untrusted /tmp/luci-app-smsgate.apk"

# OpenWrt 24.10 (opkg)
scp -O "$env:USERPROFILE\Downloads\luci-app-smsgate.ipk" root@192.168.1.1:/tmp/
ssh root@192.168.1.1 "opkg update && opkg install /tmp/luci-app-smsgate.ipk"
```
(`-O` makes `scp` work with the router's Dropbear SSH server.)

Not sure which one you have? Run `cat /etc/openwrt_release` on the router: `DISTRIB_RELEASE='24.10…'` means opkg, anything newer or `SNAPSHOT` means apk.

## Step 3: check the modem in LuCI

1. Open the router's web page and go to **Modem → SMS & USSD**. If the menu is missing, log out of LuCI and back in.
2. The status bar at the top shows the operator and signal. If it says the modem does not answer, open **Settings → General** and pick another port in **Modem AT port**.
3. In the same tab, **New SMS detection** sets how new SMS are found:
   - **Instantly** (Quectel modems): the modem reports each new SMS as it arrives.
   - **Check at a fixed interval**: the router reads the SIM every few seconds. Works with every modem.

## Step 4: connect it to your server

1. On the dashboard open **Devices → Add device** and choose **Router**.
2. In LuCI open **Settings → Server API**, turn it on and paste the server's API address (the dashboard shows it, e.g. `https://sms.example.com/api.php`). Press **Generate new secret**, then **Save & Apply**.
3. Copy the **Device ID** and **Shared secret** from LuCI into the dashboard form and press **Add device**.
4. Back in LuCI press **Test server**. It should answer with the server version.

The router now forwards new SMS to the server and takes jobs (send SMS, USSD) from it. With **Allow sending through the server** turned off, it still reports in every minute, so the dashboard shows it online.

## Updating and removing

```sh
smsgate-update                      # install the latest release
apk del luci-app-smsgate            # remove (OpenWrt 25.x / snapshot)
opkg remove luci-app-smsgate        # remove (OpenWrt 24.10)
```
Your settings in `/etc/config/smsgate` are kept on update.

## Troubleshooting

| Problem | What to check |
|---|---|
| `No modem answered` | `ls /dev/ttyUSB* /dev/ttyACM*` lists the ports. Try each one: `sms_tool -d /dev/ttyUSB2 at AT` should print `OK`. Close anything else using the port (ModemManager, another SMS app). |
| `timestamp out of range` on Test server | The router clock is wrong. Check **System → System → Time synchronization** (NTP) and the time zone. |
| `bad signature` | The secret in LuCI and on the dashboard differ. Copy it again. |
| `unknown device` | The Device ID is not on the dashboard yet, or has a typo. |
| USSD answers `+CUSD: 2` or nothing | Some operators do not offer USSD over 4G. SMS still works. |
