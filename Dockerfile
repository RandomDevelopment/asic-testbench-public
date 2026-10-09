FROM php:8.5.11-fpm-alpine@sha256:fa01fb1645cd0fc566a5f146b099adace33b906571f972f71f2182a7c12d1cd7 AS runtime
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && docker-php-ext-install -j4 pdo_mysql pcntl \
    && apk del .build-deps \
    && apk add --no-cache unzip
COPY --from=composer:2.10.3@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac /usr/bin/composer /usr/local/bin/composer
WORKDIR /workspace
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts
COPY . .
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-testbench.conf
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R 65534:65534 storage bootstrap/cache
RUN composer dump-autoload --no-dev --no-interaction --no-ansi \
    && php artisan package:discover --no-ansi
USER 65534:65534
CMD ["php-fpm", "--nodaemonize"]
