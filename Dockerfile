FROM php:8.5.12-fpm-alpine@sha256:4c9541a4506014672d074652a1cc9754d3c5f97cad6c6027bae35be0e4a4dea9 AS build
RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    && docker-php-ext-install -j4 pdo_mysql pcntl \
    && apk del .build-deps \
    && apk add --no-cache unzip
COPY --from=composer:2.10.3@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac /usr/bin/composer /usr/local/bin/composer
WORKDIR /workspace
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts

FROM php:8.5.12-fpm-alpine@sha256:4c9541a4506014672d074652a1cc9754d3c5f97cad6c6027bae35be0e4a4dea9 AS runtime
WORKDIR /workspace
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/docker-php-ext-pdo_mysql.ini /usr/local/etc/php/conf.d/docker-php-ext-pcntl.ini /usr/local/etc/php/conf.d/
COPY --from=build /workspace/vendor /workspace/vendor
COPY artisan composer.json composer.lock ./
COPY app app
COPY bootstrap/app.php bootstrap/providers.php bootstrap/
COPY config config
COPY database/migrations database/migrations
COPY routes routes
COPY resources resources
COPY public public
COPY tests/fixtures/s21/healthy-pass.json tests/fixtures/s21/healthy-pass.json
ARG APP_REVISION=development
ENV APP_REVISION=$APP_REVISION
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-testbench.conf
COPY docker/uploads.ini /usr/local/etc/php/conf.d/zz-testbench-uploads.ini
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R 65534:65534 storage bootstrap/cache \
    && mkdir -p /run/testbench-fpm \
    && chown 65534:65534 /run/testbench-fpm \
    && chmod 0770 /run/testbench-fpm
RUN php artisan package:discover --no-ansi
USER 65534:65534
CMD ["php-fpm", "--nodaemonize"]
