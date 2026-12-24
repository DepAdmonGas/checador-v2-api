#!/bin/bash
set -euo pipefail

if [[ ${EUID:-$(id -u)} -ne 0 ]]; then
  echo "INSTALL_REQUIRES_ROOT" >&2
  exit 2
fi

PACKAGE_DIR="$(cd -- "$(dirname -- "$0")" && pwd -P)"
"$PACKAGE_DIR/PREFLIGHT_READ_ONLY.sh"
SERVICE_USER=checador-journey-prod
SERVICE_GROUP=checador-journey-prod
API_DIR=/var/www/vhosts/admongas.com.mx/api.admongas.com.mx
SYSTEMD_DIR=/etc/systemd/system
WRAPPER_DIR=/usr/local/libexec
STATE_DIR=/var/lib/checador/journey-prod

getent passwd "$SERVICE_USER" >/dev/null
getent group "$SERVICE_GROUP" >/dev/null
test -x /opt/plesk/php/8.4/bin/php
test -f "$API_DIR/scripts/journey_processor.php"

for target in \
  "$SYSTEMD_DIR/checador-journey-prod.service" \
  "$SYSTEMD_DIR/checador-journey-prod.timer" \
  "$WRAPPER_DIR/checador-journey-prod" \
  "$STATE_DIR"; do
  if [[ -e "$target" || -L "$target" ]]; then
    echo "INSTALL_DESTINATION_EXISTS: $target" >&2
    exit 3
  fi
done
test -d /var/lib/checador
test ! -L /var/lib/checador
test "$(stat -c '%u' /var/lib/checador)" -eq 0
if find /var/lib/checador -maxdepth 0 -perm /0022 -print -quit | grep -q .; then
  echo "STATE_PARENT_PERMISSIONS_DENIED" >&2
  exit 4
fi

install_noreplace() {
  local source=$1 destination=$2 owner=$3 group=$4 mode=$5 temp
  temp="$(mktemp "${destination}.tmp.XXXXXX")"
  rm -f -- "$temp"
  install -o "$owner" -g "$group" -m "$mode" "$source" "$temp"
  if ! ln -- "$temp" "$destination" 2>/dev/null; then
    rm -f -- "$temp"
    echo "INSTALL_DESTINATION_RACED_OR_EXISTS: $destination" >&2
    exit 3
  fi
  rm -f -- "$temp"
}

install_noreplace "$PACKAGE_DIR/checador-journey-prod.service" "$SYSTEMD_DIR/checador-journey-prod.service" root root 0644
install_noreplace "$PACKAGE_DIR/checador-journey-prod.timer" "$SYSTEMD_DIR/checador-journey-prod.timer" root root 0644
install_noreplace "$PACKAGE_DIR/checador-journey-prod" "$WRAPPER_DIR/checador-journey-prod" root root 0755
mkdir -- "$STATE_DIR"
chown "$SERVICE_USER:$SERVICE_GROUP" "$STATE_DIR"
chmod 0700 "$STATE_DIR"

systemctl daemon-reload
echo "Installed disabled unit and timer definitions. No enable/start/restart was run."
echo "PRODUCTION_JOURNEY_INSTALL_DISABLED=PASS"
