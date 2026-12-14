FROM php:8.4-cli

RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        unzip \
        git \
    && docker-php-ext-install pdo_pgsql pgsql \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/php.ini /usr/local/etc/php/conf.d/app.ini

WORKDIR /app

COPY bin /app/bin
COPY public /app/public
COPY src /app/src
COPY sample /app/sample
COPY composer.json composer.lock /app/

EXPOSE 8080

CMD ["sh", "-c", "php bin/sync create-schema && php -S 0.0.0.0:${PORT:-8080} -t public"]
