# Image production: kode dan dependency tertanam di image, tanpa alat development.
FROM php:8.3-apache AS base

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev \
    && docker-php-ext-install -j"$(nproc)" intl opcache pdo_mysql \
    && a2enmod rewrite headers \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -rf /var/lib/apt/lists/*

# ---- Tahap build dependency (tidak ikut ke image akhir) ----
FROM base AS build

RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html

# Lapisan dependency dipisah agar build ulang cepat saat hanya kode yang berubah.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist

COPY . .
RUN composer dump-autoload --no-dev --optimize

# ---- Image akhir ----
FROM base AS production

COPY docker/prod/php.ini "$PHP_INI_DIR/conf.d/zz-production.ini"
COPY docker/apache/vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/prod/entrypoint.sh /usr/local/bin/entrypoint

# Port 8080 karena proses berjalan sebagai www-data, bukan root.
RUN chmod +x /usr/local/bin/entrypoint \
    && sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-enabled/zz-hardening.conf

ENV APACHE_PORT=8080
WORKDIR /var/www/html

COPY --from=build /var/www/html .
RUN chown -R www-data:www-data storage bootstrap/cache

USER www-data
EXPOSE 8080

ENTRYPOINT ["entrypoint"]
CMD ["apache2-foreground"]
