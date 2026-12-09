FROM php:8.5-cli-bookworm AS api

ENV COMPOSER_ALLOW_SUPERUSER=1

RUN apt-get update \
    && apt-get install --no-install-recommends --yes \
        git \
        libicu-dev \
        libpq-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j"$(nproc)" \
        bcmath \
        intl \
        pcntl \
        pdo_pgsql \
        zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html

COPY backend/composer.json backend/composer.lock ./
RUN composer install \
    --no-interaction \
    --no-scripts \
    --prefer-dist

COPY backend/ ./
RUN composer dump-autoload --no-interaction --optimize

COPY docker/backend/entrypoint.sh /usr/local/bin/courseci-entrypoint
RUN chmod +x /usr/local/bin/courseci-entrypoint \
    && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 8000

ENTRYPOINT ["courseci-entrypoint"]
CMD ["sh", "-c", "cd public && exec php -S 0.0.0.0:8000 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"]

FROM docker:29.8.2-cli@sha256:35cfcf893c20f2931f4909151b5407aaaeab711277de7ce8b8f521f095d54c32 AS docker-cli
FROM api AS grading-worker
COPY --from=docker-cli /usr/local/bin/docker /usr/local/bin/docker
ENV GRADING_ENABLED=true
CMD ["php", "artisan", "queue:work", "database", "--queue=grading", "--sleep=1", "--tries=1", "--timeout=150", "--no-interaction"]
