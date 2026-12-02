FROM php:8.4-cli-alpine

RUN apk add --no-cache libpq postgresql-dev unzip git \
    && docker-php-ext-install pdo_pgsql \
    && apk del postgresql-dev

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint

WORKDIR /var/www/html
EXPOSE 8000

ENTRYPOINT ["entrypoint"]
# Vstavaný PHP server s viacerými workermi (PHP_CLI_SERVER_WORKERS) – stačí na demo a test súbehu.
# V produkcii by tu bol PHP-FPM/FrankenPHP za Nginx/Caddy.
CMD ["sh", "-c", "cd public && exec php -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"]
