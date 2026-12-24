# An image for a Kinetis application served by kinetis/http-server.
# Copy this file to the application's root, keep vendor/,
# .kinetis-cache/ and .env out of the build context with a
# .dockerignore, and build from there:
#
#   docker build -t app .
#   docker run -p 8080:8080 --env-file .env app
#
# The extensions:
# - pcntl, posix and sockets: the supervisor (kinetis/process-supervisor)
#   forks and signals the server processes and hands them connections
#   (posix is built into this base image);
# - mysqli: the native MySQL driver the server selects;
# - pgsql: the native PostgreSQL driver the server selects, which also
#   needs sockets;
# - pdo_mysql and pdo_pgsql: the PDO drivers, which the migrate*
#   commands always use and DB_DRIVER=pdo selects;
# - intl: kinetis/i18n;
# - eio: reads the files APP_STATIC_ROOT serves without blocking the
#   event loop; the server refuses to start with APP_STATIC_ROOT set and
#   no eio. Installed with PIE, which builds it from source;
# - event: Revolt's event-loop driver. On PHP 8.5 Revolt otherwise falls
#   back to stream_select(), which cannot watch a descriptor numbered
#   1024 or above, and a process holding APP_MAX_CONNECTIONS client
#   connections and its database pool passes that. An image built on
#   PHP 8.6 can drop it: Revolt's built-in polling driver has no such
#   ceiling.
#
# Drop what the application does not use: mysqli and pdo_mysql without
# MySQL; pgsql, pdo_pgsql, libpq and postgresql-dev without PostgreSQL;
# intl, icu-libs and icu-dev without kinetis/i18n; the eio step without
# APP_STATIC_ROOT.

FROM php:8.5.14-cli-alpine

RUN apk add --no-cache icu-libs libevent libpq openssl \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libevent-dev linux-headers openssl-dev postgresql-dev \
 && docker-php-ext-install pcntl mysqli pdo_mysql pgsql pdo_pgsql sockets intl \
 && pecl install --configureoptions 'enable-event-sockets="no"' event-3.1.4 \
 && docker-php-ext-enable event \
 && apk del .build-deps

RUN --mount=type=bind,from=ghcr.io/php/pie:bin,source=/pie,target=/usr/local/bin/pie \
    apk add --no-cache --virtual .pie-deps $PHPIZE_DEPS linux-headers unzip \
 && pie install --no-cache osmanov/pecl-eio:^4.0.2 \
 && apk del .pie-deps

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
CMD ["vendor/bin/kinetis-serve"]
