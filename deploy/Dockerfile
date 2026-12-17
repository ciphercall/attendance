# syntax=docker/dockerfile:1
# =============================================================================
#  Attendance Automation — production images (Laravel 13 + Vite 8 / PHP 8.3)
#
#  Build context is the REPOSITORY ROOT (attendance/), not this directory:
#      docker build -f deploy/Dockerfile --target app -t attendance/app:latest .
#      docker build -f deploy/Dockerfile --target web -t attendance/web:latest .
#  (docker compose does this for you — see deploy/docker-compose.yml)
#
#  Stages
#    assets  node:22           -> npm ci + vite build (public/build), no dev server
#    vendor  php:8.3-cli       -> composer install --no-dev --optimize-autoloader
#    app     php:8.3-fpm       -> runtime image for api + queue + scheduler
#    web     nginx:1.27-alpine -> nginx serving public/ and proxying PHP to api:9000
#
#  The app image is reused unchanged by the `api`, `queue` and `scheduler`
#  services; only the command differs.
# =============================================================================

ARG PHP_VERSION=8.3
ARG NODE_IMAGE=node:22-alpine
ARG NGINX_IMAGE=nginx:1.27-alpine

# -----------------------------------------------------------------------------
# 1. Front-end assets (Vite -> public/build)
# -----------------------------------------------------------------------------
FROM ${NODE_IMAGE} AS assets

WORKDIR /app

ENV npm_config_audit=false \
    npm_config_fund=false

# package-lock.json is in sync with package.json, so `npm ci` is safe.
COPY backend/package.json backend/package-lock.json ./
RUN npm ci --no-audit --no-fund

# Only what vite + tailwind need. vite.config.js pulls the bunny() font helper,
# which downloads its woff2 files at build time — the build needs egress.
COPY backend/vite.config.js ./
COPY backend/resources ./resources

RUN mkdir -p public \
    && npm run build \
    && test -f public/build/manifest.json

# -----------------------------------------------------------------------------
# 2. PHP dependencies (no dev packages, optimised autoloader)
# -----------------------------------------------------------------------------
FROM composer:2 AS vendor

# composer.lock hard-requires ext-zip (exports) and ext-intl; pdo_pgsql keeps
# the platform check green for the shared fleet Postgres. mbstring/dom/xml/
# fileinfo/openssl/curl/pdo are compiled into the composer base image.
RUN set -eux; \
    apk add --no-cache libzip-dev icu-dev postgresql-dev; \
    docker-php-ext-install -j"$(nproc)" zip intl pdo_pgsql

WORKDIR /app

COPY backend/composer.json backend/composer.lock ./
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --optimize-autoloader \
        --ignore-platform-req=php

# Full application source (respects the repository .dockerignore).
COPY backend/ ./

# Re-dump the autoloader against the real sources so the PSR-4 classmap covers
# app/ and database/. bootstrap/cache is emptied: a stale packages.php or
# services.php baked into an image hides a renamed provider forever.
RUN composer dump-autoload --no-dev --optimize --no-scripts \
    && rm -rf bootstrap/cache/*.php

# -----------------------------------------------------------------------------
# 3. Runtime: PHP-FPM application image (api / queue / scheduler)
# -----------------------------------------------------------------------------
FROM php:${PHP_VERSION}-fpm-bookworm AS app

ARG GIT_SHA=unknown
LABEL org.opencontainers.image.title="attendance/app" \
      org.opencontainers.image.description="Attendance Automation (Laravel 13 + Livewire, PHP 8.3)" \
      org.opencontainers.image.revision="${GIT_SHA}"

# Runtime PHP extensions (same set the original deployment package needed):
#   pdo_pgsql  shared fleet Postgres 17
#   zip        spreadsheet / dump exports and imports
#   intl       Laravel validation + number formatting
#   gd         report logos, barcodes, image thumbnails
#   opcache    production opcode cache
#   pcntl/posix  queue worker signals and --timeout handling
#   redis      phpredis client for the compose-local cache/session store
# postgresql-client provides psql/pg_dump for the operator dump-recovery
# command; the fleet itself owns database backups.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libzip-dev libicu-dev libpq-dev \
        libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev \
        postgresql-client \
        ca-certificates; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql zip intl gd opcache pcntl posix; \
    pecl install redis; \
    docker-php-ext-enable redis; \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

COPY deploy/php.ini /usr/local/etc/php/conf.d/99-attendance.ini
COPY deploy/php-fpm.conf /usr/local/etc/php-fpm.d/zz-attendance.conf

WORKDIR /var/www/html

# --chown avoids a second ~500 MB layer that a recursive chown would create.
COPY --from=vendor --chown=www-data:www-data /app /var/www/html
COPY --from=assets --chown=www-data:www-data /app/public/build /var/www/html/public/build

# Laravel needs these at runtime. storage/ is also a shared volume so uploads,
# cached views and the queue's temporary files survive container recreation.
RUN set -eux; \
    mkdir -p \
        bootstrap/cache \
        storage/app/private \
        storage/app/public \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs; \
    chown -R www-data:www-data bootstrap storage; \
    printf '%s\n' "${GIT_SHA}" > .attendance-image-sha; \
    chown www-data:www-data .attendance-image-sha

COPY deploy/docker-entrypoint.sh /usr/local/bin/attendance-entrypoint.sh
RUN set -eux; \
    sed -i 's/\r$//' /usr/local/bin/attendance-entrypoint.sh; \
    chmod 0755 /usr/local/bin/attendance-entrypoint.sh

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr

# Unprivileged runtime. php-fpm binds :9000 without root; the fpm master logs a
# harmless "user directive is ignored" notice.
USER www-data

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/attendance-entrypoint.sh"]
CMD ["php-fpm", "-F"]

# -----------------------------------------------------------------------------
# 4. Runtime: nginx edge (static files + fastcgi to api:9000)
# -----------------------------------------------------------------------------
FROM ${NGINX_IMAGE} AS web

ARG GIT_SHA=unknown
LABEL org.opencontainers.image.title="attendance/web" \
      org.opencontainers.image.description="nginx edge for Attendance Automation" \
      org.opencontainers.image.revision="${GIT_SHA}"

COPY deploy/nginx.conf /etc/nginx/conf.d/default.conf

# Same public/ tree as the app image (Vite assets + the legacy public/*.php
# entry points). index.php is kept so `try_files` can resolve it, but nginx only
# ever hands *.php to php-fpm — it is never served as source text.
COPY --from=app /var/www/html/public /var/www/html/public

# public/storage -> the shared upload disk, so marketing photos are served by
# nginx directly instead of through the Laravel fallback route.
RUN ln -sfn /var/www/html/storage/app/public /var/www/html/public/storage

EXPOSE 80

CMD ["nginx", "-g", "daemon off;"]
