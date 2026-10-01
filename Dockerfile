FROM composer:2.7 AS vendor
WORKDIR /app

# Install PHP dependencies without running scripts to avoid needing build-time secrets
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --prefer-dist --no-progress --no-interaction

# Copy the full application source and finish installing autoload data
COPY . .
RUN composer dump-autoload --optimize

FROM php:8.3-fpm-alpine
WORKDIR /var/www/html

# Install system packages and PHP extensions required by Symfony and Doctrine
RUN apk add --no-cache icu-dev oniguruma-dev libzip-dev \
    && docker-php-ext-install intl pdo_mysql opcache zip sockets

# Copy application files and vendor dependencies from the build stage
COPY --from=vendor /app /var/www/html

# Ensure runtime directories exist with correct permissions
# Create empty .env so Symfony's bootEnv() doesn't crash (real vars injected via env_file)
RUN mkdir -p var/cache var/log var/share /var/storage/avatars \
    && chown -R www-data:www-data var /var/storage \
    && touch .env

USER www-data
CMD ["php-fpm"]
