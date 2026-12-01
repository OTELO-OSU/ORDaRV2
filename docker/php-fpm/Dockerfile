FROM composer:2.11 AS composer

FROM php:8.5-fpm-alpine

COPY ./docker/php-fpm/uploads.ini $PHP_INI_DIR/conf.d/uploads.ini

RUN apk add --no-cache \
    curl git zip unzip icu-libs libpq freetype libjpeg-turbo libpng libzip su-exec python3 py3-pip postgresql-client\
    && apk add --no-cache --virtual .build-deps \
    $PHPIZE_DEPS postgresql-dev freetype-dev libjpeg-turbo-dev libpng-dev icu-dev oniguruma-dev libzip-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo pdo_pgsql gd zip intl mbstring \
    && apk del .build-deps \
    && rm -rf /var/cache/apk/* /tmp/* /var/tmp/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

COPY ./backend/scripts/requirements-publications.txt /tmp/requirements-publications.txt
RUN python3 -m venv /opt/dataset-publications-venv \
    && /opt/dataset-publications-venv/bin/pip install --no-cache-dir -r /tmp/requirements-publications.txt \
    && rm /tmp/requirements-publications.txt

ENV DATASET_PUBLICATIONS_PYTHON=/opt/dataset-publications-venv/bin/python3

WORKDIR /var/www/backend

# Install deps first (cached unless composer.json/lock change)
COPY ./backend/composer.json ./backend/composer.lock ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-interaction --no-progress --optimize-autoloader \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --optimize --no-dev \
    && test -f vendor/autoload_runtime.php

# Now bring in the rest of the app code
COPY ./backend /var/www/backend

# Run composer's post-install scripts / autoload dump now that full code is present
RUN composer dump-autoload --optimize --no-dev \
    && mkdir -p var/cache var/log \
    && chown -R www-data:www-data var

COPY ./docker/php-fpm/crontab /etc/crontabs/www-data
RUN chmod 0600 /etc/crontabs/www-data
COPY ./docker/php-fpm/entrypoint.sh /usr/local/bin/docker-entrypoint.sh
COPY ./docker/elastica-reindex/reindex.sh /usr/local/bin/reindex.sh
COPY ./docker/php-fpm/logs.conf /usr/local/etc/php-fpm.d/zzz-logs.conf

RUN chmod +x /usr/local/bin/docker-entrypoint.sh /usr/local/bin/reindex.sh
RUN chmod 0600 /etc/crontabs/root

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]