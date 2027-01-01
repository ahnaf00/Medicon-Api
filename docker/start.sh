#!/bin/sh
set -eu

if [ ! -s storage/.env ]; then
    key=$(php artisan key:generate --show --no-ansi)
    echo "APP_KEY=$key" > storage/.env
fi

if [ ! -s "$DB_DATABASE" ]; then
    touch "$DB_DATABASE"
    php artisan migrate --force --seed
    php artisan admin:make 01911000001 "Demo Admin"
else
    php artisan migrate --force
fi

php artisan queue:work --tries=1 --timeout=600 &
php artisan schedule:work &
exec php artisan serve --host="${SERVER_HOST:-0.0.0.0}" --port=8000 --no-reload
