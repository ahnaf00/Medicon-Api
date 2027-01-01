FROM php:8.5-cli-alpine
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
ENV DB_CONNECTION=sqlite DB_DATABASE=/app/storage/medicon.sqlite

RUN apk add --no-cache unzip && docker-php-ext-install pcntl && \
    printf 'upload_max_filesize=16M\npost_max_size=110M\n' > "$PHP_INI_DIR/conf.d/uploads.ini"
COPY . .
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --prefer-dist --no-interaction --no-progress && \
    php artisan storage:link && ln -s storage/.env .env && chown -R www-data storage bootstrap/cache

USER www-data
EXPOSE 8000
CMD ["sh", "docker/start.sh"]
