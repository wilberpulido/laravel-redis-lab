# Laravel 13 needs PHP >= 8.3; 8.4 is the same version the desing-patter lab uses.
FROM php:8.4-cli

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# libpq-dev: headers to compile pdo_pgsql. unzip: Composer extracts --prefer-dist zips with it.
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && rm -rf /var/lib/apt/lists/*

# pcntl: Horizon needs it to handle signals (graceful stop of its workers).
# redis (pecl) = the phpredis client, the one REDIS_CLIENT=phpredis expects; it is a C extension,
# faster than the pure-PHP predis package.
RUN docker-php-ext-install pdo_pgsql pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis

RUN cp "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

WORKDIR /var/www/html
