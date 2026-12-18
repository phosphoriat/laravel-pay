FROM php:8.4.27-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev unzip \
    && docker-php-ext-install -j2 pdo_pgsql pcntl \
    && rm -rf /var/lib/apt/lists/*

# A local HTTPS proxy can supply its CA bundle as a build secret.
RUN --mount=type=secret,id=ca_bundle,target=/etc/ssl/certs/ca-certificates.crt \
    curl -fsSL --retry 3 https://pecl.php.net/get/redis-6.2.0.tgz -o /tmp/redis.tgz \
    && echo "5069c13dd22bd9e494bb246891052cb6cc0fc9a1b45c6a572a8be61773101363  /tmp/redis.tgz" | sha256sum -c - \
    && pecl install /tmp/redis.tgz \
    && docker-php-ext-enable redis \
    && rm -rf /tmp/redis.tgz /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
RUN chown www-data:www-data /app
USER www-data
ENV APP_ENV=testing COMPOSER_HOME=/tmp/composer

COPY --chown=www-data:www-data composer.json composer.lock ./
RUN --mount=type=secret,id=ca_bundle,target=/etc/ssl/certs/ca-certificates.crt,mode=0444 \
    composer install --prefer-dist --no-interaction --no-progress --no-scripts --no-autoloader

COPY --chown=www-data:www-data . .
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions \
        storage/framework/views storage/framework/testing storage/logs \
    && composer dump-autoload --optimize --strict-psr --no-interaction

ENTRYPOINT ["sh", "docker/test.sh"]
