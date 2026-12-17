# syntax=docker/dockerfile:1.7

FROM node:22-bookworm-slim AS frontend

WORKDIR /app

ENV NODE_ENV=development \
    NODE_OPTIONS="--max-old-space-size=1024"

COPY package.json package-lock.json .npmrc ./
RUN env -u NPM_CONFIG_PRODUCTION -u npm_config_production \
    npm ci --include=dev --no-audit --no-fund --maxsockets=4

COPY vite.config.js tsconfig.json ./
COPY resources ./resources
COPY public ./public

RUN npm run build

FROM php:8.4-apache-bookworm AS app

WORKDIR /var/www/html

ENV PORT=8080 \
    APACHE_DOCUMENT_ROOT=/var/www/html/public \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_MEMORY_LIMIT=512M

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libicu-dev \
        libpq-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install -j2 pdo_pgsql pgsql intl zip opcache bcmath \
    && rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.* \
    && a2enmod mpm_prefork rewrite headers \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        'upload_max_filesize=10M' \
        'post_max_size=12M' \
        'memory_limit=256M' \
        'expose_php=Off' \
        'opcache.enable=1' \
        'opcache.validate_timestamps=0' \
        'opcache.memory_consumption=128' \
        'opcache.interned_strings_buffer=16' \
        'opcache.max_accelerated_files=10000' \
        > /usr/local/etc/php/conf.d/app.ini \
    && printf 'ServerName localhost\n' > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername \
    && printf 'Listen ${PORT}\n' > /etc/apache2/ports.conf \
    && printf '%s\n' \
        '<VirtualHost *:${PORT}>' \
        '    DocumentRoot /var/www/html/public' \
        '    <Directory /var/www/html/public>' \
        '        Options -Indexes +FollowSymLinks' \
        '        AllowOverride All' \
        '        Require all granted' \
        '    </Directory>' \
        '    ErrorLog ${APACHE_LOG_DIR}/error.log' \
        '    CustomLog ${APACHE_LOG_DIR}/access.log combined' \
        '</VirtualHost>' \
        > /etc/apache2/sites-available/000-default.conf \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --prefer-dist \
    --no-scripts \
    --no-autoloader

COPY . .
COPY --from=frontend /app/public/build ./public/build

RUN rm -f public/hot \
    && mkdir -p \
        storage/app/private \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && composer dump-autoload --optimize --no-dev --no-interaction \
    && php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache \
    && rm -f /usr/bin/composer

RUN printf '%s\n' \
        '#!/bin/sh' \
        'set -eu' \
        'export PORT="${PORT:-8080}"' \
        'export APP_ENV="${APP_ENV:-production}"' \
        'export LOG_CHANNEL="${LOG_CHANNEL:-stderr}"' \
        'export SESSION_DRIVER="${SESSION_DRIVER:-file}"' \
        'export SESSION_COOKIE="${SESSION_COOKIE:-almultaqa_management_session}"' \
        'export CACHE_STORE="${CACHE_STORE:-file}"' \
        'export QUEUE_CONNECTION="${QUEUE_CONNECTION:-sync}"' \
        'if [ -z "${APP_URL:-}" ] && [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then export APP_URL="https://$RAILWAY_PUBLIC_DOMAIN"; fi' \
        'if [ -z "${DB_URL:-}" ] && [ -n "${DATABASE_URL:-}" ]; then export DB_URL="$DATABASE_URL"; fi' \
        'if [ -n "${DB_URL:-}" ] || [ -n "${DB_HOST:-}" ]; then export DB_CONNECTION="${DB_CONNECTION:-pgsql}"; fi' \
        'if [ -z "${APP_KEY:-}" ]; then' \
        '    echo "WARNING: APP_KEY is not set; generating a temporary key for this container. Set a permanent APP_KEY in Railway Variables." >&2' \
        '    export APP_KEY="base64:$(head -c 32 /dev/urandom | base64 | tr -d "\n")"' \
        'fi' \
        'mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache' \
        'php artisan config:cache' \
        'php artisan route:cache' \
        'php artisan view:cache' \
        'chown -R www-data:www-data storage bootstrap/cache' \
        'rm -f /etc/apache2/mods-enabled/mpm_event.* /etc/apache2/mods-enabled/mpm_worker.*' \
        'ln -sf /etc/apache2/mods-available/mpm_prefork.load /etc/apache2/mods-enabled/mpm_prefork.load' \
        'ln -sf /etc/apache2/mods-available/mpm_prefork.conf /etc/apache2/mods-enabled/mpm_prefork.conf' \
        'exec apache2-foreground' \
        > /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
