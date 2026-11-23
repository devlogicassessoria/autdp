#!/bin/sh
# Prepara storage (volume) e caches de produção. Migrations NÃO rodam aqui: são passo explícito do deploy.
set -e
cd /var/www/html
mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
if [ "$1" = "php-fpm" ]; then
    php artisan config:cache --no-ansi
    php artisan route:cache --no-ansi
    php artisan view:cache --no-ansi
fi
exec "$@"
