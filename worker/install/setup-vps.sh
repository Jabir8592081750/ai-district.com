#!/usr/bin/env bash
# AI District – Outlook browser worker installer for a fresh Ubuntu 22.04/24.04 VPS.
#
# What it sets up:
#   * Node.js 20 + Playwright Chromium (a real, visible browser profile)
#   * A virtual screen (Xvfb :99) with a light window manager
#   * x11vnc (localhost only) + noVNC, so you can watch/use that browser from your own browser
#   * Caddy with automatic HTTPS and a login prompt in front of noVNC
#   * systemd services that restart everything on reboot or crash
#
# Usage (as root on the VPS):
#   git clone https://github.com/<owner>/ai-district.com.git /opt/ai-district-src
#   bash /opt/ai-district-src/worker/install/setup-vps.sh worker.ai-district.com
#
# Before running: point a DNS "A" record for the hostname at this VPS's IP address.
# The script prints a generated viewer password ONCE on this console. Nobody else sees it.
# It never asks for, or stores, any Microsoft password.
set -euo pipefail

HOST="${1:-}"
if [[ -z "$HOST" ]]; then
  echo "Usage: $0 <viewer-hostname>   e.g. $0 worker.ai-district.com" >&2
  exit 1
fi
if [[ $EUID -ne 0 ]]; then
  echo "Run as root (sudo -i)." >&2
  exit 1
fi

SRC_DIR="$(cd "$(dirname "$0")/.." && pwd)"     # .../worker
APP_DIR=/opt/aid-worker
SVC_USER=aidworker
VIEW_USER=sheikha

echo "==> Installing system packages"
export DEBIAN_FRONTEND=noninteractive
apt-get update -y
apt-get install -y curl ca-certificates gnupg debian-keyring debian-archive-keyring apt-transport-https \
  xvfb x11vnc fluxbox novnc websockify fonts-noto fonts-noto-color-emoji ufw

if ! command -v node >/dev/null || [[ "$(node -v | cut -d. -f1 | tr -d v)" -lt 20 ]]; then
  echo "==> Installing Node.js 20"
  curl -fsSL https://deb.nodesource.com/setup_20.x | bash -
  apt-get install -y nodejs
fi

if ! command -v caddy >/dev/null; then
  echo "==> Installing Caddy"
  curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/gpg.key | gpg --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
  curl -1sLf https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt > /etc/apt/sources.list.d/caddy-stable.list
  apt-get update -y
  apt-get install -y caddy
fi

echo "==> Creating service user and copying worker"
id "$SVC_USER" >/dev/null 2>&1 || useradd --system --create-home --shell /usr/sbin/nologin "$SVC_USER"
mkdir -p "$APP_DIR"
rsync -a --delete --exclude node_modules --exclude .env --exclude profile "$SRC_DIR"/ "$APP_DIR"/ 2>/dev/null \
  || cp -r "$SRC_DIR"/. "$APP_DIR"/
mkdir -p "$APP_DIR/profile"
if [[ ! -f "$APP_DIR/.env" ]]; then
  cp "$APP_DIR/.env.example" "$APP_DIR/.env"
  sed -i "s#^PROFILE_DIR=.*#PROFILE_DIR=$APP_DIR/profile#; s#^HEADLESS=.*#HEADLESS=false#" "$APP_DIR/.env"
fi
chown -R "$SVC_USER:$SVC_USER" "$APP_DIR"
chmod 600 "$APP_DIR/.env"
chmod 700 "$APP_DIR/profile"

echo "==> Installing Node packages and Playwright Chromium"
npx --yes playwright@1.49 install-deps chromium
sudo -u "$SVC_USER" bash -c "cd $APP_DIR && npm ci --omit=dev || npm install --omit=dev"
sudo -u "$SVC_USER" bash -c "cd $APP_DIR && npx playwright install chromium"

echo "==> Writing systemd services"
cat > /etc/systemd/system/aid-xvfb.service <<EOF
[Unit]
Description=AI District virtual screen
[Service]
User=$SVC_USER
ExecStart=/usr/bin/Xvfb :99 -screen 0 1366x900x24 -nolisten tcp
Restart=always
[Install]
WantedBy=multi-user.target
EOF

cat > /etc/systemd/system/aid-wm.service <<EOF
[Unit]
Description=AI District window manager
After=aid-xvfb.service
Requires=aid-xvfb.service
[Service]
User=$SVC_USER
Environment=DISPLAY=:99
ExecStart=/usr/bin/fluxbox
Restart=always
[Install]
WantedBy=multi-user.target
EOF

cat > /etc/systemd/system/aid-vnc.service <<EOF
[Unit]
Description=AI District VNC (localhost only)
After=aid-xvfb.service
Requires=aid-xvfb.service
[Service]
User=$SVC_USER
ExecStart=/usr/bin/x11vnc -display :99 -localhost -rfbport 5900 -forever -shared -nopw -quiet
Restart=always
[Install]
WantedBy=multi-user.target
EOF

cat > /etc/systemd/system/aid-novnc.service <<EOF
[Unit]
Description=AI District noVNC viewer (localhost only, published through Caddy)
After=aid-vnc.service
Requires=aid-vnc.service
[Service]
User=$SVC_USER
ExecStart=/usr/bin/websockify --web /usr/share/novnc 127.0.0.1:6080 127.0.0.1:5900
Restart=always
[Install]
WantedBy=multi-user.target
EOF

cat > /etc/systemd/system/aid-worker.service <<EOF
[Unit]
Description=AI District Outlook browser worker (never sends email)
After=network-online.target aid-wm.service
Wants=network-online.target
Requires=aid-xvfb.service
[Service]
User=$SVC_USER
WorkingDirectory=$APP_DIR
Environment=DISPLAY=:99
ExecStart=/usr/bin/node src/index.js
Restart=always
RestartSec=10
NoNewPrivileges=true
[Install]
WantedBy=multi-user.target
EOF

echo "==> Configuring HTTPS viewer at https://$HOST"
VIEW_PASS="$(head -c 18 /dev/urandom | base64 | tr -d '/+=' | cut -c1-20)"
VIEW_HASH="$(caddy hash-password --plaintext "$VIEW_PASS")"
cat > /etc/caddy/Caddyfile <<EOF
$HOST {
  basic_auth {
    $VIEW_USER $VIEW_HASH
  }
  header {
    Strict-Transport-Security "max-age=31536000"
    X-Frame-Options "SAMEORIGIN"
    Referrer-Policy "no-referrer"
  }
  redir / /vnc.html?autoconnect=1&resize=scale&path=websockify 302
  reverse_proxy 127.0.0.1:6080
}
EOF

echo "==> Firewall: allow SSH and HTTPS only"
ufw allow OpenSSH >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443/tcp >/dev/null
ufw --force enable >/dev/null

systemctl daemon-reload
systemctl enable --now aid-xvfb aid-wm aid-vnc aid-novnc
systemctl restart caddy
systemctl enable aid-worker

cat <<EOF

============================================================
 Install finished.

 1. Viewer:   https://$HOST
    Username: $VIEW_USER
    Password: $VIEW_PASS
    (Shown once. Save it in your password manager now.)

 2. Pair the worker:
    - In AI District: Settings -> Outlook worker -> Create worker token.
    - On this VPS:   nano $APP_DIR/.env
      set AID_URL=https://ai-district.com and paste the token into AID_WORKER_TOKEN
    - Then:          systemctl start aid-worker
                     journalctl -u aid-worker -f

 3. In AI District: Settings -> Outlook worker -> save the viewer URL https://$HOST
    then Work Emails -> Connect Outlook, and sign in to Microsoft yourself
    in the viewer (password and MFA are typed by you, never stored by AI District).
============================================================
EOF
