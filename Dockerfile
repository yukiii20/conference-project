# Production image: the React site and the PHP API on one address (port 10000), with the email worker
# and the scheduler. Build from the repository root:  docker build -t conference-cms .
# Settings come from environment variables only; see DEPLOYMENT_GUIDE.md.

FROM node:22-alpine AS web
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY index.html tsconfig*.json vite.config.ts ./
COPY public public
COPY src src
RUN npm run build

# Load balancer for running several copies of the API (deploy/scalable). Not part of the default image.
FROM nginxinc/nginx-unprivileged:1.31-alpine AS gateway
USER root
RUN apk upgrade --no-cache
USER 101
COPY --from=web /app/dist /var/www/web
COPY backend-php/docker/site.conf /etc/nginx/cms-site.conf
COPY backend-php/docker/gateway.conf.template /etc/nginx/templates/default.conf.template

FROM php:8.3-fpm-bookworm
# curl, mbstring, openssl and fileinfo are already built into the base image.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libfreetype6-dev libicu-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev \
        nginx qpdf supervisor unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" bcmath gd intl opcache pcntl pdo_mysql zip \
    && pecl install apcu \
    && docker-php-ext-enable apcu \
    && rm -rf /var/lib/apt/lists/* /tmp/pear

# Security updates released since the base image was published.
RUN apt-get update && apt-get upgrade -y --no-install-recommends && rm -rf /var/lib/apt/lists/*

# Only used when several servers share their rate limits.
RUN pecl install redis && docker-php-ext-enable redis && rm -rf /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html
# Dependencies first, so a code change does not download them again. Retried: downloads can stall.
COPY backend-php/composer.json backend-php/composer.lock ./
RUN --mount=type=cache,target=/root/.composer/cache \
    for i in 1 2 3 4 5; do \
        COMPOSER_MAX_PARALLEL_HTTP=4 timeout 1800 composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader && exit 0; \
        echo "retrying"; sleep 3; \
    done; exit 1
COPY backend-php/ .
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /data \
    && composer dump-autoload --no-dev --optimize \
    && composer check-platform-reqs --no-dev \
    && rm /usr/local/bin/composer \
    && chown -R www-data:www-data storage bootstrap/cache /data
COPY --from=web /app/dist /var/www/web

COPY backend-php/docker/site.conf /etc/nginx/cms-site.conf
COPY backend-php/docker/nginx.conf /etc/nginx/sites-available/default
COPY backend-php/docker/supervisord.conf /etc/supervisor/cms.conf
COPY backend-php/docker/php.ini /usr/local/etc/php/conf.d/zz-cms.ini
COPY backend-php/docker/fpm-pool.conf /usr/local/etc/php-fpm.d/zz-cms.conf

# FPM_MAX_CHILDREN: simultaneous API requests. Allow about 60 MB of memory for each.
# STORAGE_DIR is only used with STORAGE_DRIVER=local; mount a persistent disk at /data.
ENV NODE_ENV=production APP_ENV=production APP_DEBUG=false FPM_MAX_CHILDREN=6 STORAGE_DIR=/data
EXPOSE 10000
HEALTHCHECK --interval=60s --timeout=10s --start-period=30s CMD curl -fsS http://127.0.0.1:10000/api/health || exit 1
CMD ["/usr/bin/supervisord", "-n", "-c", "/etc/supervisor/cms.conf"]
