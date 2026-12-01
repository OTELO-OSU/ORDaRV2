FROM php:8-fpm-alpine

WORKDIR /app/oai_api

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV APP_ENV=prod
ENV APP_DEBUG=0

RUN apk add --no-cache curl git unzip icu-dev libzip-dev postgresql-dev su-exec $PHPIZE_DEPS \
    && docker-php-ext-install intl zip pdo pdo_pgsql \
    && rm -rf /var/cache/apk/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY oai_api/composer.json oai_api/composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --no-progress --prefer-dist --optimize-autoloader

RUN mkdir -p var/cache var/log \
    && chown -R www-data:www-data var \
    && chmod -R 0775 var

COPY docker/oai_api/php-fpm-logs.conf /usr/local/etc/php-fpm.d/zzz-logs.conf
COPY docker/oai_api/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

COPY --chown=www-data:www-data oai_api/. ./
COPY --chown=www-data:www-data backend/src/Entity ./src/Entity
COPY --chown=www-data:www-data backend/src/Repository ./src/Repository

RUN mkdir -p var/cache var/log \
    && chown -R www-data:www-data var \
    && chmod -R 0775 var

COPY docker/oai_api/php-fpm-logs.conf /usr/local/etc/php-fpm.d/zzz-logs.conf

EXPOSE 9000
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]