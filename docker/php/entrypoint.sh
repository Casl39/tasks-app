#!/bin/sh
set -e
cd /var/www/html

rm -f /tmp/app-ready

[ -f .env ] || cp .env.example .env

mkdir -p storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs bootstrap/cache

if [ ! -f vendor/autoload.php ]; then
    composer install --no-interaction --prefer-dist
fi

if ! grep -q '^APP_KEY=.\+' .env; then
    php artisan key:generate --force
fi

if [ "$1" = "php-fpm" ]; then
    i=0
    until php artisan migrate --force; do
        i=$((i+1))
        [ "$i" -ge 15 ] && { echo "DB is not available"; exit 1; }
        sleep 3
    done
    php artisan db:seed --force
    # healthcheck: queue и scheduler стартуют только после зависимостей и миграций
    touch /tmp/app-ready
fi

exec docker-php-entrypoint "$@"
