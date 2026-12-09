# An image for a Kinetis application served by kinetis/amphp-adapter.
# Copy this file to the application's root, keep vendor/ and
# .kinetis-cache/ out of the build context with a .dockerignore, and
# build from there:
#
#   docker build -t app .
#   docker run -p 8080:8080 --env-file .env app
#
# The extensions:
# - pcntl and posix: the supervisor forks and signals the server
#   processes (posix is built into this base image);
# - mysqli: the native MySQL driver;
# - intl: kinetis/i18n; remove it when the application does not use it;
# - event: Revolt's event-loop driver. Revolt otherwise falls back to
#   stream_select(), which cannot watch a descriptor numbered 1024 or
#   above, and a process holding APP_MAX_CONNECTIONS client connections
#   and its database pool passes that.
#
# The native PostgreSQL driver needs pgsql and sockets as well: add
# postgresql-dev and linux-headers to the build dependencies, libpq to
# the runtime packages, and pgsql sockets to docker-php-ext-install.

FROM php:8.5.12-cli-alpine

RUN apk add --no-cache icu-libs libevent openssl \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libevent-dev openssl-dev \
 && docker-php-ext-install pcntl mysqli intl \
 && pecl install --configureoptions 'enable-event-sockets="no"' event-3.1.4 \
 && docker-php-ext-enable event \
 && apk del .build-deps

# PHP's CLI defaults leave opcache and the JIT off, and the server
# processes inherit them. With these settings a request runs compiled,
# JIT-optimised code. validate_timestamps=0 never rechecks a script on
# disk, so a code change takes effect only after the container restarts.
# save_comments stays on: Kinetis reads attributes and docblocks.
RUN { \
    echo 'opcache.enable=1'; \
    echo 'opcache.enable_cli=1'; \
    echo 'opcache.validate_timestamps=0'; \
    echo 'opcache.memory_consumption=192'; \
    echo 'opcache.interned_strings_buffer=16'; \
    echo 'opcache.max_accelerated_files=20000'; \
    echo 'opcache.jit=tracing'; \
    echo 'opcache.jit_buffer_size=64M'; \
 } > "$PHP_INI_DIR/conf.d/kinetis-opcache.ini"

COPY --from=composer:2.11.3 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY . .
RUN composer install --no-dev --classmap-authoritative --no-interaction --prefer-dist \
 && vendor/bin/kinetis build

ENV APP_ENV=production APP_HOST=0.0.0.0 APP_PORT=8080
EXPOSE 8080
STOPSIGNAL SIGTERM
HEALTHCHECK CMD wget -q -O /dev/null "http://127.0.0.1:${APP_PORT}/__kinetis/health" || exit 1
CMD ["vendor/bin/kinetis-amphp"]
