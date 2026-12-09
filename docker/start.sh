#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-8080}"
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

if [ -z "${APP_URL:-}" ] && [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
    export APP_URL="https://${RAILWAY_PUBLIC_DOMAIN}"
fi

DB_FILE="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
BACKUP_DIR="${ROOTSTOCK_BACKUP_DIR:-/var/www/html/backups}"

mkdir -p "$(dirname "$DB_FILE")" "$BACKUP_DIR" \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

touch "$DB_FILE"

php artisan config:clear
php artisan migrate --force
php artisan rootstock:ensure-admin

php artisan config:cache
php artisan route:cache
php artisan view:cache

chown -R www-data:www-data "$(dirname "$DB_FILE")" "$BACKUP_DIR" /var/www/html/storage /var/www/html/bootstrap/cache

exec apache2-foreground
