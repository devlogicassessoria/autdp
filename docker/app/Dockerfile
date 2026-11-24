# Logic DP — aplicação (PHP-FPM). Build a partir da raiz do repositório:
#   docker build -f docker/app/Dockerfile -t logic-dp-app .
# PHP 8.4: o openspout/openspout do composer.lock exige 8.4+.

FROM composer:2.8 AS dependencias
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress --ignore-platform-reqs
COPY . .
# storage/ não entra no contexto (lista de permitidos no .dockerignore): só a estrutura vazia.
RUN mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
RUN composer dump-autoload --no-dev --optimize --no-interaction \
 && rm -rf database/seeds/private tests docker

FROM php:8.4-fpm-alpine
RUN apk add --no-cache icu-libs libpq libzip tzdata \
 && apk add --no-cache --virtual .build $PHPIZE_DEPS icu-dev libpq-dev libzip-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql intl zip opcache pcntl \
 && apk del .build \
 && cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini
ENV TZ=America/Sao_Paulo \
    PHP_FPM_LISTEN=9000
COPY docker/app/php.ini /usr/local/etc/php/conf.d/zz-logic-dp.ini
COPY docker/app/fpm.conf /usr/local/etc/php-fpm.d/zz-logic-dp.conf
COPY docker/app/entrypoint.sh /usr/local/bin/logic-dp-entrypoint
WORKDIR /var/www/html
COPY --from=dependencias --chown=www-data:www-data /app /var/www/html
# Confere extensões/versão do PHP contra o composer.lock (o estágio de dependências usou --ignore-platform-reqs).
COPY --from=dependencias /usr/bin/composer /tmp/composer
RUN /tmp/composer check-platform-reqs --no-dev --working-dir=/var/www/html \
 && rm /tmp/composer \
 && mkdir -p /var/www/html/storage && chown www-data:www-data /var/www/html/storage \
 && chmod +x /usr/local/bin/logic-dp-entrypoint
USER www-data
ENTRYPOINT ["logic-dp-entrypoint"]
CMD ["php-fpm"]
