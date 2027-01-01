FROM composer:2.11 AS vendor
WORKDIR /app

# Install PHP dependencies without running scripts to avoid needing build-time secrets.
# The composer image has no sockets extension; php-amqplib needs it only at
# runtime, where the final stage installs it.
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-progress --no-interaction --ignore-platform-req=ext-sockets

# Copy the full application source and finish installing autoload data
COPY . .
RUN composer dump-autoload --optimize

FROM php:8.6-fpm-alpine
WORKDIR /var/www/html

# Install system packages and PHP extensions required by Symfony and Doctrine
# sockets (for php-amqplib) needs the kernel headers to compile; they are removed afterwards.
# Since 8.6 the image comes without mbstring; its regex functions (mb_ereg*) are deprecated
# and unused here, so Oniguruma isn't needed. OPcache is part of PHP since 8.5.
RUN apk add --no-cache icu-dev libzip-dev \
    && apk add --no-cache --virtual .sockets-build-deps linux-headers \
    && docker-php-ext-configure mbstring --disable-mbregex \
    && docker-php-ext-install intl mbstring pdo_mysql zip sockets \
    && apk del .sockets-build-deps

# Production PHP and PHP-FPM settings: OPcache without timestamp checks plus
# preload, and a pool sized to the container limit. The dev stack turns OPcache
# off again (compose.override.yaml).
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/prod.ini $PHP_INI_DIR/conf.d/app-prod.ini
COPY docker/php/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf

# Copy application files and vendor dependencies from the build stage
COPY --from=vendor /app /var/www/html

# Create empty .env so Symfony's bootEnv() doesn't crash (real vars injected via env_file).
# Warm the prod build (container, routes, Doctrine proxies and metadata) into
# var/build/prod, so the first request after a deploy doesn't build it. Every
# env var is resolved at runtime; the placeholders only let the warmers boot
# (Doctrine needs a URL with serverVersion, nothing connects). APP_SHARE_DIR
# stays unset here on purpose: the share dir (cache.app, holding the Keycloak
# admin token) then compiles to var/cache/prod, which is tmpfs in production.
# Then ensure the runtime directories exist with correct permissions.
RUN touch .env \
    && APP_ENV=prod APP_DEBUG=0 DEFAULT_URI=http://localhost \
       DATABASE_URL='mysql://build:build@127.0.0.1:3306/build?serverVersion=8.4.11&charset=utf8mb4' \
       php bin/console cache:warmup --no-ansi \
    && rm -rf var/cache/* var/log/* \
    && mkdir -p var/cache var/log var/share /var/storage/avatars \
    && chown -R www-data:www-data var /var/storage

USER www-data
# php-fpm's master reaps its own workers, so it stays PID 1 (no tini). SIGQUIT
# lets it finish running requests; Docker's default SIGTERM drops them.
STOPSIGNAL SIGQUIT
HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 \
  CMD php -r 'exit(@fsockopen("127.0.0.1", 9000) ? 0 : 1);'
# Migrations run once per deploy, as a one-off container before `up -d`
# (`docker compose run --rm --no-deps nexus-user-app php bin/console doctrine:migrations:migrate --no-interaction`).
CMD ["php-fpm"]
