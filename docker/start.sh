#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-8080}"
echo "[rootstock] Configuring Apache on port ${PORT}..."
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

if [ -z "${APP_URL:-}" ] && [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
    export APP_URL="https://${RAILWAY_PUBLIC_DOMAIN}"
    echo "[rootstock] Detected APP_URL=${APP_URL}"
fi

DB_FILE="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
BACKUP_DIR="${ROOTSTOCK_BACKUP_DIR:-/var/www/html/backups}"

echo "[rootstock] Preparing storage & SQLite database at ${DB_FILE}..."
mkdir -p "$(dirname "$DB_FILE")" "$BACKUP_DIR" \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

touch "$DB_FILE"

echo "[rootstock] Running database migrations..."
php artisan config:clear
php artisan migrate --force

echo "[rootstock] Ensuring initial admin account..."
php artisan rootstock:ensure-admin

echo "[rootstock] Caching configuration, routes & views..."
php artisan config:cache
php artisan route:cache
php artisan view:cache

chown -R www-data:www-data "$(dirname "$DB_FILE")" "$BACKUP_DIR" /var/www/html/storage /var/www/html/bootstrap/cache

rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.*

echo "[rootstock] Starting Apache web server..."
exec apache2-foreground
