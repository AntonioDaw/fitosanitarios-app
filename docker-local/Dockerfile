FROM composer:2 AS composer

FROM php:8.4-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && docker-php-ext-install pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
COPY --chown=www-data:www-data . .

RUN chown www-data:www-data /app \
    && chmod -R u+rwX storage bootstrap/cache

USER www-data
ENV COMPOSER_HOME=/tmp/composer

RUN composer install --no-interaction --prefer-dist \
    && composer check-platform-reqs

EXPOSE 8000

CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
