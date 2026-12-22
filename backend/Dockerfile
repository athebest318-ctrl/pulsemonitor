FROM grafana/k6:0.57.0 AS k6
FROM composer:2 AS composer
FROM php:8.3-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
    git unzip curl libpq-dev libonig-dev ca-certificates \
    && docker-php-ext-install pdo_pgsql mbstring pcntl bcmath sockets \
    && rm -rf /var/lib/apt/lists/*

COPY backend/certs/ /usr/local/share/ca-certificates/
RUN update-ca-certificates

ENV COMPOSER_CAFILE=/etc/ssl/certs/ca-certificates.crt

COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY --from=k6 /usr/bin/k6 /usr/local/bin/k6

WORKDIR /app

COPY backend/composer.json ./

RUN composer install --no-interaction --prefer-dist --no-dev --no-scripts

COPY backend/ .
COPY k6/ /app/k6/

RUN composer dump-autoload --optimize \
    && mkdir -p storage/framework/cache \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs bootstrap/cache

EXPOSE 8000
