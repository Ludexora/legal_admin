# syntax=docker/dockerfile:1.7
FROM node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY resources resources
COPY vite.config.js ./
RUN npm run build
FROM composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --ignore-platform-req=ext-intl
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction
FROM php:8.3-apache-trixie@sha256:28e8ffe3a7265b554113c252d42f1367edcc7f2d4d925f87c31b8529e1e58fcd AS php-extensions
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev \
    && docker-php-ext-install -j"$(nproc)" intl pdo_mysql zip opcache

FROM php:8.3-apache-trixie@sha256:28e8ffe3a7265b554113c252d42f1367edcc7f2d4d925f87c31b8529e1e58fcd
RUN apt-get update \
    && apt-get dist-upgrade -y \
    && apt-get purge -y --auto-remove $PHPIZE_DEPS curl libc-dev-bin libc6-dev linux-libc-dev \
    && apt-get install -y --no-install-recommends libicu76 libzip5 poppler-utils \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
COPY --from=php-extensions /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=php-extensions /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
WORKDIR /var/www/html
COPY --from=vendor /app .
COPY --from=assets /app/public/build public/build
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache-mpm.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY docker/php-production.ini /usr/local/etc/php/conf.d/99-ludexora.ini
COPY docker/entrypoint.sh /usr/local/bin/ludexora-entrypoint
RUN chmod +x /usr/local/bin/ludexora-entrypoint && chown -R www-data:www-data storage bootstrap/cache
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 CMD ["php", "-r", "exit(@file_get_contents('http://127.0.0.1/up') === false ? 1 : 0);"]
ENTRYPOINT ["ludexora-entrypoint"]
CMD ["apache2-foreground"]
