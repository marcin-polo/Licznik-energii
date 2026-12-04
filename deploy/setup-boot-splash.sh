#!/usr/bin/env bash
set -Eeuo pipefail

# Quiet Debian boot: hide the GRUB menu, silence kernel messages and show a
# Plymouth splash/theme until LightDM starts. The kiosk app then shows the
# machine IP in its corner badge for the first 15 seconds.
#
# Run after deploy/setup-kiosk.sh, as root:
#   sudo bash deploy/setup-boot-splash.sh
#
# Optional environment:
#   PLYMOUTH_THEME=spinner      Plymouth theme (default: spinner)
#   GRUB_TIMEOUT=0              GRUB menu timeout
#   GRUB_TIMEOUT_STYLE=hidden   GRUB menu style (menu/countdown/hidden)
#   AUTO_REBOOT=1               reboot after a successful run
#   LOG_FILE=/var/log/setup-boot-splash.log
#
# Boot sequence: Plymouth splash/logo -> LightDM -> kiosk app (IP badge).

if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
  echo "ERROR: run as root (sudo)." >&2
  exit 1
fi

export PATH="/usr/sbin:/sbin:$PATH"

LOG_FILE="${LOG_FILE:-/var/log/setup-boot-splash.log}"
mkdir -p "$(dirname "$LOG_FILE")"
touch "$LOG_FILE"
exec > >(tee -a "$LOG_FILE") 2>&1
trap 'rc=$?; echo "ERROR: setup-boot-splash failed (exit $rc). See $LOG_FILE" >&2' ERR

PLYMOUTH_THEME="${PLYMOUTH_THEME:-spinner}"
GRUB_TIMEOUT="${GRUB_TIMEOUT:-0}"
GRUB_TIMEOUT_STYLE="${GRUB_TIMEOUT_STYLE:-hidden}"
GRUB_FILE="${GRUB_FILE:-/etc/default/grub}"
AUTO_REBOOT="${AUTO_REBOOT:-0}"
CMDLINE_EXTRA="quiet splash loglevel=3 vt.global_cursor_default=0 systemd.show_status=0"

echo
echo "===== $(date -Is) setup-boot-splash start ====="

echo "==> [1/4] install Plymouth"
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends plymouth plymouth-themes

echo "==> [2/4] select Plymouth theme: $PLYMOUTH_THEME"
if ! plymouth-set-default-theme -l | grep -qx "$PLYMOUTH_THEME"; then
  echo "ERROR: Plymouth theme '$PLYMOUTH_THEME' not found. Available:" >&2
  plymouth-set-default-theme -l >&2 || true
  exit 1
fi
plymouth-set-default-theme -R "$PLYMOUTH_THEME"
actual_theme="$(plymouth-set-default-theme)"
echo "Active Plymouth theme: $actual_theme"

echo "==> [3/4] GRUB: hide menu and quiet kernel command line"
if [[ ! -f "$GRUB_FILE" ]]; then
  echo "ERROR: $GRUB_FILE not found; this script supports GRUB only." >&2
  exit 1
fi

backup="${GRUB_FILE}.bak.$(date +%Y%m%d-%H%M%S)"
cp -a "$GRUB_FILE" "$backup"
echo "Backup: $backup"

set_grub_value() {
  local key="$1" value="$2"
  if grep -qE "^[[:space:]]*${key}=" "$GRUB_FILE"; then
    sed -i -E "s|^[[:space:]]*${key}=.*|${key}=${value}|" "$GRUB_FILE"
  else
    printf '%s=%s\n' "$key" "$value" >> "$GRUB_FILE"
  fi
}

set_grub_value "GRUB_TIMEOUT" "$GRUB_TIMEOUT"
set_grub_value "GRUB_TIMEOUT_STYLE" "$GRUB_TIMEOUT_STYLE"

# Preserve unrelated kernel parameters (resume=, driver options, etc.) and
# replace only the quiet/splash-related ones.
current_cmdline=""
if grep -qE '^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT="' "$GRUB_FILE"; then
  current_cmdline="$(sed -n 's/^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT="\([^"]*\)".*/\1/p' "$GRUB_FILE" | tail -n 1)"
elif grep -qE "^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT='" "$GRUB_FILE"; then
  current_cmdline="$(sed -n "s/^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT='\([^']*\)'.*/\1/p" "$GRUB_FILE" | tail -n 1)"
elif grep -qE '^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT=' "$GRUB_FILE"; then
  current_cmdline="$(sed -n 's/^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT=//p' "$GRUB_FILE" | tail -n 1)"
fi

tokens=()
if [[ -n "$current_cmdline" ]]; then
  read -r -a tokens <<< "$current_cmdline"
fi

keep=()
if (( ${#tokens[@]} )); then
  for token in "${tokens[@]}"; do
    case "$token" in
      quiet|splash|loglevel=*|vt.global_cursor_default=*|systemd.show_status=*) ;;
      *) keep+=("$token") ;;
    esac
  done
fi

new_cmdline=""
if (( ${#keep[@]} )); then
  new_cmdline="${keep[*]} "
fi
new_cmdline+="$CMDLINE_EXTRA"

new_line="GRUB_CMDLINE_LINUX_DEFAULT=\"$new_cmdline\""
escaped_line="${new_line//\\/\\\\}"
escaped_line="${escaped_line//&/\\&}"
escaped_line="${escaped_line//|/\\|}"

if grep -qE '^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT=' "$GRUB_FILE"; then
  sed -i -E "s|^[[:space:]]*GRUB_CMDLINE_LINUX_DEFAULT=.*|${escaped_line}|" "$GRUB_FILE"
else
  printf '%s\n' "$new_line" >> "$GRUB_FILE"
fi

echo "GRUB_CMDLINE_LINUX_DEFAULT=\"$new_cmdline\""
update-grub

echo "==> [4/4] Plymouth/LightDM handoff"
if systemctl cat kiosk-show-ip.service >/dev/null 2>&1; then
  # Backward compatibility: older installs printed IP on tty1 and need Plymouth
  # stopped before that unit writes to the console.
  cat > /usr/local/bin/stop-boot-splash.sh <<'SH'
#!/bin/sh
set -eu

# Stop the graphical boot splash so kiosk-show-ip can print on tty1.
if ! command -v plymouth >/dev/null 2>&1; then
  exit 0
fi

plymouth quit >/dev/null 2>&1 || true
for i in $(seq 1 50); do
  if ! plymouth --ping >/dev/null 2>&1; then
    exit 0
  fi
  sleep 0.1
done
exit 0
SH
  chmod 0755 /usr/local/bin/stop-boot-splash.sh

  install -d -m 0755 /etc/systemd/system/kiosk-show-ip.service.d
  cat > /etc/systemd/system/kiosk-show-ip.service.d/10-plymouth.conf <<'UNIT'
[Unit]
After=plymouth-start.service
Before=plymouth-quit.service

[Service]
ExecStartPre=/usr/local/bin/stop-boot-splash.sh
UNIT
  systemctl daemon-reload
  echo "kiosk-show-ip.service: drop-in installed"
else
  echo "No kiosk-show-ip.service: LightDM stops Plymouth, then the kiosk app shows IP."
fi

echo ""
echo "=== DONE ==="
echo "Log: $LOG_FILE"
echo "Theme: $actual_theme"
echo "Kernel cmdline: $new_cmdline"
echo "GRUB backup: $backup"
echo "After reboot: Plymouth splash/logo -> LightDM -> kiosk app (IP badge)"
if [[ "$AUTO_REBOOT" == "1" ]]; then
  echo "AUTO_REBOOT=1: rebooting now"
  sync
  sleep 1
  systemctl reboot
else
  echo "Reboot: reboot"
fi
