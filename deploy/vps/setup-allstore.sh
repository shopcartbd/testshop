#!/usr/bin/env bash
# AllStore — one-shot installer for a fresh Ubuntu 22.04 / 24.04 server.
#
#   bash setup-allstore.sh shop.example.com [install_dir]
#
# What it does (all idempotent — safe to re-run):
#   1. PHP 8.4 (cli + pgsql, curl, mbstring, xml, intl, sqlite3) from Ondrej's PPA
#   2. Caddy in front, automatic free HTTPS certificate for your domain
#   3. The app from GitHub into /var/www/allstore (or the dir you pass)
#   4. A systemd service running the app's own router on 127.0.0.1:8080
#      (PHP_CLI_SERVER_WORKERS for concurrency — the same router used locally,
#       which is what keeps src/, storage/, database/ and .env unreadable)
#   5. A firewall that only exposes 22 / 80 / 443
#
# It does NOT touch your data: the database stays in Supabase and the images
# stay in Cloudinary. Only the code is served from this machine.
set -euo pipefail

DOMAIN="${1:-}"
DIR="${2:-/var/www/allstore}"
REPO="${REPO:-https://github.com/shopcartbd/testshop.git}"
PHPV=8.4
PORT=8080

if [ -z "$DOMAIN" ]; then
  echo "Usage: bash setup-allstore.sh yourdomain.com [install_dir]" >&2
  exit 1
fi
if [ "$(id -u)" -ne 0 ]; then
  echo "Run as root (sudo -i first)." >&2
  exit 1
fi

export DEBIAN_FRONTEND=noninteractive

echo "==> [1/6] Base packages"
apt-get update -y
apt-get install -y curl ca-certificates gnupg git unzip lsb-release apt-transport-https software-properties-common ufw

echo "==> [2/6] PHP $PHPV"
if ! apt-cache policy "php${PHPV}-cli" 2>/dev/null | grep -q Candidate; then
  add-apt-repository -y ppa:ondrej/php
  apt-get update -y
fi
apt-get install -y "php${PHPV}-cli" "php${PHPV}-curl" "php${PHPV}-mbstring" \
  "php${PHPV}-pgsql" "php${PHPV}-xml" "php${PHPV}-intl" "php${PHPV}-sqlite3" \
  "php${PHPV}-opcache"
update-alternatives --set php "/usr/bin/php${PHPV}" >/dev/null 2>&1 || true

echo "==> [3/6] Caddy"
if ! command -v caddy >/dev/null 2>&1; then
  curl -1sLf "https://dl.cloudsmith.io/public/caddy/stable/gpg.key" \
    | gpg --dearmor -o /usr/share/keyrings/caddy-stable-archive-keyring.gpg
  curl -1sLf "https://dl.cloudsmith.io/public/caddy/stable/debian.deb.txt" \
    > /etc/apt/sources.list.d/caddy-stable.list
  apt-get update -y
  apt-get install -y caddy
fi

echo "==> [4/6] Application code"
mkdir -p "$(dirname "$DIR")"
if [ -d "$DIR/.git" ]; then
  git -C "$DIR" fetch --depth=1 origin main && git -C "$DIR" reset --hard origin/main
else
  rm -rf "$DIR"
  git clone --depth=1 "$REPO" "$DIR"
fi
mkdir -p "$DIR/storage/logs" "$DIR/storage/uploads"
chown -R www-data:www-data "$DIR/storage"
chmod -R 0775 "$DIR/storage"

ENV_FILE="$DIR/.env"
if [ ! -f "$ENV_FILE" ]; then
  cat > "$ENV_FILE" <<'ENVEOF'
# Fill these in from Vercel → Settings → Environment Variables, then:
#   systemctl restart allstore
APP_NAME=AllStore
APP_ENV=production
APP_DEBUG=false
APP_URL=https://CHANGE-ME
APP_TIMEZONE=Asia/Dhaka
APP_CURRENCY=BDT
APP_LOCALE=en
DB_DRIVER=pgsql
APP_KEY=
SUPABASE_DB_URL=
CLOUDINARY_CLOUD_NAME=
CLOUDINARY_API_KEY=
CLOUDINARY_API_SECRET=
CLOUDINARY_UPLOAD_FOLDER=allstore/products
MAIL_PROVIDER=
MAIL_API_KEY=
MAIL_FROM_ADDRESS=
MAIL_PROVIDER_URL=
ENVEOF
  chmod 600 "$ENV_FILE"
  echo "    created $ENV_FILE (edit it now — the site needs the values)"
fi
sed -i "s|^APP_URL=.*|APP_URL=https://${DOMAIN}|" "$ENV_FILE"

echo "==> [5/6] systemd service"
cat > /etc/systemd/system/allstore.service <<SVCEOF
[Unit]
Description=AllStore PHP app
After=network.target

[Service]
Type=simple
User=www-data
Group=www-data
WorkingDirectory=${DIR}
Environment=PORT=${PORT}
Environment=PHP_CLI_SERVER_WORKERS=8
# .env is read by the app itself through includes/bootstrap.php
ExecStart=/usr/bin/php -d display_errors=0 -d log_errors=1 -d memory_limit=256M -S 127.0.0.1:${PORT} router.php
Restart=always
RestartSec=3
StandardOutput=append:${DIR}/storage/logs/server.log
StandardError=append:${DIR}/storage/logs/server.log

[Install]
WantedBy=multi-user.target
SVCEOF
systemctl daemon-reload
systemctl enable --now allstore
systemctl restart allstore

echo "==> [6/6] Caddy reverse proxy + firewall"
cat > /etc/caddy/Caddyfile <<CADDYEOF
{
    email admin@${DOMAIN}
}

${DOMAIN} {
    encode zstd gzip
    reverse_proxy 127.0.0.1:${PORT} {
        header_up X-Forwarded-Proto {scheme}
        header_up X-Real-IP {remote_host}
    }
    header {
        Strict-Transport-Security "max-age=31536000; includeSubDomains"
        X-Content-Type-Options "nosniff"
        Referrer-Policy "strict-origin-when-cross-origin"
    }
}
CADDYEOF
systemctl restart caddy

# Oracle Cloud's Ubuntu images ship with iptables rules that accept only SSH,
# so opening ufw alone is not enough there. Add the rules and persist them.
if command -v iptables >/dev/null 2>&1; then
  for p in 80 443; do
    iptables -C INPUT -p tcp --dport "$p" -j ACCEPT 2>/dev/null \
      || iptables -I INPUT 5 -p tcp --dport "$p" -j ACCEPT || true
  done
  if command -v netfilter-persistent >/dev/null 2>&1; then netfilter-persistent save >/dev/null 2>&1 || true; fi
fi

ufw allow 22/tcp >/dev/null || true
ufw allow 80/tcp >/dev/null || true
ufw allow 443/tcp >/dev/null || true
yes | ufw --force enable >/dev/null || true

sleep 2
echo
echo "=== ready ==="
curl -s -o /dev/null -w "local check: HTTP %{http_code}\n" "http://127.0.0.1:${PORT}/api/health" || true
echo
echo "Next:"
echo "  1. Edit ${ENV_FILE} — paste SUPABASE_DB_URL, APP_KEY, CLOUDINARY_* from Vercel"
echo "  2. systemctl restart allstore && journalctl -u allstore -n 30"
echo "  3. Point ${DOMAIN}'s A record to this server's IP"
echo "  4. curl -H \"X-Health-Token: $HEALTH_TOKEN\" https://${DOMAIN}/api/health — must say ok + cloudinary_configured:true"
