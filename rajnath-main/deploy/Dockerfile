# Production image: PHP-FPM 8.4 + Laravel app + Swiss Ephemeris engine + built assets.
# Build from the repository root:  docker build -f deploy/Dockerfile -t arj-app .
# Base images are pinned to major.minor (patch updates still arrive on rebuild); bump them deliberately.
FROM node:26.15-bookworm-slim AS assets
WORKDIR /src/backend
COPY backend/package.json backend/package-lock.json ./
RUN npm ci
COPY backend/ ./
RUN npm run build

FROM debian:12.15-slim AS engine
RUN apt-get update && apt-get install -y --no-install-recommends gcc make libc6-dev curl ca-certificates && rm -rf /var/lib/apt/lists/*
WORKDIR /src
COPY engine/ engine/
RUN bash engine/build.sh

FROM php:8.4-fpm-bookworm AS app
# chromium + Noto fonts: server-side PDFs (invoices, reports) with correct Devanagari shaping
# libfcgi-bin (cgi-fcgi): the container healthcheck asks PHP-FPM's /ping over its socket
RUN apt-get update && apt-get install -y --no-install-recommends libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libwebp-dev unzip chromium fonts-noto-core libfcgi-bin \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql bcmath intl zip gd opcache pcntl \
 && pecl install redis && docker-php-ext-enable redis \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2.9 /usr/bin/composer /usr/bin/composer
COPY deploy/php.ini /usr/local/etc/php/conf.d/zz-arj.ini
# FPM pool size, wall-clock request limit and the unix socket shared with Caddy (see the file)
COPY deploy/php-fpm.d/zzz-arj.conf /usr/local/etc/php-fpm.d/zzz-arj.conf
ENV PDF_CHROME_BINARY=/usr/bin/chromium
WORKDIR /var/www
COPY engine/ engine/
COPY --from=engine /src/engine/bin engine/bin
COPY --from=engine /src/engine/ephe engine/ephe
COPY backend/ backend/
COPY --from=assets /src/backend/public/build backend/public/build
WORKDIR /var/www/backend
COPY deploy/entrypoint.sh /usr/local/bin/arj-entrypoint
COPY deploy/healthcheck.php /usr/local/bin/arj-healthcheck.php
# Retried twice: a slow or rate-limited download should not fail the whole build.
ENV COMPOSER_PROCESS_TIMEOUT=900 COMPOSER_MAX_PARALLEL_HTTP=6
RUN (composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader \
     || (sleep 20 && composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader) \
     || (sleep 60 && composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader)) \
 && mkdir -p public/uploads storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
 && mkdir -p /run/php && chown -R www-data:www-data storage bootstrap/cache public/uploads /run/php && chmod +x /usr/local/bin/arj-entrypoint
USER www-data
ENTRYPOINT ["arj-entrypoint"]
CMD ["php-fpm"]
