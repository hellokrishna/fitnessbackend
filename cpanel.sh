#!/usr/bin/env bash
# Install or update the backend on cPanel:  bash ~/nexis-backend/cpanel.sh
# Back up the database in cPanel before running an update.
set -euo pipefail
cd "$(dirname "$0")"

PHP="${PHP:-/opt/cpanel/ea-php83/root/usr/bin/php}"
[ -x "$PHP" ] || PHP="$(command -v php)"
COMPOSER="${COMPOSER_BIN:-$(command -v composer || echo /opt/cpanel/composer/bin/composer)}"

[ -f .env ] || { echo "Missing .env. Copy .env.cpanel.example to .env and fill it in."; exit 1; }

"$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction
grep -q '^APP_KEY=base64:' .env || "$PHP" artisan key:generate --force
"$PHP" artisan config:clear
"$PHP" artisan migrate --force
"$PHP" artisan db:seed --force
if grep -qE '^SUPERADMIN_PASSWORD=[^[:space:]#]' .env; then
    "$PHP" artisan db:seed --class=SuperAdminSeeder --force
    echo "Now remove SUPERADMIN_PASSWORD from .env and run this script again."
fi
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan queue:restart

echo "Backend ready. PHP used: $PHP"
