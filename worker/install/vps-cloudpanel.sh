#!/usr/bin/env bash
# AI District – move the website + database to a Hostinger VPS running CloudPanel, and install the
# Outlook helper next to it. Run as root on the VPS, from a clone of the repo:
#
#   bash worker/install/vps-cloudpanel.sh <shared-ssh-ip> [shared-ssh-port]
#
# * Creates the CloudPanel site ai-district.com (PHP 8.3) and its own database aidistrict
#   (random password generated here, written only to the private config file).
# * Copies config, storage and a fresh database backup from the old shared hosting over SSH.
#   You type the shared-hosting SSH password once at the prompt; it is not saved.
# * Never touches any other site or database (feelme stays on the shared hosting).
# * Old site stays live until the DNS is switched, so this is fully reversible.
set -euo pipefail

SHARED_IP="${1:?Usage: $0 <shared-ssh-ip> [port]}"
SHARED_PORT="${2:-65002}"
SHARED_USER=u464158444
SHARED_BASE=domains/ai-district.com
DOMAIN=ai-district.com
WORKER_DOMAIN=worker.ai-district.com
SITE_USER=aidistrict
DB_NAME=aidistrict   # CloudPanel allows letters/digits/hyphens only
HOME_DIR=/home/$SITE_USER
APP=$HOME_DIR/htdocs/$DOMAIN
ENV_FILE=$HOME_DIR/htdocs/ai-district.env
STORAGE=$HOME_DIR/htdocs/ai-district-storage
SRC="$(cd "$(dirname "$0")/../.." && pwd)"
PHP=/usr/bin/php8.3
IMPORT=/root/aid-import
rand() { openssl rand -base64 33 | tr -d '/+=' | cut -c1-28; }

[[ $EUID -eq 0 ]] || { echo "Run as root." >&2; exit 1; }
command -v clpctl >/dev/null || { echo "CloudPanel (clpctl) not found." >&2; exit 1; }

echo "==> 1/7 Copying config, storage and a fresh DB backup from shared hosting"
echo "    (enter the shared-hosting SSH password when asked)"
mkdir -p "$IMPORT"; chmod 700 "$IMPORT"
if [[ -f "$IMPORT/ai-district.env" ]] && ls "$IMPORT"/ai-district-storage/backups/*.sql.gz >/dev/null 2>&1; then
  echo "    already copied earlier – reusing $IMPORT"
else
  SOCK=/root/.aid-ssh.sock
  ssh -o StrictHostKeyChecking=accept-new -M -S "$SOCK" -fnNT -p "$SHARED_PORT" "$SHARED_USER@$SHARED_IP"
  trap 'ssh -S "$SOCK" -O exit x 2>/dev/null || true' EXIT
  ssh -S "$SOCK" x "/usr/bin/php $SHARED_BASE/public_html/bin/backup.php"
  ssh -S "$SOCK" x "tar czf - -C $SHARED_BASE ai-district.env ai-district-storage" | tar xzf - -C "$IMPORT"
fi
DUMP="$(ls -t "$IMPORT"/ai-district-storage/backups/*.sql.gz | head -1)"
echo "    latest backup: $DUMP"

echo "==> 2/7 Creating CloudPanel site and database"
if [[ ! -d "$APP" ]]; then
  clpctl site:add:php --domainName=$DOMAIN --phpVersion=8.3 --vhostTemplate='Generic' \
    --siteUser=$SITE_USER --siteUserPassword="$(rand)"
fi
DB_PASS="$(rand)"
if [[ ! -f $HOME_DIR/.aid-db-created ]]; then
  clpctl db:add --domainName=$DOMAIN --databaseName=$DB_NAME --databaseUserName=$SITE_USER \
    --databaseUserPassword="$DB_PASS"
  touch $HOME_DIR/.aid-db-created
  NEW_DB=1
else
  NEW_DB=0
fi

echo "==> 3/7 Installing code"
rm -rf "$APP.new"; cp -a "$SRC" "$APP.new"
rm -rf "$APP"; mv "$APP.new" "$APP"
git -C "$APP" config --global --add safe.directory "$APP" || true

echo "==> 4/7 Writing config (outside the web folder)"
if [[ ! -f "$ENV_FILE" ]]; then
  cp "$IMPORT/ai-district.env" "$ENV_FILE"
  sed -i "s#^DB_HOST=.*#DB_HOST=127.0.0.1#; s#^DB_DATABASE=.*#DB_DATABASE=$DB_NAME#; s#^DB_REQUIRED_SUFFIX=.*#DB_REQUIRED_SUFFIX=$DB_NAME#; s#^DB_USERNAME=.*#DB_USERNAME=$SITE_USER#; s#^STORAGE_PATH=.*#STORAGE_PATH=$STORAGE#" "$ENV_FILE"
  grep -q '^DB_REQUIRED_SUFFIX=' "$ENV_FILE" || echo "DB_REQUIRED_SUFFIX=$DB_NAME" >> "$ENV_FILE"
  sed -i "/^DB_PASSWORD=/d" "$ENV_FILE"; echo "DB_PASSWORD=$DB_PASS" >> "$ENV_FILE"
elif [[ $NEW_DB -eq 1 ]]; then
  sed -i "/^DB_PASSWORD=/d" "$ENV_FILE"; echo "DB_PASSWORD=$DB_PASS" >> "$ENV_FILE"
fi
mkdir -p "$STORAGE"; cp -a --update=none "$IMPORT/ai-district-storage/." "$STORAGE/"
chown -R $SITE_USER:$SITE_USER "$HOME_DIR/htdocs"
chmod 600 "$ENV_FILE"; chmod 700 "$STORAGE"

echo "==> 5/7 Importing database"
if [[ $NEW_DB -eq 1 ]]; then
  clpctl db:import --databaseName=$DB_NAME --file="$DUMP"
else
  echo "    database already existed – import skipped (re-run safety)"
fi
sudo -u $SITE_USER $PHP "$APP/bin/migrate.php"
sudo -u $SITE_USER $PHP "$APP/bin/check-isolation.php" || true

echo "==> 6/7 Web root, scheduler and auto-deploy"
VHOST=/etc/nginx/sites-enabled/$DOMAIN.conf
grep -q "root $APP/public;" "$VHOST" || sed -i "s#root $APP;#root $APP/public;#" "$VHOST"
grep -q "root $APP/public;" "$VHOST" || { echo "Could not set web root in $VHOST – set Root Directory to htdocs/$DOMAIN/public in CloudPanel." >&2; }
# Let's Encrypt writes challenges under the CloudPanel site root; expose them under public/ too.
mkdir -p "$APP/.well-known/acme-challenge"; ln -sfn ../.well-known "$APP/public/.well-known"
chown -h -R $SITE_USER:$SITE_USER "$APP/.well-known" "$APP/public/.well-known"
nginx -t && systemctl reload nginx
( crontab -u $SITE_USER -l 2>/dev/null | grep -v 'bin/cron.php' || true; echo "*/5 * * * * $PHP $APP/bin/cron.php >/dev/null 2>&1" ) | crontab -u $SITE_USER -
install -m 755 "$SRC/worker/install/aid-deploy.sh" /usr/local/bin/aid-deploy
( crontab -l 2>/dev/null | grep -v aid-deploy || true; echo "*/2 * * * * /usr/local/bin/aid-deploy >/dev/null 2>&1" ) | crontab -

echo "==> 7/7 Outlook helper + its sign-in screen site"
if [[ ! -f /etc/nginx/sites-enabled/$WORKER_DOMAIN.conf ]]; then
  clpctl site:add:reverse-proxy --domainName=$WORKER_DOMAIN --reverseProxyUrl='http://127.0.0.1:8791' \
    --siteUser=aidworker-site --siteUserPassword="$(rand)" || true
fi
SKIP_CADDY=1 bash "$SRC/worker/install/setup-vps.sh" "$WORKER_DOMAIN"

shred -u "$IMPORT/ai-district.env" 2>/dev/null || true
cat <<EOF

============================================================
 AI District is installed on this VPS (old site still live).
 Test before switching DNS:
   curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: $DOMAIN' http://127.0.0.1/login
 Then point the DNS A records of $DOMAIN, www and worker to this VPS,
 and run:  clpctl lets-encrypt:install:certificate --domainName=$DOMAIN --subjectAlternativeName=www.$DOMAIN
           clpctl lets-encrypt:install:certificate --domainName=$WORKER_DOMAIN
============================================================
EOF
