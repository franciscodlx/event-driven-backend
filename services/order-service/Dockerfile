# syntax=docker/dockerfile:1.7

# ---- Dependencies (no dev, no scripts: the runtime image runs package discovery) -------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-scripts

# ---- Runtime: FrankenPHP (Caddy + PHP 8.4) serves HTTP; the same image runs the workers -------
FROM dunglas/frankenphp:1-php8.4 AS runtime

RUN install-php-extensions rdkafka pdo_pgsql pcntl opcache \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-app.ini

ARG UID=10001
RUN useradd --uid ${UID} --no-create-home --shell /usr/sbin/nologin app

WORKDIR /app
COPY --from=vendor --chown=app:app /app /app

RUN php artisan package:discover --ansi \
 && mkdir -p storage/framework/cache storage/framework/views storage/logs bootstrap/cache \
 && chown -R app:app storage bootstrap/cache /data/caddy /config/caddy

USER app

# Unprivileged port: no need for CAP_NET_BIND_SERVICE.
ENV LOG_CHANNEL=stderr \
    LOG_STDERR_FORMATTER=Monolog\\Formatter\\JsonFormatter
EXPOSE 8080

HEALTHCHECK --interval=10s --timeout=3s --retries=5 CMD php -r 'exit(@file_get_contents("http://127.0.0.1:8080/up") === false ? 1 : 0);'

# HTTP API in FrankenPHP worker mode through Laravel Octane (ADR-0012): the app boots once per worker and is
# recycled every OCTANE_MAX_REQUESTS requests. The workers (relay, consumer…) override this command.
ENV OCTANE_WORKERS=auto \
    OCTANE_MAX_REQUESTS=1000
CMD ["sh", "-c", "exec php artisan octane:frankenphp --host=0.0.0.0 --port=8080 --workers=$OCTANE_WORKERS --max-requests=$OCTANE_MAX_REQUESTS --caddyfile=docker/octane.caddyfile --log-level=warn"]
