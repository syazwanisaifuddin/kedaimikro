# syntax=docker/dockerfile:1
# Build context is the repository root (the service depends on libs/php-common):
#   docker build -f services/product-service/Dockerfile .

FROM php:8.3-cli-alpine AS base
RUN apk add --no-cache libpq \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev linux-headers \
 && docker-php-ext-install pdo_pgsql sockets pcntl \
 && apk del .build-deps

FROM base AS vendor
RUN apk add --no-cache git unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY libs/php-common libs/php-common
COPY services/product-service/composer.json services/product-service/composer.lock services/product-service/
WORKDIR /app/services/product-service
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY services/product-service/ ./
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

FROM base
ENV PHP_CLI_SERVER_WORKERS=8 \
    EVENT_BUS=amqp
WORKDIR /app/services/product-service
COPY --from=vendor /app /app
USER www-data
EXPOSE 8080
HEALTHCHECK --interval=5s --timeout=3s --retries=20 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/health") === false ? 1 : 0);'
# Same image runs the HTTP API (default) or the event consumer (command: php bin/worker.php).
CMD ["sh", "-c", "php bin/migrate.php --seed && exec php -S 0.0.0.0:8080 -t public"]
