#!/usr/bin/env sh

set -eu

render_port="${PORT:-10000}"

sed -ri "s/^Listen [0-9]+$/Listen ${render_port}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${render_port}>/" \
    /etc/apache2/sites-available/000-default.conf

mkdir -p \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache

php artisan optimize:clear
if [ "${VIDRIERIA_RUN_DB_SETUP:-1}" = "1" ]; then
    php artisan migrate --force
    php artisan db:seed --class=AccessRolesSeeder --force
    php artisan permission:cache-reset
fi
php artisan config:cache
php artisan route:cache
php artisan view:cache

exec apache2-foreground
