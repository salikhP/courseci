FROM php:8.5-apache-bookworm AS base
ENV COMPOSER_ALLOW_SUPERUSER=1 APP_ENV=production APP_DEBUG=false
RUN apt-get update \
    && apt-get install --no-install-recommends --yes git libicu-dev libpq-dev libzip-dev unzip \
    && docker-php-ext-install -j"$(nproc)" bcmath intl pcntl pdo_pgsql zip \
    && a2enmod rewrite remoteip \
    && sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY backend/ ./
RUN rm -f bootstrap/cache/*.php \
    && composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache /var/run/apache2 /var/lock/apache2
COPY docker/production/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/production/php.ini /usr/local/etc/php/conf.d/courseci.ini
COPY docker/production/entrypoint.sh /usr/local/bin/courseci-production
RUN chmod 0555 /usr/local/bin/courseci-production
USER 33:33
EXPOSE 8080
ENTRYPOINT ["courseci-production"]
CMD ["apache2-foreground"]

FROM base AS api

FROM docker:29.8.2-cli@sha256:35cfcf893c20f2931f4909151b5407aaaeab711277de7ce8b8f521f095d54c32 AS docker-cli
FROM base AS worker
COPY --from=docker-cli /usr/local/bin/docker /usr/local/bin/docker
CMD ["php", "artisan", "queue:work", "database", "--queue=grading", "--sleep=1", "--tries=1", "--timeout=150", "--no-interaction"]
