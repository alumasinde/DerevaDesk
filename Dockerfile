# syntax=docker/dockerfile:1
# DerevaDesk app image. Targets:
#   dev         PHP 8.2 + Apache with Composer, code mounted from the host
#   tailwind    the pinned Tailwind standalone CLI, used by the watcher service
#   production  slim image with vendor (no dev), built CSS and the app code

ARG PHP_VERSION=8.2
ARG TAILWIND_VERSION=v4.1.18

FROM php:${PHP_VERSION}-apache-bookworm AS base
RUN apt-get update \
 && apt-get install -y --no-install-recommends libicu-dev libzip-dev unzip \
 && docker-php-ext-install -j"$(nproc)" intl pdo_mysql opcache zip \
 && apt-get purge -y --auto-remove libicu-dev libzip-dev \
 && apt-get install -y --no-install-recommends libicu72 libzip4 \
 && rm -rf /var/lib/apt/lists/* \
 && a2enmod rewrite headers expires deflate
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/derevadesk.ini
WORKDIR /var/www/html

FROM base AS dev
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV APP_ENV=local

FROM debian:bookworm-slim AS tailwind
ARG TAILWIND_VERSION
ARG TARGETARCH
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl \
 && rm -rf /var/lib/apt/lists/* \
 && case "${TARGETARCH:-amd64}" in arm64) arch=arm64 ;; *) arch=x64 ;; esac \
 && curl -fsSL -o /usr/local/bin/tailwindcss \
    "https://github.com/tailwindlabs/tailwindcss/releases/download/${TAILWIND_VERSION}/tailwindcss-linux-${arch}" \
 && chmod +x /usr/local/bin/tailwindcss
WORKDIR /app

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --prefer-dist --no-scripts --no-autoloader --ignore-platform-reqs
COPY app app
RUN composer dump-autoload --no-dev --classmap-authoritative

FROM tailwind AS assets
COPY resources resources
COPY public/assets/js public/assets/js
RUN tailwindcss -i resources/css/app.css -o public/assets/app.css --minify

FROM base AS production
ENV APP_ENV=production
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && printf 'opcache.validate_timestamps=0\n' > /usr/local/etc/php/conf.d/opcache-prod.ini
COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /app/vendor vendor
COPY --from=assets --chown=www-data:www-data /app/public/assets/app.css public/assets/app.css
RUN rm -rf tests docs docker .github \
 && mkdir -p storage/logs storage/cache \
 && chown -R www-data:www-data storage
USER www-data
