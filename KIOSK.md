# Debian kiosk deployment

This example uses one Debian machine as the application server and a mini PC as
the display. They can also be the same machine. The phone and kiosk must reach
the server over the local network; use the server's reserved DHCP address or a
local DNS name in place of `SERVER_IP` below. `/kiosk` is shared by all kiosk
clients, while `/d/moc` and other `/d/<name>` URLs remain independent.

## Application server

1. Install Docker Engine and the Docker Compose plugin using Docker's current
   Debian installation instructions. Confirm `docker compose version` works.
2. From the project directory run `docker compose up -d --build`. The default
   web port is 8080; `WEB_PORT` can change it. Configure the meter as needed in
   the admin panel or the optional `.env` file. Keep the `config` and `data`
   directories persistent and backed up; they contain settings and history.
3. Open `http://SERVER_IP:8080/admin.php` on the phone, log in, immediately
   change the default password in the password tab, and select an existing
   screen under "Ekran kiosku". Press "Zapisz". Open
   `http://SERVER_IP:8080/kiosk` to check it. Changes normally appear within
   a few seconds. If another admin saved meanwhile, refresh the panel and
   reapply your changes rather than overwriting them.

## All-in-one install (application server + kiosk on one Debian machine)

For a single mini PC that runs both the PHP application and the Chromium kiosk,
`deploy/setup-kiosk.sh` automates the steps in this document. It targets a fresh
Debian 13 (trixie) installation and must run as root:

```sh
sudo apt-get update
sudo apt-get install -y git
sudo git clone --branch main https://github.com/marcin-polo/Licznik-energii.git /home/marcin/Licznik-energii
sudo bash /home/marcin/Licznik-energii/deploy/setup-kiosk.sh
sudo reboot
```

The script:

- installs git, OpenSSH, PHP, LightDM, Openbox, Xorg and Chromium,
- clones or fast-forwards the project in `/home/marcin/Licznik-energii`,
- writes `/etc/licznik-energii.env` (only if missing) and keeps `data/` and
  `config/` outside git,
- installs `licznik-web.service` (PHP on port 8080) and `licznik-poller.service`,
- creates the unprivileged `kiosk` user and enables LightDM autologin to Openbox,
- starts Chromium in kiosk mode on `http://127.0.0.1:8080/kiosk?ip=...`; the
  `/kiosk` page shows the machine IP in the top-right corner for the first 15
  seconds while the dashboard works normally,
- keeps tty2 as an emergency console; its login banner shows the current IPv4
  address (and the admin/kiosk URLs),
- writes its output to `/var/log/setup-kiosk.log` and finishes with a health
  check of the web service and `/api.php` (a failed check exits non-zero).

Override defaults with environment variables, for example:

```sh
sudo REPO_DIR=/opt/Licznik-energii KIOSK_USER=kiosk bash deploy/setup-kiosk.sh
```

Meter settings and the application timezone can be supplied on the first run.
They are written to `/etc/licznik-energii.env` only when that file does not
exist yet; later changes belong in the file itself. Set `AUTO_REBOOT=1` to
reboot automatically after a successful setup:

```sh
sudo METER_TYPE=orno_we517 METER_HOST=192.168.5.10 METER_PORT=502 \
  METER_SLAVE=1 TZ=Europe/Warsaw AUTO_REBOOT=1 bash deploy/setup-kiosk.sh
```

After reboot, open `http://SERVER_IP:8080/admin.php` from the phone, change the
default password and select the kiosk screen as described above. The kiosk opens
with a small IP badge in the top-right corner for 15 seconds; the dashboard is
usable immediately. If the badge is missing, check that
`/usr/local/bin/kiosk-start.sh` passed `?ip=...` and use Ctrl+Alt+F2 to read the
current address from the tty2 login banner.

Use the manual "Mini PC" steps below when the application runs on a different
machine or the display uses another desktop/session.

## Updating an existing all-in-one installation

Check the actual checkout path and service names first. For the default setup:

```sh
sudo systemctl show licznik-web.service licznik-poller.service -p WorkingDirectory -p EnvironmentFiles
sudo git -C /home/marcin/Licznik-energii status --short --branch
sudo git -C /home/marcin/Licznik-energii remote -v
```

Back up the actual `config/`, `data/` and environment file before updating;
they may contain credentials. Stop the services before copying the SQLite data
directory to include a consistent database and WAL. Do not delete the checkout:
Git does not contain the local settings or energy history.

After confirming the paths and resolving any local changes, update and restart:

```sh
sudo systemctl stop licznik-poller.service licznik-web.service
sudo git -C /home/marcin/Licznik-energii pull --ff-only origin main
sudo systemctl start licznik-web.service licznik-poller.service
sudo systemctl status licznik-web.service licznik-poller.service --no-pager
```

If the pull fails, inspect the error and start the services again; do not reset
or clean the checkout. Refresh Chromium after a successful update. The screen
`/d/dzien-noc` is added to existing settings without replacing other screens;
choose it under "Ekran kiosku" and save to display it on `/kiosk`.

## Quiet boot with a Plymouth splash (optional)

After the all-in-one install, `deploy/setup-boot-splash.sh` can hide the normal
boot messages and show a Plymouth splash (spinner by default) until LightDM
starts and the kiosk app appears:

```sh
sudo bash deploy/setup-boot-splash.sh
sudo reboot
```

The script installs `plymouth` and `plymouth-themes`, selects the theme with
`plymouth-set-default-theme` (which writes `Theme=spinner` to
`/etc/plymouth/plymouthd.conf` and rebuilds the initramfs), and sets
`GRUB_TIMEOUT=0`, `GRUB_TIMEOUT_STYLE=hidden` plus `quiet splash loglevel=3
vt.global_cursor_default=0 systemd.show_status=0` on the kernel command line.
Other kernel parameters are preserved. It backs up `/etc/default/grub` before
editing and runs `update-grub`.

Debian's LightDM stops Plymouth during startup. On older installs that still
have `kiosk-show-ip.service`, the script also installs a drop-in that stops
Plymouth before the tty1 IP screen. Current installs use the app badge instead,
so the sequence is: splash/logo -> LightDM -> kiosk -> dashboard. The IP badge
is visible in the top-right corner for the first 15 seconds.

Choose another theme with `PLYMOUTH_THEME` (list them with
`plymouth-set-default-theme -l`) and optionally reboot automatically:

```sh
sudo PLYMOUTH_THEME=spinner AUTO_REBOOT=1 bash deploy/setup-boot-splash.sh
```

The GRUB menu is hidden; hold Shift during a BIOS boot or press Esc repeatedly
during a UEFI boot to show it when needed. Plymouth can behave differently on
some GPUs and virtual machines. If the screen stays black, switch to another
virtual terminal (Ctrl+Alt+F2) and restore the backup, for example:

```sh
sudo cp /etc/default/grub.bak.YYYYMMDD-HHMMSS /etc/default/grub
sudo update-grub
```

A custom logo instead of the spinner requires a Plymouth theme with an image;
the built-in `spinner` theme is enough to hide the boot messages.

## Mini PC

1. Install a supported Debian release, a lightweight graphical desktop/session,
   Chromium and the network tools appropriate to that desktop. Package and
   session names differ between Debian releases; check the available packages
   and confirm the Chromium executable with `command -v chromium` (some systems
   use `chromium-browser`). Do not run Chromium as root.
2. Create a dedicated unprivileged kiosk account. Enable graphical automatic
   login for that account in the chosen display manager, following its own
   documentation. Physical access to an auto-logged-in account grants access
   to that account, so restrict physical access and its permissions.
3. Test in that graphical session:

   ```sh
   chromium --kiosk --no-first-run http://SERVER_IP:8080/kiosk
   ```

   Substitute the executable found above. Configure the desktop's session
   autostart to run the same command after login. For desktops supporting the
   XDG autostart specification, create a launcher at
   `~/.config/autostart/meter-kiosk.desktop` for the kiosk user:

   ```ini
   [Desktop Entry]
   Type=Application
   Name=Meter kiosk
   Exec=chromium --kiosk --no-first-run http://SERVER_IP:8080/kiosk
   ```

   Create the parent directory if necessary and use the actual executable and
   address. Some minimal window managers do not process XDG autostart; use
   their documented session startup mechanism instead. Verify after reboot.
   Once the display page has loaded, it retries API requests after network loss.
   If Chromium starts before the server is reachable, its error page may need
   a manual reload; arrange startup ordering or a browser restart if unattended
   recovery from that situation is required.

## Network and power

- Connect the mini PC and phone to a trusted LAN or Wi-Fi with WPA2/WPA3 and a
  strong passphrase. Set up Wi-Fi with the chosen desktop/network manager; make
  the connection available before or at kiosk login. Check client isolation and
  firewall rules if the phone cannot reach the server. Avoid public Wi-Fi.
- The web service and display are not encrypted by default, and the admin
  password is sent over the connection. Do not expose port 8080 to the Internet.
  For untrusted networks use a VPN or a properly configured HTTPS reverse proxy
  with trusted certificates and restrict access to authorized devices. The
  public display/API is readable without login; protect the LAN accordingly.
- Disable automatic suspend, screen blanking and display power saving in the
  desktop/session power settings, including lid-close behavior if applicable.
  On X11, `xset s off` and `xset -dpms` can be added to session startup if
  supported; Wayland compositors have their own settings. Browser wake lock is
  not a substitute for OS power settings and may require HTTPS or localhost.
  Confirm the display stays on and recovers after reboot and network loss.
- Removing the selected screen clears the selection on save. The kiosk shows a
  message until another screen is selected; direct `/d/` links are unaffected.
