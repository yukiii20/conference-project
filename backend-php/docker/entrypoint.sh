#!/bin/sh
# Container start-up for every PHP process of the image (php-fpm, email worker, scheduler, supervisord).
#
# Laravel reads its config files and scans for events on every request unless both are cached.
# Caching them saved 0.8 ms of CPU per API request (FINAL_PERFORMANCE_REPORT.md). The config cache
# holds this container's environment (it contains the same passwords as the environment), so it is
# made here, at start, never in the image, and only the PHP user may read it. The application's own
# settings are read from the environment directly (App\Core\Env), so the cache cannot change them.
# If caching fails the container still starts, without the cache (slower, otherwise the same).
cd /var/www/html || exit 1
if php artisan config:cache --quiet && php artisan event:cache --quiet; then
    if [ "$(id -u)" = 0 ]; then
        chown www-data:www-data bootstrap/cache/config.php bootstrap/cache/events.php
    fi
    chmod 600 bootstrap/cache/config.php
else
    echo "warning: Laravel config/event cache was not created; starting without it" >&2
    rm -f bootstrap/cache/config.php bootstrap/cache/events.php
fi
exec docker-php-entrypoint "$@"
