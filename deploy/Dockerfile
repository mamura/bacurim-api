FROM php:8.3-fpm-bookworm AS runtime
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev libonig-dev libpq-dev libzip-dev nginx supervisor curl unzip \
    && docker-php-ext-install -j2 bcmath intl mbstring opcache pcntl pdo_pgsql zip \
    && pecl install redis-6.1.0 && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/* /tmp/pear
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/html
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist
COPY app app
COPY bootstrap bootstrap
COPY config config
COPY database database
COPY public public
COPY resources resources
COPY routes routes
COPY artisan artisan
COPY deploy/check-runtime.php deploy/check-runtime.php
COPY deploy/entrypoint.sh /usr/local/bin/release-entrypoint
RUN chmod 755 /usr/local/bin/release-entrypoint
COPY deploy/nginx.conf /etc/nginx/nginx.conf
COPY deploy/supervisord.conf /etc/supervisor/supervisord.conf
COPY deploy/php.ini /usr/local/etc/php/conf.d/release.ini
RUN rm -f bootstrap/cache/*.php && composer dump-autoload --no-dev --classmap-authoritative --no-scripts \
    && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache \
    && php artisan package:discover --ansi
ARG RELEASE_VERSION=development
LABEL org.opencontainers.image.version=$RELEASE_VERSION
ENV RELEASE_VERSION=$RELEASE_VERSION APP_ENV=staging APP_DEBUG=false LOG_CHANNEL=stderr
USER www-data
EXPOSE 80
HEALTHCHECK --interval=15s --timeout=5s --start-period=15s --retries=3 CMD curl -fsS http://127.0.0.1/api/v1/health >/dev/null || exit 1
CMD ["/usr/local/bin/release-entrypoint"]
