# syntax=docker/dockerfile:1.7
FROM node:22.15.0-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY resources resources
COPY vite.config.js ./
RUN npm run build
FROM composer:2.8.9 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --ignore-platform-req=ext-intl
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction
FROM php:8.3.21-apache-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends curl libicu-dev libzip-dev poppler-utils && docker-php-ext-install intl pdo_mysql zip opcache && a2enmod rewrite headers && rm -rf /var/lib/apt/lists/*
WORKDIR /var/www/html
COPY --from=vendor /app .
COPY --from=assets /app/public/build public/build
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache-mpm.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/99-ludexora.ini
COPY docker/entrypoint.sh /usr/local/bin/ludexora-entrypoint
RUN chmod +x /usr/local/bin/ludexora-entrypoint && chown -R www-data:www-data storage bootstrap/cache
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD curl -fsS http://127.0.0.1/up || exit 1
ENTRYPOINT ["ludexora-entrypoint"]
CMD ["apache2-foreground"]
