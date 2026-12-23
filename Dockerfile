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
# The built page's script and style tags, for nginx to include into the pages PHP answers (site.conf @page): the gateway
# then always names the assets it serves itself, also while the gateway and the PHP copies run different releases
# during an update. Must match SeoShell::ASSET_TAG; the build stops if nothing was found.
RUN grep -oE '<(script|link)[^>]*(src|href)="/assets/[^"]+"[^>]*>(</script>)?' dist/index.html > dist/_shell-assets.html     && test -s dist/_shell-assets.html

# Load balancer for running several copies of the API (deploy/scalable). Not part of the default image.
FROM nginxinc/nginx-unprivileged:1.31-alpine AS gateway
USER root
RUN apk upgrade --no-cache
USER 101
COPY --from=web /app/dist /var/www/web
COPY backend-php/docker/site.conf /etc/nginx/cms-site.conf
COPY backend-php/docker/gateway.conf.template /etc/nginx/templates/default.conf.template

# HarfBuzz's shaper for Devanagari text on certificates (2026-12-21, UnicodePdf.php). Only the hb-shape program is
# taken from this stage: its package also brings a renderer with cairo and X11 libraries the image does not need.
# Same Debian release as the final stage, so hb-shape matches its libharfbuzz0b.
FROM debian:bookworm-slim AS hbshape
RUN apt-get update && apt-get install -y --no-install-recommends libharfbuzz-bin && rm -rf /var/lib/apt/lists/*

FROM php:8.3-fpm-bookworm
# curl, mbstring, openssl and fileinfo are already built into the base image. The extensions are compiled
# here, then the compiler, the -dev headers (with linux-libc-dev, the source of most fixable image findings)
# and the base image's $PHPIZE_DEPS are removed again; only the libraries the extensions link to stay
# (the official php image's own pattern). A later "pecl install" therefore belongs in this step.
# apcu: per-copy cache and rate-limit fallback; redis: rate limits shared by several copies.
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libfreetype6-dev libicu-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" bcmath gd intl opcache pcntl pdo_mysql zip; \
    pecl install apcu redis; \
    docker-php-ext-enable apcu redis; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark > /dev/null; \
    find /usr/local -type f -executable -exec ldd '{}' ';' 2>/dev/null \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    # libc6-dev by name: $PHPIZE_DEPS lists it as the virtual "libc-dev", which purge cannot resolve.
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false $PHPIZE_DEPS libc6-dev; \
    apt-get install -y --no-install-recommends nginx qpdf supervisor unzip libharfbuzz0b; \
    rm -rf /var/lib/apt/lists/* /tmp/pear; \
    for ext in apcu redis gd intl zip pdo_mysql bcmath pcntl; do php -m | grep -qx "$ext"; done

# Security updates released since the base image was published.
RUN apt-get update && apt-get upgrade -y --no-install-recommends && rm -rf /var/lib/apt/lists/*

COPY --from=hbshape /usr/bin/hb-shape /usr/local/bin/hb-shape
RUN hb-shape --version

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
COPY --chmod=755 backend-php/docker/entrypoint.sh /usr/local/bin/cms-entrypoint
ENTRYPOINT ["cms-entrypoint"]

# FPM_MAX_CHILDREN: simultaneous API requests. Allow about 60 MB of memory for each.
# STORAGE_DIR is only used with STORAGE_DRIVER=local; mount a persistent disk at /data.
ENV NODE_ENV=production APP_ENV=production APP_DEBUG=false FPM_MAX_CHILDREN=6 STORAGE_DIR=/data
EXPOSE 10000
HEALTHCHECK --interval=60s --timeout=10s --start-period=30s CMD curl -fsS http://127.0.0.1:10000/api/health || exit 1
CMD ["/usr/bin/supervisord", "-n", "-c", "/etc/supervisor/cms.conf"]
