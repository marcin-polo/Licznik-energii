#!/usr/bin/env bash
set -euo pipefail

# Run as root on Debian 13 (trixie), freshly installed machine (kiosk + Licznik-energii app).
# Usage (from a clone of this repository):
#   sudo bash deploy/setup-kiosk.sh
# Or copy the script to the target machine and run it from anywhere.
#
# The script clones/updates the application from git automatically:
#   REPO_URL=https://github.com/marcin-polo/Licznik-energii.git
#   REPO_BRANCH=main
# You can override them, e.g.:
#   REPO_DIR=/opt/Licznik-energii REPO_BRANCH=main sudo -E bash setup-kiosk.sh

if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
  echo "ERROR: run as root (sudo)." >&2
  exit 1
fi

REPO_URL="${REPO_URL:-https://github.com/marcin-polo/Licznik-energii.git}"
REPO_BRANCH="${REPO_BRANCH:-main}"
REPO_DIR="${REPO_DIR:-/home/marcin/Licznik-energii}"
KIOSK_USER="${KIOSK_USER:-kiosk}"
ENV_FILE="/etc/licznik-energii.env"

echo "==> [1/8] apt update + packages"
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends \
  git ca-certificates \
  openssh-server \
  php-cli php-sqlite3 php-mbstring \
  lightdm openbox xserver-xorg xinit x11-xserver-utils curl kbd

# Debian 13 ships 'chromium'; older releases only have 'chromium-browser'.
apt-get install -y --no-install-recommends chromium || {
  echo "WARN: 'chromium' package install failed, trying chromium-browser..." >&2
  apt-get install -y --no-install-recommends chromium-browser
}

echo "==> Enable ssh"
systemctl enable --now ssh

echo "==> [2/8] clone/update Licznik-energii from git"
# The repo may have been cloned by another user before; allow root to operate on it.
git config --global --add safe.directory "$REPO_DIR" 2>/dev/null || true
if [[ -d "$REPO_DIR/.git" ]]; then
  echo "Repo already present: $REPO_DIR"
  git -C "$REPO_DIR" remote set-url origin "$REPO_URL"
  if ! git -C "$REPO_DIR" pull --ff-only origin "$REPO_BRANCH"; then
    echo "WARN: git pull failed (local changes or diverged branch)." >&2
    echo "WARN: leaving the existing checkout untouched; fix it manually if needed." >&2
  fi
elif [[ -e "$REPO_DIR" ]]; then
  echo "ERROR: $REPO_DIR exists but is not a git repository." >&2
  echo "Move it away or run with REPO_DIR=/some/other/path." >&2
  exit 1
else
  mkdir -p "$(dirname "$REPO_DIR")"
  echo "Cloning $REPO_URL ($REPO_BRANCH) -> $REPO_DIR"
  git clone --branch "$REPO_BRANCH" "$REPO_URL" "$REPO_DIR"
fi

echo "==> [3/8] /etc/licznik-energii.env"
if [[ ! -f "$ENV_FILE" ]]; then
  cat > "$ENV_FILE" <<EOF
TZ=Europe/Warsaw
STATE_FILE=$REPO_DIR/data/state.json
DB_FILE=$REPO_DIR/data/energy.sqlite
CONFIG_DIR=$REPO_DIR/config

# Meter (can be overridden later in /admin.php)
METER_TYPE=orno_we517
METER_HOST=192.168.5.10
METER_PORT=502
METER_SLAVE=1
POLL_INTERVAL=1
MODBUS_TIMEOUT=2.0
DEMAND_MINUTES=15
EOF
  echo "Created $ENV_FILE (edit if needed: nano $ENV_FILE)"
else
  echo "$ENV_FILE already exists, leaving as-is."
fi

echo "==> [4/8] permissions for data/config"
mkdir -p "$REPO_DIR/data" "$REPO_DIR/config"
chown -R root:root "$REPO_DIR" || true
chmod 775 "$REPO_DIR/data" "$REPO_DIR/config" || true

echo "==> [5/8] install scripts to /usr/local/bin and systemd units"
cat > /usr/local/bin/show-ip-then-wait.sh <<'SH'
#!/bin/sh
set -eu

TTYDEV="/dev/tty1"
export TERM=linux

# Make sure tty1 is the visible VT while we print.
chvt 1 2>/dev/null || true

clear_screen() {
  printf '\033[H\033[2J' >"$TTYDEV" 2>/dev/null || true
}

ip_addr() {
  # Prefer the interface that carries the default route, so we do not pick
  # docker0/virbr0 or some other unrelated address.
  dev="$(ip -4 route show default 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="dev") {print $(i+1); exit}}')"
  if [ -n "${dev:-}" ]; then
    ip -4 addr show dev "$dev" scope global 2>/dev/null | awk '/inet /{print $2; exit}' | cut -d/ -f1
  else
    ip -4 addr show scope global 2>/dev/null | awk '/inet /{print $2; exit}' | cut -d/ -f1
  fi
}

print_waiting() {
  clear_screen
  {
    echo "========================================"
    echo "  Licznik energii - kiosk"
    echo "========================================"
    echo ""
    echo "  Czekam na adres IP..."
    echo "========================================"
  } >"$TTYDEV" 2>/dev/null || true
}

print_ready() {
  clear_screen
  {
    echo "========================================"
    echo "  Licznik energii - kiosk"
    echo "========================================"
    echo ""
    if [ -n "${IP:-}" ]; then
      echo "  Adres IP: $IP"
      echo "  Panel/admin: http://${IP}:8080/admin.php"
      echo "  Kiosk:       http://${IP}:8080/kiosk"
    else
      echo "  Brak adresu IP (sprawdz siec)"
    fi
    echo ""
    echo "  Uruchamiam kiosk za 3 sekundy..."
    echo "========================================"
  } >"$TTYDEV" 2>/dev/null || true
}

print_waiting

IP=""
for i in $(seq 1 30); do
  IP="$(ip_addr || true)"
  if [ -n "$IP" ]; then
    break
  fi
  sleep 1
done

print_ready
sleep 3
SH
chmod 0755 /usr/local/bin/show-ip-then-wait.sh

cat > /usr/local/bin/kiosk-start.sh <<'SH'
#!/bin/sh
set -eu

if command -v xset >/dev/null 2>&1; then
  xset s off 2>/dev/null || true
  xset s noblank 2>/dev/null || true
  xset -dpms 2>/dev/null || true
fi

for i in $(seq 1 180); do
  if curl -fsS "http://127.0.0.1:8080/api.php" >/dev/null 2>&1; then
    break
  fi
  sleep 1
done

if command -v chromium >/dev/null 2>&1; then
  BROWSER="chromium"
elif command -v chromium-browser >/dev/null 2>&1; then
  BROWSER="chromium-browser"
else
  echo "Chromium not found" >&2
  exit 1
fi

exec "$BROWSER" \
  --kiosk \
  --no-first-run \
  --noerrdialogs \
  --disable-infobars \
  --disable-session-crashed-bubble \
  --check-for-update-interval=31536000 \
  --password-store=basic \
  --autoplay-policy=no-user-gesture-required \
  "http://127.0.0.1:8080/kiosk"
SH
chmod 0755 /usr/local/bin/kiosk-start.sh

# Important: Before=display-manager.service is what makes the IP visible.
# Without it systemd starts LightDM in parallel and it switches to tty7 almost
# immediately, hiding the text printed on tty1.
cat > /etc/systemd/system/kiosk-show-ip.service <<'UNIT'
[Unit]
Description=Show IP on tty1 for 3 seconds before kiosk
After=network-online.target
Wants=network-online.target
Before=display-manager.service getty@tty1.service
Conflicts=getty@tty1.service
ConditionPathExists=/dev/tty1

[Service]
Type=oneshot
ExecStart=/usr/local/bin/show-ip-then-wait.sh
StandardOutput=tty
StandardError=tty
TTYPath=/dev/tty1
TTYReset=yes
TTYVTDisallocate=no

[Install]
WantedBy=multi-user.target
UNIT

cat > /etc/systemd/system/licznik-web.service <<UNIT
[Unit]
Description=Licznik energii - web (PHP built-in server)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
WorkingDirectory=$REPO_DIR
EnvironmentFile=$ENV_FILE
ExecStart=/usr/bin/php -S 0.0.0.0:8080 -t public public/router.php
Restart=always
RestartSec=2
User=root
Group=root

[Install]
WantedBy=multi-user.target
UNIT

cat > /etc/systemd/system/licznik-poller.service <<UNIT
[Unit]
Description=Licznik energii - poller (Modbus)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
WorkingDirectory=$REPO_DIR
EnvironmentFile=$ENV_FILE
ExecStart=/usr/bin/php $REPO_DIR/bin/poller.php
Restart=always
RestartSec=2
User=root
Group=root

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable licznik-web.service licznik-poller.service
systemctl enable kiosk-show-ip.service
# The kiosk does not need a login prompt on tty1; it would overwrite the IP.
systemctl disable --now getty@tty1.service 2>/dev/null || true

echo "==> [6/8] user $KIOSK_USER"
export PATH="/usr/sbin:/sbin:$PATH"
if ! command -v useradd >/dev/null 2>&1 && ! command -v adduser >/dev/null 2>&1; then
  echo "Installing passwd/adduser for user management..."
  apt-get install -y --no-install-recommends passwd adduser || true
fi
if ! id -u "$KIOSK_USER" >/dev/null 2>&1; then
  if command -v adduser >/dev/null 2>&1; then
    adduser --disabled-password --gecos "Kiosk" "$KIOSK_USER"
  elif command -v useradd >/dev/null 2>&1; then
    useradd -m -s /bin/bash "$KIOSK_USER"
    passwd -l "$KIOSK_USER" >/dev/null 2>&1 || true
  else
    echo "ERROR: neither adduser nor useradd available after attempting install." >&2
    exit 1
  fi
else
  echo "User $KIOSK_USER already exists."
fi

echo "==> [7/8] LightDM autologin + Openbox autostart"
install -d -m 0755 /etc/lightdm/lightdm.conf.d
cat > /etc/lightdm/lightdm.conf.d/50-kiosk-autologin.conf <<CONF
[Seat:*]
autologin-user=$KIOSK_USER
autologin-session=openbox
CONF

KIOSK_HOME="$(getent passwd "$KIOSK_USER" | cut -d: -f6)"
install -d -m 0755 "$KIOSK_HOME/.config/openbox"
cat > "$KIOSK_HOME/.config/openbox/autostart" <<'SH'
#!/bin/sh
/usr/local/bin/kiosk-start.sh &
SH
chmod 0755 "$KIOSK_HOME/.config/openbox/autostart"
chown -R "$KIOSK_USER:$KIOSK_USER" "$KIOSK_HOME/.config"

systemctl set-default graphical.target || true

echo "==> [8/8] start services now (web/poller)"
systemctl restart licznik-web.service || systemctl start licznik-web.service || true
systemctl restart licznik-poller.service || systemctl start licznik-poller.service || true

echo ""
echo "=== DONE ==="
echo "1) Repo: $REPO_DIR (branch: $REPO_BRANCH)"
echo "2) Edit meter/network if needed: $ENV_FILE"
echo "3) Check services: systemctl status licznik-web.service licznik-poller.service --no-pager"
echo "4) Test web: curl -s http://127.0.0.1:8080/api.php | head -c 120; echo"
echo "5) Reboot: reboot"
echo "After reboot: kiosk user should autologin to Openbox and open Chromium to http://127.0.0.1:8080/kiosk"
echo "The IP is shown on tty1 for 3 seconds, then LightDM switches to tty7."
